<?php

namespace App\Services;

use App\Jobs\SyncSmartDns;
use App\Models\SmartDnsInstance;
use Illuminate\Support\Facades\{DB, Schema};

final class SmartDnsGaming
{
    private const CONTROL = 'speedbox_smart_dns_gaming_control';
    private const LEASE = 150;

    public function __construct(private readonly SmartDnsKnowledge $knowledge, private readonly SmartDnsGamingEvidence $evidence,
        private readonly ManagedVpnHost $remote)
    {
    }

    public static function selected(int $id): bool
    {
        return $id > 0 && in_array($id, self::selectedIds(), true);
    }

    public static function selectedIds(): array
    {
        $ids = [];
        foreach (config('smartdns.gaming.services', []) as $value) {
            $id = trim((string) $value);
            if (ctype_digit($id) && (int) $id > 0) $ids[(int) $id] = true;
        }
        if (self::testControl() && Schema::hasColumn(self::CONTROL, 'enabled')) {
            foreach (DB::table(self::CONTROL)->whereNotNull('enabled')->pluck('enabled', 'service_id') as $id => $enabled) {
                if ($enabled) $ids[(int) $id] = true;
                else unset($ids[(int) $id]);
            }
        }
        if ($ids && Schema::hasColumn(self::CONTROL, 'qa_only')) {
            foreach (DB::table(self::CONTROL)->where('qa_only', true)->pluck('service_id') as $id) unset($ids[(int) $id]);
        }
        return array_keys($ids);
    }

    private static function testControl(): bool
    {
        return (bool) config('smartdns.gaming.test_control') || (bool) config('smartdns.gaming.services');
    }

    public static function qaOnly(int $id): bool
    {
        return config('smartdns.allow_proxy_pilot') && Schema::hasColumn(self::CONTROL, 'qa_only')
            && DB::table(self::CONTROL)->where('service_id', $id)->where('qa_only', true)->exists();
    }

    public static function qaScope(int $id): ?array
    {
        if (!self::qaOnly($id)) return null;
        $raw = DB::table(self::CONTROL)->where('service_id', $id)->value('qa_scope');
        $scope = $raw ? json_decode($raw, true) : null;
        return is_array($scope) && ($scope['until'] ?? 0) > time() ? $scope : null;
    }

    public static function disabledByOperator(int $id): bool
    {
        if (!self::testControl() || !Schema::hasColumn(self::CONTROL, 'enabled')) return false;
        $enabled = DB::table(self::CONTROL)->where('service_id', $id)->value('enabled');
        return $enabled !== null && !(bool) $enabled;
    }

    public static function initialize(SmartDnsInstance $service): void
    {
        if (!config('smartdns.gaming.test_control') || !config('smartdns.gaming.new_services')
            || !$service->wasRecentlyCreated || !array_key_exists('upstream', $service->configuration)
            || $service->configuration['upstream'] !== null) return;
        DB::table(self::CONTROL)->insertOrIgnore(['service_id' => $service->id, 'enabled' => true, 'paused' => false, 'changed_at' => time()]);
    }

    public static function network(int $id, string $ip): ?string
    {
        return SmartDnsProxyPilot::publicV4($ip) ? hash_hmac('sha256', 'network:'.substr(inet_pton($ip), 0, 3), self::scopeKey($id)) : null;
    }

    public static function actor(int $id, int $subject): string
    {
        return substr(hash_hmac('sha256', 'actor:'.$subject, self::scopeKey($id)), 0, 32);
    }

    private static function scopeKey(int $id): string
    {
        return hash_hmac('sha256', 'smartdns-gaming-cohorts:'.$id, (string) config('app.key'));
    }

    public function resolverEvidence(array $existing): array
    {
        $index = $this->knowledge->index($this->knowledge->catalog());
        $safe = [];
        foreach ($existing as $rule) {
            $names = $rule['verified_names'] ?? (($rule['match'] ?? null) === 'exact' ? [$rule['suffix']] : []);
            foreach ($names as $name) {
                $label = $this->knowledge->gaming($name, $index);
                if (empty($label['identity'])) continue;
                $identity = $label['identity'] ?? null;
                if ($identity && ($rule['verified_identities'][$name] ?? []) !== [$identity]) continue;
                $entry = array_replace($rule, ['suffix' => $name, 'match' => 'exact', 'apex' => false, 'verified_names' => [$name]]);
                if (isset($entry['expires'])) $entry['expires'] = min($entry['expires'], $this->knowledge->reviewUntil($name));
                unset($entry['verified_identities']);
                if ($identity) $entry['identity'] = $identity;
                $safe[] = $entry;
                if (count($safe) === 128) return $safe;
            }
        }
        return $safe;
    }

