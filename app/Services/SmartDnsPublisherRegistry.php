<?php

namespace App\Services;

use Illuminate\Support\Facades\{DB, Schema};

final class SmartDnsPublisherRegistry
{
    public const VERSIONS = 'speedbox_smart_dns_knowledge_versions';
    public const HEAD = 'speedbox_smart_dns_knowledge_head';
    public const CANDIDATES = 'speedbox_smart_dns_discovery_candidates';
    public const PROXY_PURPOSES = ['authentication', 'api', 'matchmaking'];
    private const RETAIN = 30 * 86400;

    private const ARTIFACTS = 'speedbox_smart_dns_ownership_artifacts';
    private array $artifactChecks = [];
    private ?array $snapshot = null;
    private static int $generation = 0;
    private int $seenGeneration = -1;
    private int $nextCheck = 0;

    public static function publicName(string $name): bool
    {
        return preg_match('/^(?=.{3,180}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{1,62}$/D', $name)
            && !in_array(substr($name, strrpos($name, '.') + 1), ['local', 'internal', 'onion', 'test', 'example', 'invalid', 'arpa'], true);
    }

    public static function blocked(string $name): bool
    {
        if (!self::publicName($name)) return true;
        foreach (SmartDnsKnowledge::gamingRules()['denied_suffixes'] as $suffix) {
            if ($name === $suffix || str_ends_with($name, '.'.$suffix)) return true;
        }
        return false;
    }

    public function current(): array
    {
        $now = hrtime(true);
        if ($this->snapshot !== null && $this->seenGeneration === self::$generation && $now < $this->nextCheck) return $this->snapshot;
        $this->seenGeneration = self::$generation;
        $this->nextCheck = $now + 1_000_000_000;
        if (Schema::hasTable(self::HEAD) && ($digest = DB::table(self::HEAD)->where('id', 1)->value('digest'))) {
            $version = DB::table(self::VERSIONS)->where('digest', $digest)->whereNotNull('reviewed_at')->first();
            if (!$version) throw new \RuntimeException('knowledge_registry_version_missing');
            $records = json_decode($version->records, true, flags: JSON_THROW_ON_ERROR);
            return $this->snapshot = ['version' => $digest, 'records' => $records];
        }
        $seed = json_decode((string) file_get_contents(base_path('scripts/smartdns/knowledge-publishers.json')), true, flags: JSON_THROW_ON_ERROR);
        return $this->snapshot = ['version' => null, 'records' => array_column($seed['records'], null, 'domain')];
    }

    private static function artifactDigest(string $domain, string $source, string $body): string
    {
        return hash('sha256', json_encode([$domain, $source, $body], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    public function archive(string $domain, string $source, string $body): string
    {
        if (self::blocked($domain) || !filter_var($source, FILTER_VALIDATE_URL) || parse_url($source, PHP_URL_SCHEME) !== 'https'
            || parse_url($source, PHP_URL_USER) !== null || parse_url($source, PHP_URL_PASS) !== null
            || strlen($source) > 512 || strlen(trim($body)) < 16 || strlen($body) > 32768 || !mb_check_encoding($body, 'UTF-8')) {
            throw new \InvalidArgumentException('knowledge_invalid_evidence_artifact');
        }
        $digest = self::artifactDigest($domain, $source, $body);
        DB::table(self::ARTIFACTS)->insertOrIgnore([compact('digest', 'domain', 'source', 'body') + ['created_at' => time()]]);
        unset($this->artifactChecks[$digest]);
        return $digest;
    }

    public function witnessed(string $domain, string $source, string $digest): bool
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $digest)) return false;
        if (!isset($this->artifactChecks[$digest])) {
            $row = DB::table(self::ARTIFACTS)->where('digest', $digest)->first();
            if (!$row || !hash_equals($digest, self::artifactDigest($row->domain, $row->source, $row->body))) return false;
            if (count($this->artifactChecks) >= 512) $this->artifactChecks = [];
            $this->artifactChecks[$digest] = [$row->domain, $row->source];
        }
        return $this->artifactChecks[$digest] === [$domain, $source];
    }

