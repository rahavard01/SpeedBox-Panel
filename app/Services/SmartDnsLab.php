<?php

namespace App\Services;

use App\Models\SmartDnsInstance;
use Illuminate\Support\Facades\{Cache, DB, Schema};
use Illuminate\Validation\ValidationException;

final class SmartDnsLab
{
    public const SESSIONS = 'speedbox_smart_dns_lab_sessions';
    public const PHASES = ['idle', 'store', 'images', 'video', 'ea-login', 'gameplay', 'download', 'feature'];
    public const SCENARIOS = ['ps-store', 'ps-video', 'fifa-ea', 'mk11', 'war-thunder', 'custom'];
    public const RETAIN_SECONDS = 3600;

    public function __construct(private readonly SmartDnsService $dns, private readonly ManagedVpnHost $remote,
        private readonly SmartDnsKnowledge $knowledge, private readonly SmartDnsRuleBank $rules,
        private readonly SmartDnsPublisherRegistry $registry)
    {
    }

    public function sessions(): array
    {
        $now = time();
        return DB::table(self::SESSIONS)->where('ends_at', '>', $now - self::RETAIN_SECONDS)->orderByDesc('ends_at')->limit(30)->get()->map(fn ($row) => [
            'id' => $row->id, 'service_id' => (int) $row->service_id, 'ends_at' => (int) $row->ends_at,
            'configuration' => array_diff_key($this->configuration($row), ['network_scope' => true, 'capture_binding' => true]),
            'status' => !empty($this->configuration($row)['stopped_at']) ? 'stopped' : ($row->ends_at > $now ? 'active' : 'expired'),
        ])->sortByDesc(fn ($row) => $row['configuration']['started_at'] ?? $row['ends_at'])->values()->all();
    }

    public function engine(int $id): array
    {
        $service = SmartDnsInstance::with('ingress')->findOrFail($id);
        $catalog = $this->knowledge->catalog();
        $result = ['service_id' => $id, 'knowledge' => array_intersect_key($catalog, array_flip([
            'schema', 'source', 'version', 'release', 'last_attempt_at', 'last_successful_check_at', 'refresh_status', 'refresh_error', 'published_at', 'checked_at', 'installed_at', 'groups', 'rows', 'index_sha256'])),
            'renewal_sweep' => \Illuminate\Support\Facades\Cache::get('smartdns:lease-sweep'),
            'scheduler_seen_at' => \Illuminate\Support\Facades\Cache::get('smartdns:lease-heartbeat'), 'hosts' => []];
        $result['scheduler_lag_seconds'] = $result['scheduler_seen_at'] ? max(0, time() - $result['scheduler_seen_at']) : null;
        $result['scheduler_state'] = match (true) {
            $result['scheduler_lag_seconds'] === null => 'unknown',
            $result['scheduler_lag_seconds'] > 90 => 'overdue',
            default => 'recent',
        };
        foreach (array_filter(['entry' => $service->ingress ?? $service, 'exit' => $service->ingress ? $service : null]) as $role => $host) {
            try {
                $state = $this->remote->withinBudget(5, fn () => $this->remote->request('smartdns', $host->server,
                    'engine_status', ['owner' => $host->owner_id]))['engine'] ?? ['state' => 'unavailable'];
            } catch (\RuntimeException | \JsonException) {
                $state = ['state' => 'unavailable'];
            }
            $result['hosts'][$role] = $state + ['last_ack' => $host->lease_ack_at, 'last_attempt' => $host->lease_attempt_at,
                'lease_mode_at_panel' => match (true) {
                    !$host->lease_ack_at => 'unconfirmed',
                    (int) $host->lease_deadline > time() => 'renewed',
                    (int) $host->ordinary_lease_deadline > time() => 'ordinary_only',
                    default => 'expired',
                },
                'ordinary_lease_deadline' => $host->ordinary_lease_deadline,
                'ordinary_seconds_remaining_at_panel' => $host->ordinary_lease_deadline ? max(0, $host->ordinary_lease_deadline - time()) : null,
                'lease_deadline' => $host->lease_deadline, 'lease_error' => $host->lease_error, 'service_status' => $host->status,
                'renewal_lag_seconds' => $host->lease_attempt_at ? max(0, time() - $host->lease_attempt_at - 60) : null,
                'lease_warning' => (int) $host->lease_deadline - time() < 75];
        }
        $result['health'] = $this->engineHealth($service, $result['hosts']);
        return $result;
    }

