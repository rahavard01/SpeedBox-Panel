<?php

namespace App\Services;

use Symfony\Component\Process\Process;

final class SmartDnsKnowledge
{
    private string $lookupState = 'unavailable';

    public function lookupState(): string { return $this->lookupState; }

    private const SCENARIOS = ['fifa-ea' => ['ea'], 'ps-store' => ['playstation'], 'ps-video' => ['playstation'], 'war-thunder' => ['gaijin']];
    private const BACKGROUND = ['spotify', 'youtube', 'netflix'];

    public function __construct(private readonly SmartDnsPublisherRegistry $registry)
    {
    }

    public function catalog(): array
    {
        $path = storage_path('app/private/smartdns-knowledge/current-v2.json');
        $statusPath = dirname($path).'/refresh-status.json';
        $last = is_file($statusPath) && filesize($statusPath) <= 4096 ? json_decode((string) file_get_contents($statusPath), true) : [];
        $last = is_array($last) ? array_intersect_key($last, array_flip(['last_attempt_at','last_successful_check_at','refresh_status','refresh_error'])) : [];
        if (is_file($path) && filesize($path) <= 4096) {
            $metadata = json_decode((string) file_get_contents($path), true);
            if (($metadata['schema'] ?? null) === 2 && ($metadata['source'] ?? null) === 'v2fly/domain-list-community'
                && preg_match('/^[a-f0-9]{64}$/D', $metadata['sha256'] ?? '')
                && preg_match('/^[a-f0-9]{64}$/D', $metadata['index_sha256'] ?? '')
                && is_file(dirname($path).'/'.$metadata['sha256'].'.sqlite3')) return $metadata + $last;
        }
        return $this->compatibilityCatalog() + $last;
    }

    private function compatibilityCatalog(): array
    {
        $paths = [storage_path('app/private/smartdns-knowledge/current.json'), base_path('scripts/smartdns/knowledge-seed.json')];
        foreach ($paths as $file) {
            if (!is_file($file) || filesize($file) > 1024 * 1024) continue;
            $snapshot = json_decode((string) file_get_contents($file), true);
            if (($snapshot['schema'] ?? null) === 1 && ($snapshot['source'] ?? null) === 'v2fly/domain-list-community'
                    && ($snapshot['license'] ?? null) === 'MIT' && is_array($snapshot['entries'] ?? null)) return $snapshot;
        }
        return [];
    }

    public function index(array $snapshot): array
    {
        if (($snapshot['schema'] ?? null) === 2) return [];
        $index = [];
        foreach ($snapshot['entries'] ?? [] as $entry) {
            if (is_array($entry) && count($entry) === 3 && in_array($entry[0], ['full', 'domain'], true)
                && is_string($entry[1]) && is_array($entry[2])) $index[$entry[0]][$entry[1]] = $entry[2];
        }
        return $index;
    }

    public function lookup(array $names, bool $patterns = false): array
    {
        $names = array_values(array_slice(array_unique(array_filter($names, SmartDnsPublisherRegistry::publicName(...))), 0, 256));
        $this->lookupState = 'unavailable';
        if (!$names || ($this->catalog()['schema'] ?? null) !== 2) return [];
        $process = new Process(['/usr/bin/python3', '-I', '-B', base_path('scripts/smartdns/knowledge_catalog.py'),
            storage_path('app/private/smartdns-knowledge'), $patterns ? 'patterns' : 'lookup'], base_path(),
            input: json_encode($names, JSON_THROW_ON_ERROR), timeout: 5);
        try {
            if ($process->run() !== 0 || strlen($process->getOutput()) > 3 * 1024 * 1024) return [];
            $data = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        } catch (\RuntimeException | \JsonException) {
            return [];
        }
        if (($data['status'] ?? null) !== 'ready') return [];
        $this->lookupState = 'ready';
        $matches = $data['matches'] ?? [];
        if ($patterns) {
            $compiled = [];
            foreach ($data['patterns'] ?? [] as [$body, $group, $attributes]) {
                $compiled[$body][] = ['regexp', $group, json_decode($attributes, true) ?? []];
            }
            foreach ($compiled as $body => $rows) {
                $separator = collect(['~', '#', '%', ':', ';', '!'])->first(fn ($char) => !str_contains($body, $char));
                if (!$separator) continue;
                // Pattern matches are optional diagnostic hints. PCRE is never used for admission.
                $regex = $separator.'(*LIMIT_MATCH=2000)(*LIMIT_DEPTH=100)'.$body.$separator.'u';
                foreach ($names as $name) {
                    if (@preg_match($regex, $name) === 1 && count($matches[$name] ?? []) < 256) {
                        $matches[$name] = array_slice(array_merge($matches[$name] ?? [], $rows), 0, 256);
                    }
                }
            }
        }
        return $matches;
    }

