<?php

namespace App\Services;

use Illuminate\Support\Facades\{DB, Schema};

final class SmartDnsInventory
{
    public function __construct(
        private readonly SmartDnsPublisherRegistry $registry,
        private readonly SmartDnsKnowledge $catalog,
        private readonly SmartDnsGaming $gaming,
    ) {
    }

    public function bankCount(): ?int
    {
        $registry = array_keys($this->registry->current()['records']);
        $discovered = DB::table(SmartDnsPublisherRegistry::CANDIDATES)->orderByDesc('last_seen_at')->orderBy('domain')->limit(4096)->pluck('domain')->all();
        $local = array_values(array_unique(array_merge($registry, $discovered)));
        $catalog = $this->catalog->search('', 0, 1, $local);
        return $catalog['status'] === 'ready' ? $catalog['total'] + count($local) : null;
    }

    public function search(array $filters): array
    {
        $id = (int) $filters['service_id'];
        $offset = (int) ($filters['offset'] ?? 0);
        $q = mb_strtolower(trim($filters['q'] ?? ''));
        $path = $filters['path'] ?? 'all';
        $limit = (int) ($filters['limit'] ?? 40);
        $head = $this->registry->current();
        $records = $head['records'];
        $routes = $this->gaming->domainRoutes($id);
        $paths = [];
        foreach ($routes as $domain => $decision) $paths[$domain] = $decision['route'];
        if (SmartDnsGaming::selected($id)) {
            foreach ($this->gaming->decisions($id)['routes'] as $rule) {
                $paths[$rule['domain']] ??= 'scoped';
            }
        }
        if (Schema::hasTable(SmartDnsComparison::TABLE)) {
            foreach (DB::table(SmartDnsComparison::TABLE)->where('service_id', $id)->where('expires_at', '>', time())->pluck('plan') as $plan) {
                $plan = json_decode($plan, true, flags: JSON_THROW_ON_ERROR);
                if (isset($plan['variant']['target']) && empty($plan['terminal'])) $paths[$plan['target']] = 'review';
            }
        }
        $drafts = DB::table(SmartDnsPublisherRegistry::VERSIONS)->whereNull('reviewed_at')->where('parent', $head['version'])
            ->orderByDesc('created_at')->limit(20)->get(['digest', 'created_at']);
        $discovered = [];
        if (Schema::hasTable(SmartDnsPublisherRegistry::CANDIDATES)) {
            foreach (DB::table(SmartDnsPublisherRegistry::CANDIDATES)->orderByDesc('last_seen_at')->orderBy('domain')->limit(4096)->get(['domain', 'indicators']) as $row) {
                $discovered[$row->domain] = json_decode($row->indicators, true, flags: JSON_THROW_ON_ERROR);
                if (!isset($records[$row->domain])) $records[$row->domain] = [];
                if (!$this->catalog->declaration($row->domain)) $paths[$row->domain] ??= 'review';
            }
        }
        foreach ($paths as $domain => $_) $records[$domain] ??= [];
        ksort($records);
        $matches = [];
        foreach ($records as $domain => $record) {
            $route = $paths[$domain] ?? 'direct';
            if ($path !== 'all' && $path !== $route && !($path === 'proxy' && $route === 'scoped')) continue;
            $hint = $discovered[$domain] ?? [];
            $game = $record['game'] ?? $hint['game'] ?? null;
            $publisher = $record['publisher'] ?? $hint['publisher_hint'] ?? null;
            if ($q !== '' && !str_contains($domain, $q) && mb_stripos($game.' '.$publisher, $q) === false) continue;
            $matches[] = ['domain' => $domain, 'game' => $game ?? $publisher,
                'route' => $route, 'checkable' => SmartDnsPublisherRegistry::publicName($domain),
                'review' => $route === 'review' && isset($discovered[$domain]) && !$this->catalog->declaration($domain)
                    ? ['publisher' => $publisher, 'game' => $record['game'] ?? null, 'source' => $record['source'] ?? null,
                        'purpose' => $record['category'] ?? null] : null];
        }
        $total = count($matches);
        $rows = array_slice($matches, $offset, $limit);
        $catalogState = null;
        if (in_array($path, ['all', 'direct'], true)) {
            $catalog = $this->catalog->search($q, max(0, $offset - $total), max(1, $limit - count($rows)), array_keys($records));
            $catalogState = $catalog['status'];
            $total += $catalog['total'];
            if (count($rows) < $limit) {
                foreach ($catalog['rows'] as [$domain, $game]) {
                    $rows[] = ['domain' => $domain, 'game' => $game, 'route' => 'direct',
                        'checkable' => SmartDnsPublisherRegistry::publicName($domain)];
                }
            }
        }
        return ['rows' => $rows, 'total' => $total, 'more' => $offset + count($rows) < $total,
            'drafts' => $drafts, 'catalog_state' => $catalogState];
    }