    private function engineHealth(SmartDnsInstance $service, array $hosts): array
    {
        if (!$service->enabled) return ['state' => 'disabled'];

        $topology = $this->dns->engineTopology($service);
        $dns = [];
        foreach ($topology['dns'] as $role => $addresses) {
            $dns[$role] = $this->listenerHealth($addresses, $hosts[$role] ?? []);
        }

        $relay = match (true) {
            $topology['relay'] === 'none' => ['state' => 'not_required'],
            ($hosts['entry']['state'] ?? null) !== 'ready' => ['state' => 'unknown'],
            default => $this->relayHealth($service, $topology['relay']),
        };
        $local = collect(data_get($hosts, 'entry.resolver.health', []))->contains(fn ($sample, $route) =>
            str_starts_with($route, 'local/') && ($sample['successes'] ?? 0) > 0
            && ($sample['dns_success_rate'] ?? 0) > 0 && ($sample['backoff_seconds'] ?? 0) === 0);

        $state = match (true) {
            $dns['entry'] === 'failed' => 'entry_dns_failed',
            $dns['entry'] !== 'ready' => 'entry_unknown',
            ($dns['exit'] ?? 'ready') === 'failed' => 'exit_dns_failed',
            $relay['state'] === 'failed' && $topology['relay'] === 'fallback' && $local => 'fallback_failed',
            $relay['state'] === 'failed' => 'relay_failed',
            ($dns['exit'] ?? 'ready') !== 'ready' => 'exit_unknown',
            $relay['state'] === 'unknown' => 'relay_unknown',
            default => 'healthy',
        };
        return ['state' => $state, 'dns' => $dns, 'relay' => $relay + ['mode' => $topology['relay']]];
    }

    private function listenerHealth(array $addresses, array $host): string
    {
        if (($host['state'] ?? null) !== 'ready') return 'unknown';
        $seconds = data_get($host, 'resolver.management.ordinary_seconds_remaining');
        if ($seconds === 0) return 'failed';

        $listeners = data_get($host, 'resolver.ingress_listeners') ?? [];
        $normalized = [];
        foreach ($listeners as $address => $listener) {
            if ($address = SmartDnsService::publicIp($address)) $normalized[$address] = $listener['dns'] ?? null;
        }
        $states = [];
        foreach (array_filter($addresses) as $address) {
            $states[] = $normalized[SmartDnsService::publicIp($address) ?? ''] ?? null;
        }

        if (in_array(false, $states, true)) return 'failed';
        return $seconds > 0 && $states && !in_array(null, $states, true) ? 'ready' : 'unknown';
    }

    private function relayHealth(SmartDnsInstance $service, string $mode): array
    {
        $ingress = $service->ingress;
        $key = 'smartdns:engine-relay:'.hash('sha256', json_encode([
            $service->id, $ingress->id, $service->managed_server_id, $ingress->managed_server_id,
            $service->owner_id, $ingress->owner_id, $service->doh_host, $service->doh_port,
            $service->configuration['relay_address'], $service->configuration['relay_port'] ?? null,
            $service->configuration['managed_tunnel']['id'] ?? null, $mode,
        ], JSON_THROW_ON_ERROR));

        if ($cached = Cache::get($key)) return $cached;

        $budget = $mode === 'fallback' ? 6 : 15;
        $result = Cache::lock($key.':lock', $budget + 5)->get(fn () => Cache::remember($key, 25, function () use ($ingress, $budget) {
            try {
                $this->remote->withinBudget($budget, fn () => $this->dns->probeRelay($ingress));
                return ['state' => 'ready'];
            } catch (\DomainException $error) {
                $reason = $error->getPrevious()?->getMessage();
                if (in_array($reason, ['relay_tcp', 'relay_tls', 'relay_tls_certificate', 'relay_missing',
                    'relay_http', 'relay_http_403', 'relay_dns_upstream'], true)) {
                    return ['state' => 'failed', 'reason' => $reason];
                }
            } catch (\RuntimeException | \JsonException) {
                // A management or reporting failure does not establish a DNS outage.
            }
            return ['state' => 'unknown'];
        }));

        return $result ?: Cache::get($key, ['state' => 'unknown']);
    }