    public function resolverPolicy(SmartDnsInstance $instance, int $scope, array $existing, array $decisions): array
    {
        $existing['evidence'] = $this->resolverEvidence($existing['evidence']);
        if (!$instance->ingress_instance_id) {
            $catalog = array_column($existing['catalog'], null, 'id');
            $entry = (bool) ($instance->configuration['managed_ingress'] ?? false);
            $automatic = array_filter($decisions['resolver'], fn ($rule) => isset($catalog[$rule['resolver']])
                && (!$rule['ecs'] || $catalog[$rule['resolver']]['ecs']) && ($rule['route'] === 'local' || $entry));
            if ($automatic) $existing['network_key'] = self::scopeKey($scope);
            $existing['evidence'] = array_slice(array_merge($automatic, $existing['evidence']), 0, 128);
        }
        $existing['rules_revision'] = (int) hexdec(substr(hash('sha256', json_encode($existing['evidence'], JSON_THROW_ON_ERROR)), 0, 12));
        return $existing;
    }

    public function paused(int $id): bool
    {
        return !Schema::hasTable(self::CONTROL) || (bool) DB::table(self::CONTROL)->where('service_id', $id)->value('paused');
    }

    public function control(int $id, bool $paused): void
    {
        if (!self::selected($id) || !Schema::hasTable(self::CONTROL) || !SmartDnsInstance::whereKey($id)->exists()) {
            throw new \RuntimeException('gaming_service_not_enabled');
        }
        DB::table(self::CONTROL)->upsert([['service_id' => $id, 'paused' => $paused, 'changed_at' => time()]], ['service_id'], ['paused', 'changed_at']);
        SyncSmartDns::dispatch($id);
    }

    public function configure(int $id, ?bool $enabled, ?array $limits = null, ?bool $qa = null, ?array $qaScope = null): array
    {
        $service = SmartDnsInstance::find($id);
        $setup = $service?->configuration ?? [];
        if (!self::testControl() || !Schema::hasColumn(self::CONTROL, 'enabled') || !$service || !empty($setup['managed_ingress'])
            || ($enabled !== false && (!array_key_exists('upstream', $setup) || $setup['upstream'] !== null))) {
            throw new \InvalidArgumentException('gaming_test_service_required');
        }
        $current = $this->capacity($id);
        $changes = [];
        if ($qa !== null) {
            if ($qa && (!config('smartdns.allow_proxy_pilot') || $enabled === true)) throw new \InvalidArgumentException('gaming_qa_requires_separate_service');
            $changes['qa_only'] = $qa;
            if ($qa) {
                $enabled = false;
                $domain = $qaScope['domain'] ?? '';
                $targets = $qaScope['targets'] ?? [];
                $end = $qaScope['until'] ?? 0;
                if (SmartDnsPublisherRegistry::blocked($domain) || !$targets || count($targets) > 3 || !is_int($end)
                    || $end <= time() || $end > time() + 86400 || !array_is_list($targets)
                    || array_values(array_unique($targets)) !== app(SmartDnsProxyPilot::class)->destinations($targets, null)) {
                    throw new \InvalidArgumentException('gaming_qa_scope_required');
                }
                $scope = compact('domain', 'targets') + ['until' => $end];
                if (isset($qaScope['participants'])) {
                    if ($end > time() + 900 || count($qaScope['participants']) !== 2 || self::selected($id)) {
                        throw new \InvalidArgumentException('gaming_qa_requires_separate_service');
                    }
                    $entry = $service->ingress ?? $service;
                    foreach ($qaScope['participants'] as $part) {
                        $subject = app(SmartDnsLab::class)->subject(['service_id' => $id, 'username' => $part['username']]);
                        $grant = app(SmartDnsService::class)->proxyGrant($entry, $subject);
                        if (!$grant || !$part['asn'] || $part['asn'] > 4294967295 || in_array($grant['ip'], $targets, true)) {
                            throw new \InvalidArgumentException('gaming_qa_requires_proven_participants');
                        }
                        $scope['participants'][$subject] = ['generation' => $grant['generation'], 'asn' => (int) $part['asn']];
                    }
                    if (count($scope['participants']) !== 2) throw new \InvalidArgumentException('gaming_qa_requires_two_subjects');
                }
                $changes['qa_scope'] = json_encode($scope, JSON_THROW_ON_ERROR);
            } else {
                $changes['qa_scope'] = null;
            }
        }
        if ($enabled === true) $changes['qa_only'] = false;
        if ($enabled !== null) $changes['enabled'] = $enabled;
        if ($limits !== null) {
            if (array_diff_key($limits, $current) || array_filter($limits, fn ($limit) => !is_int($limit))) {
                throw new \InvalidArgumentException('gaming_invalid_capacity');
            }
            $current = $this->bounded(array_replace($current, $limits));
            $changes['limits'] = json_encode($current, JSON_THROW_ON_ERROR);
        }
        DB::table(self::CONTROL)->upsert([['service_id' => $id, 'paused' => false, 'changed_at' => time()] + $changes],
            ['service_id'], array_merge(array_keys($changes), ['changed_at']));
        SyncSmartDns::dispatch($id);
        return ['enabled' => self::selected($id), 'capacity' => $current, 'qa_only' => self::qaOnly($id)];
    }

