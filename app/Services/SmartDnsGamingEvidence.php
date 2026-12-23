<?php

namespace App\Services;

final class SmartDnsGamingEvidence
{
    public const WINDOW = SmartDnsRuleBank::EVIDENCE_SECONDS;
    public const PAIR_SECONDS = 900;

    public static function scope(array $sample): ?string
    {
        if (empty($sample['network_scope']) || empty($sample['name'])) return null;
        return hash('sha256', json_encode(array_map(fn ($key) => $sample[$key] ?? null,
            ['name', 'asn', 'network_scope', 'type', 'scenario', 'phase']), JSON_THROW_ON_ERROR));
    }

    private const RECENT = 7 * 86400;
    private const COOLDOWN = 900;

    public function evaluate(array $rows, SmartDnsKnowledge $knowledge, array $index, int $now): array
    {
        $scopes = $directScopes = $states = [];
        foreach ($rows as $row) {
            $sample = $row['sample'];
            if (!in_array($sample['type'] ?? null, ['A', 'AAAA', 'HTTPS', 'SVCB', 'CNAME'], true)
                || ($sample['method'] ?? null) !== 'device' || empty($sample['isolated'])
                || empty($sample['same_network']) || empty($sample['asn']) || empty($sample['network_scope'])
                || !preg_match('/^[a-f0-9]{64}$/D', $sample['network_scope'])
                || $row['at'] <= $now - self::WINDOW || $row['at'] > $now) continue;
            $labels = $knowledge->gaming($sample['name'], $index);
            if (!$labels || empty($labels['identity']) || $labels['identity'] !== ($sample['gaming_identity'] ?? null) || $sample['phase'] === 'idle') {
                $reason = $labels ? 'identity_unverified' : 'unknown_or_unrelated';
                $states[$reason] = ($states[$reason] ?? 0) + 1;
                continue;
            }
            $key = implode('|', [$sample['name'], $sample['asn'], $sample['network_scope'], $sample['scenario'], $sample['phase']]);
            if (empty($sample['proxy'])) $directScopes[$key.'|'.$sample['type']][] = $row;
            if ($sample['type'] !== 'A' || empty($labels['purpose']) || !empty($sample['shared']) || !empty($sample['aliased']) || !empty($sample['cnames'])
                || in_array($sample['phase'], ['video', 'download', 'images', 'gameplay'], true)) {
                $states['purpose_or_target_ineligible'] = ($states['purpose_or_target_ineligible'] ?? 0) + 1;
                continue;
            }
            $scopes[$key][] = $row + $labels;
        }

        $active = [];
        foreach ($scopes as $observations) {
            $first = $observations[0];
            $scope = ['domain' => $first['sample']['name'], 'asn' => (int) $first['sample']['asn'], 'identity' => $first['identity'] ?? null,
                'network' => $first['sample']['network_scope'], 'owner' => $first['owner'], 'purpose' => $first['purpose']];
            [$reason, $route] = $this->decide($observations, $now);
            $states[$reason] = ($states[$reason] ?? 0) + 1;
            if ($route) $active[] = $scope + $route;
        }
        return ['routes' => $active, 'states' => $states,
            'resolver' => array_values(array_filter(array_map($this->directPreference(...), array_values($directScopes))))];
    }

    private function directPreference(array $rows): ?array
    {
        $byId = array_column($rows, null, 'id');
        $groups = [];
        foreach ($rows as $row) {
            $trial = $row['sample'];
            $other = $byId[$trial['reference_trial'] ?? 0] ?? null;
            if (!$other || $row['session'] === $other['session'] || $row['at'] < $other['at'] || $row['at'] - $other['at'] > self::PAIR_SECONDS) continue;
            $base = $other['sample'];
            if (empty($trial['capture_binding']) || $trial['capture_binding'] !== ($base['capture_binding'] ?? null)
                || $trial['scenario'] !== $base['scenario'] || $trial['phase'] !== $base['phase'] || $trial['attempts'] !== $base['attempts']) continue;
            $factors = ['resolver', 'route', 'ecs'];
            $changes = array_filter($factors, fn ($field) => $trial[$field] !== $base[$field]);
            if (count($changes) !== 1) continue;
            $key = implode('|', [$trial['scenario'], $trial['phase'], $trial['resolver'], $trial['route'], (int) $trial['ecs']]);
            $groups[$key][] = [$row, $other];
        }
        $eligible = [];
        foreach ($groups as $pairs) {
            $seen = $ids = [];
            $attempts = $successes = $baseline = 0;
            $expires = PHP_INT_MAX;
            foreach ($pairs as [$trial, $other]) {
                if (isset($seen[$trial['session']]) || isset($seen[$other['session']])) continue;
                $data = $trial['sample'];
                $seen[$trial['session']] = $seen[$other['session']] = true;
                $ids[] = $trial['id'];
                $expires = min($expires, $other['at'] + self::WINDOW);
                $attempts += $data['attempts'];
                $successes += $data['successes'];
                $baseline += $other['sample']['successes'];
            }
            if (count($ids) >= 2 && $attempts >= 20 && $successes * 10 >= $attempts * 9 && ($successes - $baseline) * 5 >= $attempts) {
                $eligible[] = array_intersect_key($data, array_flip(['type', 'asn', 'resolver', 'route', 'ecs'])) + [
                    'suffix' => $data['name'], 'match' => 'exact', 'apex' => false, 'network' => $data['network_scope'],
                    'rule_id' => (int) hexdec(substr(hash('sha256', implode('|', $ids)), 0, 12)),
                    'attempts' => $attempts, 'successes' => $successes, 'expires' => $expires, 'verified_names' => [$data['name']],
                ];
                if (!empty($data['gaming_identity'])) $eligible[array_key_last($eligible)]['identity'] = $data['gaming_identity'];
            }
        }
        usort($eligible, fn ($a, $b) => [-$a['successes'] / $a['attempts'], -$a['attempts'], $a['route'] !== 'local', $a['ecs'], $a['resolver']]
            <=> [-$b['successes'] / $b['attempts'], -$b['attempts'], $b['route'] !== 'local', $b['ecs'], $b['resolver']]);
        return $eligible[0] ?? null;
    }