    public function stage(array $data): string
    {
        if (($data['schema'] ?? null) !== 1 || !is_array($data['records'] ?? null) || !array_is_list($data['records'])
                || !$data['records'] || count($data['records']) > 512 || count($data) !== 2) {
            throw new \InvalidArgumentException('knowledge_registry_invalid_document');
        }
        $current = $this->current();
        $records = $current['records'];
        $seen = [];
        foreach ($data['records'] as $item) {
            $record = $this->validate($item);
            if (isset($record['review']) && !$this->witnessed($record['domain'], $record['source'], $record['review']['evidence_sha256'])) {
                throw new \InvalidArgumentException('knowledge_ownership_artifact_missing');
            }
            if (isset($seen[$record['domain']])) throw new \InvalidArgumentException('knowledge_registry_duplicate_domain');
            $seen[$record['domain']] = true;
            $records[$record['domain']] = $record;
        }
        if (count($records) > 8192) throw new \InvalidArgumentException('knowledge_registry_limit');
        ksort($records);
        $serial = json_encode($records, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $digest = hash('sha256', ($current['version'] ?? '')."\n".$serial);
        DB::table(self::VERSIONS)->insertOrIgnore(['digest' => $digest, 'parent' => $current['version'], 'records' => $serial, 'created_at' => time()]);
        return $digest;
    }

    public function publish(string $digest, bool $rollback = false): void
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $digest)) throw new \InvalidArgumentException('knowledge_registry_invalid_version');
        DB::transaction(function () use ($digest, $rollback) {
            $head = DB::table(self::HEAD)->where('id', 1)->lockForUpdate()->first();
            if ($head->digest === $digest) return;
            $version = DB::table(self::VERSIONS)->where('digest', $digest)->first();
            if (!$version || ($rollback ? !$version->reviewed_at : $version->parent !== $head->digest)) {
                throw new \RuntimeException('knowledge_registry_needs_rebase_or_review');
            }
            foreach (json_decode($version->records, true, flags: JSON_THROW_ON_ERROR) as $record) $this->validate($record);
            if (!$version->reviewed_at) DB::table(self::VERSIONS)->where('digest', $digest)->update(['reviewed_at' => time()]);
            DB::table(self::HEAD)->where('id', 1)->update(['digest' => $digest]);
        }, 3);
        self::$generation++;
        $this->snapshot = null;
    }

    private function validate(array $row): array
    {
        $name = $row['domain'] ?? '';
        $source = $row['source'] ?? '';
        $url = is_string($source) && strlen($source) <= 500 ? parse_url($source) : false;
        if (!is_string($name) || self::blocked($name) || !is_string($row['publisher'] ?? null)
                || !preg_match('/^[a-z0-9][a-z0-9-]{0,47}$/D', $row['publisher'])
                || (!empty($row['game']) && (!is_string($row['game']) || !preg_match('/^[a-z0-9][a-z0-9-]{0,79}$/D', $row['game'])))
                || !in_array($row['category'] ?? null, [...self::PROXY_PURPOSES, 'publisher', 'game', 'download', 'media', 'revoked'], true)
                || !$url || ($url['scheme'] ?? '') !== 'https' || !self::publicName(($url['host'] ?? ''))
                || isset($url['user']) || isset($url['pass']) || isset($url['port'])
                || array_diff(array_keys($row), ['domain', 'publisher', 'game', 'category', 'source', 'review'])) {
            throw new \InvalidArgumentException('knowledge_registry_invalid_record');
        }
        $review = $row['review'] ?? null;
        if ($review !== null && (!is_array($review) || count($review) !== 5
            || !in_array($review['method'] ?? '', ['publisher_document', 'dns_control_with_publisher_confirmation'], true)
            || !preg_match('/^[a-f0-9]{64}$/D', $review['evidence_sha256'] ?? '')
            || !is_string($review['reviewer'] ?? null) || trim($review['reviewer']) === '' || strlen($review['reviewer']) > 120
            || !is_int($review['checked_at'] ?? null) || !is_int($review['review_by'] ?? null)
            || $review['checked_at'] <= 0 || $review['checked_at'] > time() || $review['review_by'] <= $review['checked_at']
            || $review['review_by'] > $review['checked_at'] + 366 * 86400)) {
            throw new \InvalidArgumentException('knowledge_invalid_ownership_review');
        }
        return ['domain' => $name, 'publisher' => $row['publisher'], 'game' => $row['game'] ?? null,
            'category' => $row['category'], 'source' => $source] + ($review ? ['review' => $review] : []);
    }

    public function candidates(array $observations): void
    {
        if (!$observations || !Schema::hasTable(self::CANDIDATES)) return;
        $now = time();
        $rows = [];
        foreach (array_slice($observations, 0, 64, true) as $name => $indicators) {
            if (!self::blocked($name)) $rows[] = ['domain' => $name, 'first_seen_at' => $now, 'last_seen_at' => $now,
                'indicators' => json_encode($indicators, JSON_THROW_ON_ERROR)];
        }
        if ($rows) DB::table(self::CANDIDATES)->upsert($rows, ['domain'], ['last_seen_at', 'indicators']);
    }

    public function prune(): void
    {
        if (!Schema::hasTable(self::CANDIDATES)) return;
        DB::table(self::CANDIDATES)->where('last_seen_at', '<', time() - self::RETAIN)->delete();
        $floor = DB::table(self::CANDIDATES)->orderByDesc('last_seen_at')->orderBy('domain')->offset(4095)->limit(1)->first();
        if ($floor) DB::table(self::CANDIDATES)->where(fn ($query) => $query->where('last_seen_at', '<', $floor->last_seen_at)
            ->orWhere(fn ($ties) => $ties->where('last_seen_at', $floor->last_seen_at)->where('domain', '>', $floor->domain)))->delete();
    }
}