    public function connection(int $id, string $domain, SmartDnsGaming $gaming): array
    {
        $domain = strtolower(rtrim(trim($domain), '.'));
        abort_unless(SmartDnsPublisherRegistry::publicName($domain), 422, 'نام دقیق دامنه معتبر نیست.');
        $service = SmartDnsInstance::with('ingress')->findOrFail($id);
        $host = $service->ingress ?? $service;
        $rules = SmartDnsGaming::selected($id) ? $gaming->decisions($id)['routes'] : [];
        $rule = collect($rules)->firstWhere('domain', $domain);
        $status = ['domain' => $domain, 'route' => $rule ? ($rule['network'] === null ? 'proxy' : 'scoped') : 'direct'];
        if ($rule) {
            $proxy = $gaming->status($id);
            $status['proxy'] = in_array($domain, $proxy['hosts']['entry']['ready_domains'] ?? [], true) ? 'ready' : 'checking';
        }
        $probeHost = $rule ? $service : $host;
        try {
            $status += $this->remote->withinBudget(15, fn () => $this->remote->request('smartdns', $probeHost->server,
                'connection_status', ['owner' => $probeHost->owner_id, 'domain' => $domain]))['connection'] ?? [];
        } catch (\RuntimeException | \JsonException) {
            $status['dns'] = $status['tls'] = 'unavailable';
        }
        return $status;
    }

    private function activeAccounts(int $service)
    {
        return DB::table('v2_user')->where('service_type', 'smartdns')->where('smart_dns_instance_id', $service)
            ->where('banned', 0)->where('expired_at', '>', time());
    }

    private function usernameSpellings(string $name): array
    {
        $names = [$name];
        if (!str_contains($name, '@')) {
            // The panel displays local@partner.com as local-partner. Local parts
            // and partner codes may themselves contain hyphens.
            for ($offset = 0; ($i = strpos($name, '-', $offset)) !== false; $offset = $i + 1) {
                $email = substr_replace($name, '@', $i, 1);
                $names[] = $email;
                $names[] = $email.'.com';
            }
        }
        return $names;
    }

    public function subscriptions(int $service, string $search): array
    {
        $search = trim($search);
        if (mb_strlen($search) < 2) return [];
        return $this->activeAccounts($service)->where(function ($query) use ($search) {
            foreach ($this->usernameSpellings($search) as $prefix) {
                $query->orWhereRaw("email LIKE ? ESCAPE '!'", [strtr($prefix, ['!' => '!!', '%' => '!%', '_' => '!_']).'%']);
            }
        })->orderBy('email')->limit(20)->pluck('email')->map(fn ($email) => [
            'username' => AnyConnectService::displayUsername($email), 'email' => $email,
        ])->all();
    }

    public function subject(array $input): int
    {
        $query = $this->activeAccounts((int) $input['service_id']);
        if (isset($input['username'])) {
            $name = trim($input['username']);
            $rows = $query->whereIn('email', $this->usernameSpellings($name))->get(['id', 'email'])->filter(
                fn ($row) => strcasecmp($row->email, $name) === 0 || strcasecmp(AnyConnectService::displayUsername($row->email), $name) === 0);
            if ($rows->count() === 1 && (!isset($input['subject']) || (int) $input['subject'] === (int) $rows->first()->id)) {
                return (int) $rows->first()->id;
            }
        } elseif (isset($input['subject']) && ($id = $query->where('id', $input['subject'])->value('id'))) {
            return (int) $id;
        }
        $this->reject('نام کاربری کامل و یکتای یک اشتراک فعال همین سرویس لازم است.');
    }

    public function prune(): void
    {
        if (Schema::hasTable(self::SESSIONS)) DB::table(self::SESSIONS)->where('ends_at', '<', time() - self::RETAIN_SECONDS)->delete();
        if (Schema::hasTable(SmartDnsRuleBank::TRIALS)) {
            DB::table(SmartDnsRuleBank::TRIALS)->where('recorded_at', '<', time() - SmartDnsRuleBank::EVIDENCE_SECONDS)->delete();
        }
        if (Schema::hasTable(SmartDnsComparison::TABLE)) DB::table(SmartDnsComparison::TABLE)->where('expires_at', '<', time() - self::RETAIN_SECONDS)->delete();
        DB::table(SmartDnsNetworkBinding::TABLE)->whereNotExists(fn ($q) => $q->selectRaw('1')->from('v2_user')
            ->whereColumn('v2_user.id', SmartDnsNetworkBinding::TABLE.'.user_id'))->delete();
        $this->registry->prune();
    }

