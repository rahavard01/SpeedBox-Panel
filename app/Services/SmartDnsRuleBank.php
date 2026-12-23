<?php

namespace App\Services;

use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Validation\ValidationException;

final class SmartDnsRuleBank
{
    public const RULES = 'speedbox_smart_dns_rules';
    public const VERSIONS = 'speedbox_smart_dns_rule_versions';
    public const HEAD = 'speedbox_smart_dns_rule_head';
    public const TRIALS = 'speedbox_smart_dns_trials';
    public const EVIDENCE_SECONDS = 2592000;

    public function state(): array
    {
        $version = DB::table(self::HEAD)->where('id', 1)->value('version_id');
        $published = array_column($this->snapshot($version), 'compiled', 'id');
        return [
            'version' => $version,
            'rules' => DB::table(self::RULES)->orderByDesc('id')->limit(120)->get()->map(fn ($row) =>
                $this->rule($row) + ['reviewed_evidence' => $published[$row->id] ?? null]),
            'versions' => DB::table(self::VERSIONS)->select(['id', 'parent_id', 'rollback_of', 'published_at'])->orderByDesc('id')->limit(20)->get(),
            'trials' => DB::table(self::TRIALS)->orderByDesc('id')->limit(120)->get()->map(fn ($row) => [
                'id' => (int) $row->id, 'service_id' => (int) $row->service_id, 'recorded_at' => (int) $row->recorded_at,
            ] + array_diff_key(json_decode($row->observation, true, flags: JSON_THROW_ON_ERROR), ['network_scope' => true, 'destinations' => true, 'capture_binding' => true])),
        ];
    }

    public function runtime(int $scope, bool $withRegistryEvidence = false): ?array
    {
        if (!Schema::hasTable(self::HEAD)) return null;
        $json = DB::table(self::HEAD.' as head')->join(self::VERSIONS.' as revisions', 'revisions.id', '=', 'head.version_id')
            ->where('head.id', 1)->value('revisions.rules');
        if (!$json) return null;
        $evidence = [];
        foreach (json_decode($json, true, flags: JSON_THROW_ON_ERROR) as $rule) {
            if ($rule['service_id'] !== $scope || $rule['compiled']['expires'] <= time()) continue;
            $entry = $rule['compiled'];
            if (!$withRegistryEvidence) unset($entry['verified_identities']);
            $evidence[] = $entry;
        }
        if (!$evidence) return null;
        return ['revision' => (int) hexdec(substr(hash('sha256', json_encode($evidence, JSON_THROW_ON_ERROR)), 0, 12)),
            'evidence' => $evidence];
    }