    private function qaDecisions(SmartDnsInstance $service, array $qa): array
    {
        $byNetwork = [];
        $entry = $service->ingress ?? $service;
        foreach ($qa['participants'] as $id => $part) {
            $grant = app(SmartDnsService::class)->proxyGrant($entry, (int) $id);
            if (!$grant || $grant['generation'] !== $part['generation'] || !($network = self::network($service->id, $grant['ip']))) continue;
            $key = $part['asn'].'/'.$network;
            $byNetwork[$key] ??= ['domain' => $qa['domain'], 'targets' => $qa['targets'], 'asn' => $part['asn'], 'network' => $network,
                'owner' => 'isolated-qa', 'purpose' => 'qa', 'expires' => $qa['until'], 'participants' => []];
            $byNetwork[$key]['participants'][self::actor($service->id, (int) $id)] = $part['generation'];
        }
        return ['routes' => array_values($byNetwork), 'resolver' => [], 'states' => ['isolated_qa' => count($byNetwork)]];
    }

    public function reviewable(string $name, array $sample): ?array
    {
        $label = $this->verifiedTarget($name, $sample);
        return $label && $label['identity'] === ($sample['gaming_identity'] ?? null) ? $label : null;
    }

    public function verifiedTarget(string $name, array $sample): ?array
    {
        if (!empty($sample['shared']) || !empty($sample['cnames']) || !empty($sample['aliased'])
                || in_array($sample['phase'], ['idle', 'video', 'download', 'images', 'gameplay'], true)) return null;
        $label = $this->knowledge->gaming($name, []);
        return empty($label['purpose']) || empty($label['identity']) ? null : $label;
    }

    public function domainRoutes(int $id): array
    {
        if (!Schema::hasTable(SmartDnsComparison::DOMAIN_ROUTES)) return [];
        $routes = [];
        foreach (DB::table(SmartDnsComparison::DOMAIN_ROUTES)->where('service_id', $id)
            ->where('expires_at', '>', time())->orderByDesc('expires_at')->get() as $row) {
            $decision = json_decode($row->decision, true, flags: JSON_THROW_ON_ERROR);
            $declaration = $this->knowledge->declaration($row->domain);
            if (!$declaration || $declaration['identity'] !== $decision['identity']) continue;
            $routes[$row->domain] = $decision + ['asn' => null, 'network' => null];
        }
        return $routes;
    }