    public function start(array $data, ?string $windowId = null): array
    {
        if ($windowId && ($existing = DB::table(self::SESSIONS)->where('id', $windowId)->first())) {
            abort_unless($existing->ends_at > time(), 410);
            return ['session' => $existing->id, 'ends_at' => $existing->ends_at];
        }
        $service = SmartDnsInstance::with('ingress')->findOrFail($data['service_id']);
        $host = $service->ingress ?? $service;
        $configuration = $host->configuration ?? [];
        if (!$service->enabled || !$host->isReady() || !array_key_exists('upstream', $configuration)
                || $configuration['upstream'] !== null || ($service->configuration['managed_ingress'] ?? false)) {
            $this->reject('سرویس خودکار و آمادهٔ پنل آزمایشی را انتخاب کنید.');
        }
        $data['subject'] = $this->subject($data);
        $variant = $data['variant'] ?? null;
        if ($variant !== null) {
            $variant['ecs'] = (bool) $variant['ecs'];
            $variant['target'] = ($variant['target'] ?? null) ? strtolower(rtrim($variant['target'], '.')) : null;
            $this->validateVariant($service, $variant);
        }
        $observeName = isset($data['observe_name']) ? strtolower(rtrim($data['observe_name'], '.')) : null;
        if ($observeName && (!SmartDnsPublisherRegistry::publicName($observeName) || $variant !== null || !empty($data['force_direct']))) $this->reject('فیلتر مشاهده فقط روی نشست منفعل قابل استفاده است.');
        $network = $data['transport'] === 'ip' ? $this->networkScope($service->id, $host, (int) $data['subject']) : null;
        $sourceBinding = $this->dns->diagnosticSelector($host, (int) $data['subject'], $data['transport']);
        $claim = empty($variant['target']) ? null : $this->knowledge->declaration($variant['target']);
        $session = (object) ['id' => $windowId ?? bin2hex(random_bytes(16)), 'service_id' => $service->id, 'host_id' => $host->id,
            'subject' => (int) $data['subject'], 'ends_at' => time() + 60 * (int) $data['minutes'],
            'configuration' => json_encode(['started_at' => time(), 'scenario' => $data['scenario'], 'transport' => $data['transport'],
                'network_scope' => $network, 'observe_name' => $observeName, 'capture_binding' => $sourceBinding, 'qa_session' => SmartDnsGaming::qaOnly($service->id),
                'gaming_claim' => $claim, 'game' => $data['game'] ?? null, 'platform' => $data['platform'] ?? null,
                'force_direct' => (bool) ($data['force_direct'] ?? false),
                'phase' => $data['phase'], 'variant' => $variant], JSON_THROW_ON_ERROR)];
        $this->write($session, $host, $data['phase']);
        DB::table(self::SESSIONS)->insert((array) $session);
        return ['session' => $session->id, 'ends_at' => $session->ends_at];
    }

    public function phase(string $id, string $phase): array
    {
        $session = $this->session($id);
        if ($session->ends_at <= time()) $this->reject('نشست تشخیصی پایان یافته است.');
        $host = SmartDnsInstance::findOrFail($session->host_id);
        $this->write($session, $host, $phase);
        DB::table(self::SESSIONS)->where('id', $id)->update(['configuration' => json_encode(
            array_replace($this->configuration($session), ['phase' => $phase]), JSON_THROW_ON_ERROR)]);
        return ['session' => $id, 'phase' => $phase];
    }

    public function report(string $id): array
    {
        return $this->hostReport($this->session($id), 'diagnostic_read');
    }