    public function browse(array $filters): array
    {
        $scope = (int) $filters['service_id'];
        $offset = (int) ($filters['offset'] ?? 0);
        $head = $this->registry->current();
        $records = $head['records'];
        $rows = [];
        $seen = 0;
        $accept = function (array $row) use ($filters, $offset, &$seen, &$rows) {
            foreach (['domain', 'game', 'publisher', 'source', 'purpose', 'status'] as $field) {
                $needle = trim($filters[$field] ?? '');
                if ($needle !== '' && mb_stripos((string) ($row[$field] ?? ''), $needle) === false) return;
            }
            if ($seen++ >= $offset && count($rows) < 41) $rows[] = $row;
        };
        $kind = $filters['kind'] ?? 'all';
        if ($kind !== 'rule') {
            foreach ($records as $name => $record) {
                $review = $record['review'] ?? null;
                $accept(['kind' => 'domain', 'domain' => $name, 'publisher' => $record['publisher'], 'game' => $record['game'] ?? null,
                    'purpose' => $record['category'], 'source' => $record['source'], 'status' => $review && $review['review_by'] > time() ? 'reviewed' : 'known']);
            }
        }
        if ($kind !== 'domain' && count($rows) <= 40) {
            $query = DB::table(SmartDnsRuleBank::RULES)->where('service_id', $scope)->orderByDesc('id');
            foreach ($query->cursor() as $row) {
                $rule = json_decode($row->specification, true, flags: JSON_THROW_ON_ERROR);
                $identity = $records[$rule['domain']] ?? [];
                $accept(['kind' => 'rule', 'id' => $row->id, 'domain' => $rule['domain'], 'game' => $rule['service'],
                    'publisher' => $identity['publisher'] ?? null, 'source' => !empty($rule['automatically_suggested']) ? 'device' : 'admin',
                    'purpose' => $rule['traffic'], 'status' => $row->status, 'expires' => $rule['expires'] ?? null,
                    'resolver' => $rule['resolver'], 'asn' => $rule['asn'], 'route' => $rule['route'], 'ecs' => $rule['ecs']]);
                if (count($rows) > 40) break;
            }
        }
        $name = strtolower(rtrim(trim($filters['domain'] ?? ''), '.'));
        $matches = $kind !== 'rule' && SmartDnsPublisherRegistry::publicName($name) ? $this->catalog->lookup([$name]) : null;
        return ['rows' => array_slice($rows, 0, 40), 'more' => count($rows) > 40,
            'drafts' => DB::table(SmartDnsPublisherRegistry::VERSIONS)->whereNull('reviewed_at')->where('parent', $head['version'])
                ->orderByDesc('created_at')->limit(20)->get(['digest','created_at']),
            'catalog_groups' => $matches === null ? null : array_values(array_unique(array_column($matches[$name] ?? [], 1))),
            'catalog_state' => $matches === null ? null : $this->catalog->lookupState()];
    }
}