    public function propose(array $data): int
    {
        $data['domain'] = strtolower(rtrim($data['domain'], '.'));
        $data['apex'] = $data['match'] === 'suffix' && (bool) ($data['apex'] ?? false);
        $data['ecs'] = (bool) $data['ecs'];
        $data['service_id'] = (int) $data['service_id'];
        $data['asn'] = (int) $data['asn'];
        $data['trial_ids'] = array_values(array_unique(array_map('intval', $data['trial_ids'])));
        return DB::table(self::RULES)->insertGetId(['service_id' => $data['service_id'], 'status' => 'proposed',
            'specification' => json_encode($data, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
    }

    public function suggest(int $id): void
    {
        if (!Schema::hasColumn(self::RULES, 'recommendation_key')) return;
        $trial = DB::table(self::TRIALS)->find($id);
        if (!$trial) return;
        $data = json_decode($trial->observation, true, flags: JSON_THROW_ON_ERROR);
        if (empty($data['reference_session']) || empty($data['asn']) || !empty($data['proxy']) || !empty($data['reference_proxy'])) return;
        $fields = array_flip(['name', 'type', 'phase', 'scenario', 'asn', 'resolver', 'route', 'ecs']);
        $scope = array_intersect_key($data, $fields);
        ksort($scope);
        $key = hash('sha256', json_encode([$trial->service_id, $scope, intdiv(time(), self::EVIDENCE_SECONDS)], JSON_THROW_ON_ERROR));
        if (DB::table(self::RULES)->where('recommendation_key', $key)->exists()) return;
        $ids = [];
        foreach (DB::table(self::TRIALS)->where('service_id', $trial->service_id)
            ->where('observation->name', $data['name'])->where('observation->phase', $data['phase'])
            ->where('recorded_at', '>', time() - self::EVIDENCE_SECONDS)->orderByDesc('id')->limit(160)->get() as $related) {
            $sample = json_decode($related->observation, true, flags: JSON_THROW_ON_ERROR);
            if (!empty($sample['reference_session']) && empty($sample['proxy']) && empty($sample['reference_proxy'])
                && array_intersect_key($sample, $fields) == $scope) {
                $ids[] = (int) $related->id;
                if (count($ids) >= 32) break;
            }
        }
        $proposal = $scope + ['id' => 0, 'domain' => $data['name'], 'match' => 'exact', 'apex' => false,
            'service_id' => (int) $trial->service_id, 'service' => $data['scenario'], 'traffic' => $data['classification'],
            'expires' => time() + 7 * 86400, 'proxy_assessment' => 'unknown', 'trial_ids' => $ids, 'automatically_suggested' => true];
        try {
            $this->compile($proposal);
        } catch (ValidationException) {
            return;
        }
        unset($proposal['id'], $proposal['name']);
        DB::table(self::RULES)->insertOrIgnore(['recommendation_key' => $key, 'service_id' => $proposal['service_id'],
            'status' => 'proposed', 'specification' => json_encode($proposal, JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now()]);
    }

    public function review(int $id, string $status): ?int
    {
        return DB::transaction(function () use ($id, $status) {
            $head = DB::table(self::HEAD)->where('id', 1)->lockForUpdate()->first();
            $row = DB::table(self::RULES)->where('id', $id)->lockForUpdate()->first();
            abort_if(!$row, 404);
            $wasApproved = $row->status === 'approved';
            $active = $this->snapshot($head->version_id);
            $active = array_values(array_filter($active, fn ($rule) => $rule['id'] !== $id && $rule['compiled']['expires'] > time()));
            if ($status === 'approved') {
                $rule = $this->rule($row);
                $rule['status'] = 'approved';
                $rule['compiled'] = $this->compile($rule);
                $active[] = $rule;
                $this->validateSnapshot($active);
            }
            DB::table(self::RULES)->where('id', $id)->update(['status' => $status, 'updated_at' => now()]);
            return $wasApproved || $status === 'approved' ? $this->publish($head->version_id, $active) : null;
        }, 3);
    }

    public function rollback(int $version, ?int $scope = null): int
    {
        return DB::transaction(function () use ($version, $scope) {
            $head = DB::table(self::HEAD)->where('id', 1)->lockForUpdate()->first();
            $active = array_values(array_filter($this->snapshot($version), fn ($rule) => $rule['compiled']['expires'] > time()));
            if ($scope !== null) $active = array_values(array_filter($active, fn ($rule) => $rule['service_id'] === $scope));
            foreach ($active as &$rule) $rule['compiled'] = $this->compile($rule);
            unset($rule);
            $reviewedIds = array_column($active, 'id');
            if ($scope !== null && $head->version_id) {
                foreach ($this->snapshot($head->version_id) as $other) {
                    if ($other['service_id'] !== $scope && $other['compiled']['expires'] > time()) $active[] = $other;
                }
            }
            $this->validateSnapshot($active);
            DB::table(self::RULES)->where('status', 'approved')->when($scope !== null, fn ($q) => $q->where('service_id', $scope))
                ->update(['status' => 'experimental', 'updated_at' => now()]);
            DB::table(self::RULES)->whereIn('id', $reviewedIds)->update(['status' => 'approved', 'updated_at' => now()]);
            return $this->publish($head->version_id, $active, $version);
        }, 3);
    }

    private function rule(object $row): array
    {
        return ['id' => (int) $row->id, 'status' => $row->status] + json_decode($row->specification, true, flags: JSON_THROW_ON_ERROR);
    }

    private function snapshot(?int $version): array
    {
        if (!$version) return [];
        $data = DB::table(self::VERSIONS)->where('id', $version)->value('rules');
        abort_if($data === null, 404);
        return json_decode($data, true, flags: JSON_THROW_ON_ERROR);
    }

    private function publish(?int $parent, array $rules, ?int $rollback = null): int
    {
        usort($rules, fn ($a, $b) => $a['id'] <=> $b['id']);
        $version = DB::table(self::VERSIONS)->insertGetId(['parent_id' => $parent, 'rollback_of' => $rollback,
            'rules' => json_encode($rules, JSON_THROW_ON_ERROR), 'published_at' => time()]);
        DB::table(self::HEAD)->where('id', 1)->update(['version_id' => $version]);
        return $version;
    }

    private function validateSnapshot(array $rules): void
    {
        $selectors = [];
        $counts = [];
        foreach ($rules as $rule) {
            $selector = implode('|', [$rule['service_id'], $rule['asn'], $rule['domain'], $rule['match'], $rule['type']]);
            if (isset($selectors[$selector])) $this->reject('قانون تأییدشدهٔ هم‌اولویت وجود دارد. ابتدا قانون قبلی را پس بگیرید.');
            $selectors[$selector] = true;
            $scope = $rule['service_id'];
            $counts[$scope] = ($counts[$scope] ?? 0) + 1;
            if ($counts[$scope] + count(config('smartdns.resolver.evidence', [])) > 128) $this->reject('سقف قوانین این سرویس تکمیل شده است.');
        }
    }

    private function compile(array $rule): array
    {
        $now = time();
        $providers = array_column(config('smartdns.resolver.catalog'), null, 'id');
        $service = \App\Models\SmartDnsInstance::find($rule['service_id']);
        $configuration = $service?->configuration ?? [];
        if (!$service || !$service->enabled || !array_key_exists('upstream', $configuration) || $configuration['upstream'] !== null
            || ($rule['route'] === 'remote' && empty($service->configuration['managed_tunnel']))
            || !isset($providers[$rule['resolver']]) || ($rule['ecs'] && !$providers[$rule['resolver']]['ecs'])
            || $rule['expires'] <= $now || $rule['expires'] > $now + self::EVIDENCE_SECONDS) {
            $this->reject('محدوده، بالادست یا زمان اعتبار قانون برای این سرویس قابل اعمال نیست.');
        }
        $trials = DB::table(self::TRIALS)->where('service_id', $rule['service_id'])->whereIn('id', $rule['trial_ids'])->get();
        $sessions = $references = $names = $identities = [];
        $attempts = $successes = $referenceAttempts = $referenceSuccesses = 0;
        $expires = $rule['expires'];
        foreach ($trials as $trial) {
            $data = json_decode($trial->observation, true, flags: JSON_THROW_ON_ERROR);
            if ($trial->recorded_at + self::EVIDENCE_SECONDS <= $now || $data['method'] !== 'device'
                || !empty($data['proxy']) || !empty($data['reference_proxy'])
                || !$data['same_network'] || empty($data['isolated']) || empty($data['reference_session'])
                || $data['reference_recorded_at'] + self::EVIDENCE_SECONDS <= $now
                || $data['asn'] !== $rule['asn'] || $data['type'] !== $rule['type']
                || $data['phase'] !== $rule['phase'] || $data['scenario'] !== $rule['scenario']
                || $data['resolver'] !== $rule['resolver'] || $data['route'] !== $rule['route'] || $data['ecs'] !== $rule['ecs']
                || !$data['reference_attempts'] || $data['reference_attempts'] !== $data['attempts']
                || !$this->matches($data['name'], $rule)) {
                continue;
            }
            // Repeated samples and reused baselines do not add independent runs.
            if (isset($sessions[$trial->session_id]) || isset($references[$data['reference_session']])) continue;
            $sessions[$trial->session_id] = true;
            $references[$data['reference_session']] = true;
            $names[$data['name']] = true;
            $identities[$data['name']][$data['gaming_identity'] ?? ''] = true;
            $attempts += $data['attempts'];
            $successes += $data['successes'];
            $referenceAttempts += $data['reference_attempts'];
            $referenceSuccesses += $data['reference_successes'];
            $expires = min($expires, $trial->recorded_at + self::EVIDENCE_SECONDS, $data['reference_recorded_at'] + self::EVIDENCE_SECONDS);
        }
        if (count($sessions) < 2 || $attempts < 20 || $referenceAttempts < 20 || $attempts > 100000
            || $successes * 10 < $attempts * 9 || $successes * $referenceAttempts <= $referenceSuccesses * $attempts
            || ($rule['match'] !== 'exact' && (count($names) < 2 || ($rule['apex'] && !isset($names[$rule['domain']]))))) {
            $this->reject('تأیید به دو نشست مستقل و دست‌کم ۲۰ آزمون جفتی واقعی روی همان شبکه نیاز دارد. موفقیت گزینهٔ جدید باید حداقل ۹۰٪ و بهتر از مرجع باشد.');
        }
        return ['rule_id' => $rule['id'], 'asn' => $rule['asn'], 'suffix' => $rule['domain'], 'match' => $rule['match'],
            'apex' => $rule['apex'], 'type' => $rule['type'], 'resolver' => $rule['resolver'], 'route' => $rule['route'],
            'ecs' => $rule['ecs'], 'attempts' => $attempts, 'successes' => $successes, 'expires' => $expires,
            'verified_names' => array_keys($names), 'verified_identities' => array_map('array_keys', $identities)];
    }

    private function matches(string $name, array $rule): bool
    {
        $suffix = $rule['domain'];
        if ($name === $suffix) return $rule['match'] === 'exact' || $rule['apex'];
        if ($rule['match'] === 'exact' || !str_ends_with($name, '.'.$suffix)) return false;
        return $rule['match'] === 'suffix' || substr_count($name, '.') === 1 + substr_count($suffix, '.');
    }

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['rule' => $message]);
    }
}