    public function rememberDomain(string $id, string $domain): array
    {
        $session = $this->session($id);
        $settings = $this->configuration($session);
        abort_unless(SmartDnsGaming::selected((int) $session->service_id) && empty($settings['qa_session'])
            && !empty($settings['stopped_at']), 422, 'ابتدا ثبت درخواست‌ها را پایان دهید.');
        $report = $this->hostReport($session, 'diagnostic_read');
        $item = collect($report['items'])->first(fn ($row) => $row['name'] === $domain && self::discoverable($row));
        abort_unless($item, 422, 'این دامنه در آزمون همین مرحله ثبت نشده است.');
        $this->registry->candidates([$domain => ['game' => $settings['game'] ?? null, 'publisher_hint' => $item['publisher_hint'],
            'groups' => array_slice($item['groups'], 0, 16)]]);
        return ['domain' => $domain];
    }

    public static function discoverable(array $item): bool
    {
        return $item['type'] === 'A' && $item['phase'] !== 'idle' && empty($item['background']) && empty($item['background_hint'])
            && empty($item['shared']) && empty($item['cnames']) && !SmartDnsPublisherRegistry::blocked($item['name']);
    }

    public function pilotSample(string $id, string $sample): array
    {
        $session = $this->session($id);
        $report = $this->hostReport($session, 'diagnostic_read');
        $row = collect($report['items'])->firstWhere('sample', $sample);
        if (!$row || $row['type'] !== 'A' || !$row['asn'] || !empty($row['proxy']) || !empty($row['background_hint'])
                || $row['phase'] === 'idle' || empty($row['destinations']) || empty($row['rcodes'][0])) {
            $this->reject('یک پاسخ A معتبر، مشاهده‌شده روی همان اشتراک و شبکهٔ آزمایشی، انتخاب کنید.');
        }
        $settings = $this->configuration($session);
        $network = $settings['network_scope'] ?? null;
        $host = SmartDnsInstance::findOrFail($session->host_id);
        $binding = $this->dns->diagnosticSelector($host, (int) $session->subject, $settings['transport']);
        if (!$binding || $binding !== ($settings['capture_binding'] ?? null)) $this->reject('اثبات کنترل مبدأ این نشست باید تجدید شود.');
        if (!$host || $network !== $this->networkScope((int) $session->service_id, $host, (int) $session->subject)) $network = null;
        return $row + ['service_id' => (int) $session->service_id, 'host_id' => (int) $session->host_id,
            'subject' => (int) $session->subject, 'scenario' => $report['configuration']['scenario'], 'network_scope' => $network,
            'gaming_identity' => $settings['gaming_claim']['identity'] ?? null, 'capture_binding' => $settings['capture_binding'] ?? null,
            'qa_session' => (bool) ($settings['qa_session'] ?? false)];
    }

    public function stop(string $id): array
    {
        $session = $this->session($id);
        $report = $this->hostReport($session, 'diagnostic_stop');
        DB::table(self::SESSIONS)->where('id', $id)->update(['ends_at' => min(time(), $session->ends_at),
            'configuration' => json_encode($this->configuration($session) + ['stopped_at' => time()], JSON_THROW_ON_ERROR)]);
        return $report;
    }