    private function decide(array $rows, int $now): array
    {
        $byId = array_column($rows, null, 'id');
        $recoveries = [];
        foreach ($rows as $row) {
            $data = $row['sample'];
            if (!empty($data['forced_direct']) && empty($data['proxy']) && $data['attempts'] >= 3 && $data['successes'] * 10 >= $data['attempts'] * 9) {
                $recoveries[$row['session']] = $row['at'];
            }
        }
        rsort($recoveries, SORT_NUMERIC);
        $recovered = isset($recoveries[1]) && $recoveries[0] - end($recoveries) >= 30;
        $barrier = $recovered ? $recoveries[0] + self::COOLDOWN : 0;
        $states = $recovered ? 'direct_recovered' : 'need_device_evidence';
        $comparisons = [];
        foreach ($rows as $row) {
            $proxy = $row['sample'];
            $baseline = $byId[$proxy['reference_trial'] ?? 0] ?? null;
            if (empty($proxy['proxy']) || empty($proxy['proxy_path']) || !$baseline || $baseline['at'] <= $barrier || $proxy['attempts'] < 3
                || $row['session'] === $baseline['session'] || $row['at'] < $baseline['at'] || $row['at'] - $baseline['at'] > self::PAIR_SECONDS) continue;
            $direct = $baseline['sample'];
            if (empty($proxy['capture_binding']) || $proxy['capture_binding'] !== ($direct['capture_binding'] ?? null)
                || empty($direct['forced_direct']) || !empty($direct['proxy']) || !$this->failed($direct) || $proxy['attempts'] !== $direct['attempts']
                || $proxy['successes'] * 10 < $proxy['attempts'] * 9 || !$this->sameWindow($proxy, $direct)) continue;
            $targets = array_values(array_filter($direct['destinations'] ?? [], SmartDnsProxyPilot::publicV4(...)));
            if (!$targets) continue;
            $comparisons[implode('|', [$proxy['scenario'], $proxy['phase']])][] = [$row, $baseline, $targets];
        }
        foreach ($comparisons as $pairs) {
            $used = $variants = $ids = $times = [];
            $attempts = 0;
            $targets = null;
            foreach ($pairs as [$trial, $reference, $addresses]) {
                if (isset($used[$trial['session']]) || isset($used[$reference['session']])) continue;
                $common = $targets === null ? $addresses : array_values(array_intersect($targets, $addresses));
                if (!$common) { $states = 'destination_changed'; continue; }
                $targets = $common;
                $used[$trial['session']] = $used[$reference['session']] = true;
                $direct = $reference['sample'];
                $variants[implode('|', [$direct['resolver'], $direct['route'], (int) $direct['ecs']])] = true;
                $ids[] = $reference['id'];
                $ids[] = $trial['id'];
                $times[] = $reference['at'];
                $attempts += $trial['sample']['attempts'];
                if (count($variants) >= 2 && $attempts >= 12 && max($times) - min($times) >= 60) {
                    return [min($times) > $now - self::RECENT ? 'eligible' : 'eligible_with_live_checks',
                        ['targets' => array_slice($targets, 0, 3), 'evidence' => $ids,
                        'expires' => min($times) + self::WINDOW]];
                }
            }
        }
        return [$states, null];
    }

    private function failed(array $sample): bool
    {
        return $sample['attempts'] >= 3 && $sample['successes'] * 2 <= $sample['attempts']
            && in_array($sample['failure'], ['transport', 'service'], true);
    }

    private function sameWindow(array $proxy, array $direct): bool
    {
        foreach (['scenario', 'phase', 'resolver', 'route', 'ecs'] as $field) {
            if ($proxy[$field] !== $direct[$field]) return false;
        }
        return true;
    }
}