    public function search(string $q, int $offset, int $limit, array $exclude): array
    {
        $process = new Process(['/usr/bin/python3', '-I', '-B', base_path('scripts/smartdns/knowledge_catalog.py'),
            storage_path('app/private/smartdns-knowledge'), 'search'], base_path(),
            input: json_encode(compact('q', 'offset', 'limit', 'exclude') + ['inventory' => true], JSON_THROW_ON_ERROR), timeout: 5);
        try {
            if ($process->run() === 0) {
                $data = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
                if (($data['status'] ?? null) === 'ready') return $data;
            }
        } catch (\RuntimeException | \JsonException) {
        }
        return ['status' => 'unavailable', 'rows' => [], 'total' => 0];
    }

    public function hint(string $name, string $scenario, array $index, array $matches = []): array
    {
        $catalogGroups = array_column(array_filter($matches, fn ($row) => in_array($row[0], ['full', 'domain'], true)), 1);
        $groups = array_values(array_unique(array_merge($this->groups($name, $index), $catalogGroups)));
        $registry = $this->registry->current()['records'];
        $verified = $registry[$name] ?? null;
        $publisherDomain = $this->publisherDomain($name, $registry);
        $proposed = self::SCENARIOS[$scenario] ?? [];
        $related = array_intersect($groups, $proposed);
        $background = !$related && $scenario !== 'custom' && (array_intersect($groups, self::BACKGROUND)
            || ($proposed && count($groups) === 1));
        return ['groups' => $groups, 'background_hint' => $background,
            'gaming_hint' => ($verified && $verified['category'] !== 'revoked') || $publisherDomain !== null
                || in_array('category-games', $groups, true) || (bool) array_intersect($groups, array_keys(self::gamingRules()['owners'])),
            'publisher_hint' => $verified['publisher'] ?? $publisherDomain,
            'association' => $related ? 'candidate' : ($groups ? 'other' : 'unattributed')];
    }

    private function publisherDomain(string $name, array $registry): ?string
    {
        while (($dot = strpos($name, '.')) !== false) {
            $name = substr($name, $dot + 1);
            if (in_array($registry[$name]['category'] ?? null, ['publisher', 'game'], true)) return $registry[$name]['publisher'];
        }
        return null;
    }

    public function declaration(string $name): ?array
    {
        $row = $this->registry->current()['records'][$name] ?? null;
        if (!$row || $row['category'] === 'revoked' || SmartDnsPublisherRegistry::blocked($name)) return null;
        $review = $row['review'] ?? null;
        if (empty($review['evidence_sha256']) || ($review['review_by'] ?? 0) <= time()
            || !$this->registry->witnessed($name, $row['source'], $review['evidence_sha256'])) return null;
        $identity = [$review['evidence_sha256'], $name, $row['publisher'], $row['game'], $row['category'], $row['source']];
        return ['owner' => $row['publisher'], 'category' => $row['category'],
            'identity' => hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES))];
    }

    public function reviewUntil(string $name): int
    {
        return (int) ($this->registry->current()['records'][$name]['review']['review_by'] ?? 0);
    }

    public function declarations(array $names): array
    {
        $verified = [];
        foreach (array_unique($names) as $name) {
            if ($record = $this->declaration($name)) $verified[$name] = $record;
        }
        return $verified;
    }

    public static function gamingRules(): array
    {
        static $rules;
        return $rules ??= json_decode((string) file_get_contents(base_path('scripts/smartdns/gaming-domains.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    public function gaming(string $name, array $index): ?array
    {
        if (SmartDnsPublisherRegistry::blocked($name)) return null;
        $rules = self::gamingRules();
        $labels = preg_split('/[.-]/', $name);
        if (isset($this->registry->current()['records'][$name])) {
            $declaration = $this->declaration($name);
            if (!$declaration) {
                $record = $this->registry->current()['records'][$name];
                return $record['category'] === 'revoked' ? null : ['owner' => $record['publisher'], 'purpose' => null, 'identity' => null];
            }
            $purpose = in_array($declaration['category'], SmartDnsPublisherRegistry::PROXY_PURPOSES, true)
                && !array_intersect($labels, $rules['bulk_labels']) ? $declaration['category'] : null;
            return ['owner' => $declaration['owner'], 'purpose' => $purpose, 'identity' => $declaration['identity']];
        }
        return null;
    }

    private function groups(string $name, array $index): array
    {
        if (isset($index['full'][$name])) return $index['full'][$name];
        while (str_contains($name, '.')) {
            if (isset($index['domain'][$name])) return $index['domain'][$name];
            $name = substr(strstr($name, '.'), 1);
        }
        return [];
    }
}