    public function observe(string $id, array $data): int
    {
        $session = $this->session($id);
        if (SmartDnsGaming::qaOnly($session->service_id) || !empty($this->configuration($session)['qa_session'])) $this->reject('نتایج سرویس QA فقط در گزارش موقت همان آزمون نگهداری می‌شوند.');
        $row = collect($this->hostReport($session, 'diagnostic_read')['items'])->firstWhere('sample', $data['sample']);
        if (!$row || !$row['resolver'] || !$row['route'] || $row['phase'] === 'idle' || !empty($row['background_hint'])) {
            $this->reject('یک نام مشاهده‌شده از همان مرحلهٔ آزمون را انتخاب کنید.');
        }
        $settings = $this->configuration($session);
        $host = SmartDnsInstance::findOrFail($session->host_id);
        $binding = $this->dns->diagnosticSelector($host, (int) $session->subject, $settings['transport']);
        if (!$binding || ($settings['capture_binding'] ?? null) !== $binding) $this->reject('اعتبار ثبت دستگاه تغییر کرده است. نشست تازه لازم است.');
        $variant = $settings['variant'];
        $isolated = ($variant['target'] ?? null) === $row['name'] && $variant['type'] === $row['type']
            && $variant['resolver'] === $row['resolver'] && $variant['route'] === $row['route'] && $variant['ecs'] === $row['ecs'];
        $network = null;
        if ($isolated && $data['method'] === 'device' && !empty($data['same_network']) && !empty($settings['network_scope'])
            && !empty($row['gaming_hint']) && ($host = SmartDnsInstance::find($session->host_id))) {
            $current = $this->networkScope((int) $session->service_id, $host, (int) $session->subject);
            if ($current === $settings['network_scope']) $network = $current;
        }
        $observedAt = $row['last_seen_at'] ?? null;
        if (!is_int($observedAt) || $observedAt < ($settings['started_at'] ?? PHP_INT_MAX) - 2
            || $observedAt > min(time() + 2, (int) $session->ends_at + 2)) $this->reject('زمان معتبر مشاهده در همان نشست لازم است.');
        $observedAt = min($observedAt, time());
        $observed = $row;
        $row = array_intersect_key($row, array_flip(['name', 'type', 'phase', 'asn', 'resolver', 'route', 'ecs', 'classification', 'confidence', 'proxy']));
        if ($network) {
            $row += ['shared' => (bool) ($observed['shared'] ?? false), 'aliased' => !empty($observed['cnames']),
                'proxy_path' => (bool) ($observed['proxy_path'] ?? false)];
            if (!empty($row['proxy']) && !$row['proxy_path']) $this->reject('هنوز بازگشت داده از مسیر پروکسی در همین نشست ثبت نشده است.');
            if ($row['type'] === 'A' && !$row['aliased'] && empty($row['proxy']) && !$row['shared']) {
                $row['destinations'] = array_values(array_filter($observed['destinations'] ?? [], SmartDnsProxyPilot::publicV4(...)));
            }
        }
        $evidence = $row + ['scenario' => $settings['scenario'], 'method' => $data['method'], 'isolated' => $isolated,
            'network_scope' => $network, 'capture_binding' => $binding,
            'gaming_identity' => $settings['gaming_claim']['identity'] ?? null,
            'attempts' => (int) $data['attempts'], 'successes' => (int) $data['successes'],
            'reference' => $data['reference'], 'reference_attempts' => (int) $data['reference_attempts'],
            'reference_successes' => (int) $data['reference_successes'], 'same_network' => (bool) $data['same_network'],
            'failure' => $data['failure'], 'proxy' => (bool) ($row['proxy'] ?? false),
            'forced_direct' => (bool) ($settings['force_direct'] ?? false)];
        if (!empty($data['reference_trial'])) {
            $evidence = $this->pairedEvidence($session, $evidence, (int) $data['reference_trial'], $observedAt);
        }
        $fingerprint = hash('sha256', $session->id.'|'.$data['sample']);
        DB::table(SmartDnsRuleBank::TRIALS)->insertOrIgnore(['service_id' => $session->service_id, 'session_id' => $session->id,
            'fingerprint' => $fingerprint, 'evidence_scope' => SmartDnsGamingEvidence::scope($evidence), 'observation' => json_encode($evidence, JSON_THROW_ON_ERROR), 'recorded_at' => $observedAt]);
        $trial = (int) DB::table(SmartDnsRuleBank::TRIALS)->where('fingerprint', $fingerprint)->value('id');
        $this->rules->suggest($trial);
        return $trial;
    }

    private function networkScope(int $service, SmartDnsInstance $host, int $subject): ?string
    {
        $grant = $this->dns->proxyGrant($host, $subject);
        return $grant ? SmartDnsGaming::network($service, $grant['ip']) : null;
    }