    public function status(int $id): array
    {
        $qa = self::qaScope($id);
        if (!self::selected($id) && empty($qa['participants'])) return ['state' => 'disabled'];
        $instance = SmartDnsInstance::with('ingress')->find($id);
        $placement = $instance ? app(SmartDnsProxyPilot::class)->placement($instance) : null;
        $state = $this->paused($id) ? 'paused' : ($placement ? 'waiting_for_evidence' : 'topology_unavailable');
        $status = ['state' => $state, 'evidence' => [], 'hosts' => [], 'capacity' => $this->capacity($id)];
        if ($state !== 'waiting_for_evidence') return $status;
        $decisions = !empty($qa['participants']) ? $this->qaDecisions($instance, $qa) : $this->decisions($id);
        $status['isolated_qa'] = !empty($qa['participants']);
        $status['evidence'] = $decisions['states'] ?: ['need_device_evidence' => 1];
        $status['eligible_rules'] = count($decisions['routes']);
        $status['leases'] = [];
        foreach (array_filter(['entry' => $placement['entry'], 'exit' => $placement['exit']]) as $role => $host) {
            $remaining = max(0, (int) $host->lease_deadline - time());
            $status['leases'][$role] = ['remaining' => $remaining, 'warning' => $remaining < 75, 'last_ack' => $host->lease_ack_at,
                'last_attempt' => $host->lease_attempt_at, 'error' => $host->lease_error];
        }
        $status['scheduler_seen_at'] = \Illuminate\Support\Facades\Cache::get('smartdns:lease-heartbeat');
        foreach (array_filter(['entry' => $placement['entry'], 'exit' => $placement['exit']]) as $role => $node) {
            try {
                $status['hosts'][$role] = $this->remote->withinBudget(10, fn () => $this->remote->request('smartdns', $node->server,
                    'gaming_status', ['owner' => $node->owner_id]))['gaming'] ?? ['state' => 'checking'];
            } catch (\RuntimeException | \JsonException) {
                $status['hosts'][$role] = ['state' => 'unavailable'];
            }
        }
        $entry = $status['hosts']['entry'] ?? [];
        if (in_array('unavailable', array_column($status['hosts'], 'state'), true)) $status['state'] = 'host_unavailable';
        elseif (!empty($entry['recheck_dns_targets'])) $status['state'] = 'destination_changed';
        elseif (($entry['ready'] ?? 0) > 0) $status['state'] = 'ready';
        elseif ($status['eligible_rules']) $status['state'] = $entry['state'] ?? 'checking_path';
        elseif (isset($status['evidence']['direct_recovered'])) $status['state'] = 'direct_recovered';
        return $status;
    }

    public function runtime(SmartDnsInstance $service, SmartDnsInstance $instance, ?array $decisions = null): ?array
    {
        $qa = self::qaScope($service->id);
        $isolated = !empty($qa['participants']);
        if ((!$isolated && !self::selected($service->id)) || $this->paused($service->id) || !$service->enabled) return null;
        $proxy = app(SmartDnsProxyPilot::class);
        $placement = $proxy->placement($service);
        if (!$placement || !$proxy->entryPort($placement['entry'])) return null;
        $entry = $placement['entry'];
        $role = match ([(int) $instance->id, (int) $instance->managed_server_id]) {
            [(int) $entry->id, (int) $entry->managed_server_id] => $placement['route'] ? 'ingress' : 'local',
            [(int) $service->id, (int) $service->managed_server_id] => $placement['route'] ? 'egress' : null,
            default => null,
        };
        if (!$role) return null;
        $decisions = $isolated ? $this->qaDecisions($service, $qa) : ($decisions ?? $this->decisions($service->id));
        if (!$decisions['routes']) return null;
        $now = time();
        $capacity = $this->capacity($service->id);
        $scope = [$service->id, $service->owner_id, (int) $service->managed_server_id, (int) $entry->managed_server_id,
            $entry->owner_id, $entry->doh_host, $entry->doh_port, $placement['route'], $entry->dns_primary,
            $service->dns_primary, $service->doh_host, $service->doh_port];
        $rules = [];
        $denied = $proxy->infrastructure();
        foreach ($decisions['routes'] as $decision) {
            if (count($rules) >= $capacity['rules']) break;
            $domain = $decision['domain'];
            if (in_array($domain, [$entry->doh_host, $service->doh_host], true)) continue;
            $decision['targets'] = $proxy->destinations($decision['targets'], null, $denied);
            if (!$decision['targets']) continue;
            sort($decision['targets']);
            $generation = json_encode([$scope, $decision], JSON_THROW_ON_ERROR);
            $rule = array_intersect_key($decision, array_flip(['domain', 'asn', 'network', 'owner', 'purpose', 'targets'])) + [
                'revision' => substr(hash('sha256', $generation), 0, 32),
                'key' => hash_hmac('sha256', 'smartdns-gaming-tls:'.$generation, (string) config('app.key')),
                'until' => min($now + self::LEASE, $decision['expires'], $isolated ? $qa['until'] : $this->knowledge->reviewUntil($domain)),
            ];
            if ($isolated) $rule['participants'] = $decision['participants'];
            if (!empty($decision['identity'])) $rule['identity'] = $decision['identity'];
            $rules[] = $rule;
        }
        if (!$rules) return null;
        return ['version' => 1, 'role' => $role, 'until' => $now + self::LEASE, 'capacity' => $capacity,
            'id' => substr(hash('sha256', $service->owner_id), 0, 32), 'rules' => $rules]
            + ($role === 'egress' ? [] : ['listen' => $entry->dns_primary, 'scope_key' => self::scopeKey($service->id)]);
    }