    private function pairedEvidence(object $session, array $evidence, int $reference, int $observedAt): array
    {
        $trial = DB::table(SmartDnsRuleBank::TRIALS)->where('id', $reference)->where('service_id', $session->service_id)
            ->where('session_id', '!=', $session->id)->whereBetween('recorded_at', [$observedAt - SmartDnsGamingEvidence::PAIR_SECONDS, $observedAt])->first();
        $baseline = $trial ? json_decode($trial->observation, true, flags: JSON_THROW_ON_ERROR) : [];
        $fixed = ['name', 'phase', 'type', 'asn', 'scenario', 'method', 'attempts'];
        $same = array_map(fn ($key) => $evidence[$key], $fixed) === array_map(fn ($key) => $baseline[$key] ?? null, $fixed);
        $baseline += ['proxy' => false];
        $factors = array_flip(['resolver', 'route', 'ecs', 'proxy']);
        $changed = array_filter(array_intersect_key($evidence, $factors), fn ($value, $key) => ($baseline[$key] ?? null) !== $value, ARRAY_FILTER_USE_BOTH);
        if (!$trial || ($evidence['capture_binding'] ?? null) !== ($baseline['capture_binding'] ?? null) || ($evidence['network_scope'] ?? null) !== ($baseline['network_scope'] ?? null)
                || (!empty($evidence['proxy']) && empty($baseline['forced_direct'])) || empty($baseline['isolated']) || !$evidence['isolated'] || !$evidence['asn'] || $evidence['method'] !== 'device'
                || !$evidence['same_network'] || $evidence['reference'] !== 'previous-variant'
                || ($evidence['gaming_identity'] ?? null) !== ($baseline['gaming_identity'] ?? null)
                || !$same || count($changed) !== 1) {
            $this->reject('مرجع ثبت‌شده باید همان نام، نوع رکورد، شبکه و مرحله را با تغییر فقط یک متغیر پوشش دهد.');
        }
        return array_replace($evidence, ['reference_trial' => $reference, 'reference_session' => $trial->session_id,
            'reference_proxy' => $baseline['proxy'],
            'reference_recorded_at' => (int) $trial->recorded_at, 'reference_attempts' => $baseline['attempts'],
            'reference_successes' => $baseline['successes']]);
    }

    private function write(object $session, SmartDnsInstance $host, string $phase): void
    {
        $stored = $this->configuration($session);
        $selector = $this->dns->diagnosticSelector($host, (int) $session->subject, $stored['transport']);
        if (!$selector || ($stored['capture_binding'] ?? null) !== $selector) $this->reject('این اشتراک مبدأ ثبت‌شده و اختصاصی یا توکن DoH معتبر ندارد.');
        $configuration = ['subject' => (int) $session->subject, 'selector' => $selector, 'expires' => (int) $session->ends_at,
            'phase' => $phase, 'transport' => $stored['transport'], 'variant' => $stored['variant'], 'observe_name' => $stored['observe_name'] ?? null,
            'force_direct' => (bool) ($stored['force_direct'] ?? false)];
        if (!empty($stored['gaming_claim'])) {
            $claim = $this->knowledge->declaration($stored['variant']['target']);
            if (($claim['identity'] ?? null) !== $stored['gaming_claim']['identity']) $this->reject('مرجع مالکیت دامنه تغییر کرده است.');
            $configuration['gaming_claim'] = $claim;
        }
        $this->command($host, 'diagnostic_write', $session->id, $configuration);
    }

    private function hostReport(object $session, string $action): array
    {
        $host = SmartDnsInstance::findOrFail($session->host_id);
        $value = $this->command($host, $action, $session->id)['report'] ?? ['items' => [], 'dropped' => 0];
        $snapshot = $this->knowledge->catalog();
        $index = $this->knowledge->index($snapshot);
        $matches = $this->knowledge->lookup(array_column($value['items'], 'name'));
        $learning = empty($this->configuration($session)['qa_session']) && SmartDnsGaming::selected((int) $session->service_id);
        $scenario = $this->configuration($session)['scenario'];
        $phases = [];
        $dependencies = [];
        foreach ($value['items'] as $item) {
            $phases[$item['name']][$item['phase']] = true;
            foreach ($item['cnames'] as $alias) $dependencies[$alias][$item['name']] = true;
        }
        $observations = [];
        foreach ($value['items'] as &$item) {
            $item['sample'] = hash('sha256', json_encode(array_intersect_key($item,
                array_flip(['phase', 'name', 'type', 'asn', 'resolver', 'route', 'ecs', 'proxy'])), JSON_THROW_ON_ERROR));
            $sharedAlias = count(array_filter($item['cnames'], fn ($alias) => count($dependencies[$alias]) > 1)) > 0;
            $hint = $this->knowledge->hint($item['name'], $scenario, $index, $matches[$item['name']] ?? []);
            $item += $hint + $this->classify($item, $phases[$item['name']], $sharedAlias || $hint['background_hint']);
            if ($learning && ($item['count'] ?? 0) >= 1 && self::discoverable($item) && ($hint['gaming_hint']
                    || ($this->configuration($session)['observe_name'] ?? $this->configuration($session)['variant']['target'] ?? null) === $item['name'])
                && !$this->knowledge->declaration($item['name'])) {
                $observations[$item['name']] = ['game' => $this->configuration($session)['game'] ?? null, 'publisher_hint' => $hint['publisher_hint'], 'groups' => array_slice($hint['groups'], 0, 16),
                    'catalog_version' => $snapshot['version'] ?? null];
            }
        }
        unset($item);
        $this->registry->candidates($observations);
        return $value + ['configuration' => array_diff_key($this->configuration($session), ['network_scope' => true, 'capture_binding' => true]), 'ends_at' => (int) $session->ends_at,
            'knowledge_lookup' => $this->knowledge->lookupState(), 'knowledge' => array_intersect_key($snapshot, array_flip(['source', 'version', 'license', 'updated_at', 'checked_at', 'installed_at', 'published_at', 'index_sha256']))];
    }