    public function decisions(int $id): array
    {
        $now = time();
        $snapshot = $this->knowledge->catalog();
        $trials = DB::table(SmartDnsRuleBank::TRIALS)->where('service_id', $id)
            ->where('recorded_at', '>', $now - SmartDnsGamingEvidence::WINDOW)->whereNotNull('evidence_scope');
        $scopes = (clone $trials)->select('evidence_scope')->distinct()->orderBy('evidence_scope')->lazy(64);
        $result = ['routes' => [], 'resolver' => [], 'states' => [], 'catalog' => $snapshot['version'] ?? 'unavailable'];
        $domainRoutes = $this->domainRoutes($id);
        foreach ($domainRoutes as $domain => $decision) {
            if ($decision['route'] === 'proxy' && count($result['routes']) < 64) $result['routes'][$domain] = $decision;
            if ($decision['route'] === 'direct') $result['states']['direct_recovered'] = ($result['states']['direct_recovered'] ?? 0) + 1;
        }
        $index = $this->knowledge->index($snapshot);
        foreach ($scopes as $scope) {
            $rows = (clone $trials)->where('evidence_scope', $scope->evidence_scope)->orderByDesc('id')->limit(512)->get()
                ->map(fn ($row) => ['id' => (int) $row->id, 'session' => $row->session_id, 'at' => (int) $row->recorded_at,
                    'sample' => json_decode($row->observation, true, flags: JSON_THROW_ON_ERROR)])->all();
            $decision = $this->evidence->evaluate($rows, $this->knowledge, $index, $now);
            foreach ($decision['states'] as $reason => $count) $result['states'][$reason] = ($result['states'][$reason] ?? 0) + $count;
            foreach ($decision['routes'] as $route) {
                if (isset($domainRoutes[$route['domain']])) continue;
                $key = implode('|', [$route['domain'], $route['asn'], $route['network']]);
                if (!isset($result['routes'][$key]) && count($result['routes']) < 64) $result['routes'][$key] = $route;
            }
            $result['resolver'] = array_slice(array_merge($result['resolver'], $decision['resolver']), 0, 128);
        }
        $result['routes'] = array_values($result['routes']);
        return $result;
    }

    public const BALANCED = ['rules' => 32, 'streams' => 24, 'user_streams' => 4, 'rule_streams' => 12,
        'day_bytes' => 2147483648, 'user_bytes' => 134217728, 'rate' => 4194304];

    private function capacity(int $id): array
    {
        $limits = config('smartdns.gaming');
        $defaults = ['rules' => $limits['rules'], 'streams' => $limits['streams'], 'user_streams' => $limits['per_subscription_streams'],
            'rule_streams' => 6, 'day_bytes' => $limits['daily_mib'] * 1048576, 'user_bytes' => $limits['per_subscription_daily_mib'] * 1048576,
            'rate' => $limits['kib_per_second'] * 1024];
        $saved = self::testControl() && Schema::hasColumn(self::CONTROL, 'limits')
            ? DB::table(self::CONTROL)->where('service_id', $id)->value('limits') : null;
        return $this->bounded($saved ? array_replace($defaults, json_decode($saved, true, flags: JSON_THROW_ON_ERROR)) : $defaults);
    }

    private function bounded(array $limits): array
    {
        $streams = max(1, min(48, $limits['streams']));
        $daily = max(4194304, min(8589934592, $limits['day_bytes']));
        return ['rules' => max(1, min(64, $limits['rules'])), 'streams' => $streams,
            'user_streams' => max(1, min(8, $streams, $limits['user_streams'])), 'rule_streams' => max(1, min(24, $streams, $limits['rule_streams'])),
            'day_bytes' => $daily, 'user_bytes' => max(1048576, min(536870912, $daily, $limits['user_bytes'])),
            'rate' => max(32768, min(16777216, $limits['rate']))];
    }
}