    private function classify(array $item, array $phases, bool $sharedAlias): array
    {
        $tokens = ['authentication' => 'auth|login|identity|oauth|signin', 'api' => 'api|gateway',
            'images' => 'img|images?|thumb(nail)?s?|artwork', 'video' => 'video|vod|media|stream',
            'download' => 'download|patch|update|content', 'gameplay' => 'match|gameplay|lobby|session|realtime'];
        $shared = $sharedAlias || count(array_diff(array_keys($phases), ['idle'])) > 1 ||
            preg_match('/(?:^|[.-])(cdn|edge|akamai|cloudfront|fastly)(?:[.-]|$)/i', implode('.', $item['cnames'])) === 1;
        $category = 'unknown';
        foreach ($tokens as $candidate => $pattern) {
            if (preg_match('/(?:^|[.-])(?:'.$pattern.')(?:[.-]|$)/i', $item['name'])) {
                $category = $candidate;
                break;
            }
        }
        $confidence = $category === 'unknown' ? 0.15 : 0.45;
        if ($shared || isset($phases['idle'])) $confidence = min($confidence, 0.25);
        return ['classification' => $category, 'confidence' => $confidence, 'shared' => $shared,
            'background' => isset($phases['idle'])];
    }

    private function validateVariant(SmartDnsInstance $service, array $variant): void
    {
        if (SmartDnsGaming::selected($service->id) && (!($target = $variant['target'])
                || !$this->knowledge->gaming($target, $this->knowledge->index($this->knowledge->catalog())))) {
            $this->reject('آزمون تغییر Resolver در سرویس Gaming به یک نام معتبر متعلق به ناشر بازی نیاز دارد.');
        }
        $catalog = array_column(config('smartdns.resolver.catalog'), null, 'id');
        $resolver = $catalog[$variant['resolver']] ?? null;
        if (!$resolver || ($variant['ecs'] && !$resolver['ecs'])
                || ($variant['route'] === 'remote' && empty($service->configuration['managed_tunnel']))) {
            $this->reject('ترکیب بالادست، مسیر یا ECS روی این سرویس قابل آزمایش نیست.');
        }
    }

    private function session(string $id): object
    {
        $row = DB::table(self::SESSIONS)->where('id', $id)->where('ends_at', '>', time() - self::RETAIN_SECONDS)->first();
        abort_if(!$row, 404);
        return $row;
    }

    private function configuration(object $session): array
    {
        return json_decode($session->configuration, true, flags: JSON_THROW_ON_ERROR);
    }

    private function command(SmartDnsInstance $host, string $action, string $session, array $configuration = []): array
    {
        $owner = $host->owner_id;
        try {
            return $this->remote->withinBudget(25, fn () => $this->remote->request('smartdns', $host->server, $action,
                ['owner' => $owner, 'session' => $session, 'configuration' => $configuration]));
        } catch (\Throwable $error) {
            $code = $error->getMessage();
            $known = preg_match('/^(?:invalid_)?diagnostic_[a-z_]+$/D', $code);
            $this->reject($known ? $code : 'ارتباط با میزبان آزمایشی ممکن نبود.');
        }
    }

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['diagnostic' => $message]);
    }
}
