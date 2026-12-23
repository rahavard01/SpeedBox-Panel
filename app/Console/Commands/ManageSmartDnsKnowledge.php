<?php

namespace App\Console\Commands;

use App\Services\{SmartDnsKnowledge, SmartDnsPublisherRegistry};
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class ManageSmartDnsKnowledge extends Command
{
    protected $signature = 'smartdns:knowledge {action=status} {value?} {--reviewed}';
    protected $description = 'Inspect the V2Fly index and stage or review versioned publisher facts';

    public function handle(SmartDnsKnowledge $knowledge, SmartDnsPublisherRegistry $registry): int
    {
        $value = $this->argument('value');
        try {
            $output = match ($this->argument('action')) {
                'status' => ['catalog' => array_diff_key($knowledge->catalog(), ['entries' => true, 'license_text' => true]),
                    'registry' => $registry->current()['version'] ?? 'bundled', 'registry_records' => count($registry->current()['records'])],
                'lookup' => $this->lookup($value, $knowledge),
                'candidates' => DB::table(SmartDnsPublisherRegistry::CANDIDATES)->orderByDesc('last_seen_at')->limit(100)->get(),
                'stage' => ['draft' => $registry->stage($this->file($value))],
                'publish', 'rollback' => $this->review($value, $registry),
                default => throw new \InvalidArgumentException('knowledge_unknown_action'),
            };
            $this->line(json_encode($output, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
            return self::SUCCESS;
        } catch (\RuntimeException | \InvalidArgumentException | \JsonException | \TypeError $error) {
            $this->error(preg_match('/^knowledge_[a-z_]+$/D', $error->getMessage()) ? $error->getMessage() : 'knowledge_registry_operation_failed');
            return self::FAILURE;
        }
    }

    private function lookup(?string $name, SmartDnsKnowledge $knowledge): array
    {
        if (!$name || !SmartDnsPublisherRegistry::publicName($name)) throw new \InvalidArgumentException('knowledge_invalid_name');
        return ['domain' => $name, 'verified' => $knowledge->declaration($name),
            'community' => $knowledge->lookup([$name], true)[$name] ?? [], 'lookup_state' => $knowledge->lookupState()];
    }

    private function file(?string $path): array
    {
        if (!$path || !is_file($path) || !is_readable($path) || filesize($path) > 512 * 1024) {
            throw new \InvalidArgumentException('knowledge_invalid_import_file');
        }
        return json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    }

    private function review(?string $digest, SmartDnsPublisherRegistry $registry): array
    {
        if (!$digest || !$this->option('reviewed')) throw new \InvalidArgumentException('knowledge_explicit_review_required');
        $registry->publish($digest, $this->argument('action') === 'rollback');
        return ['active' => $digest];
    }
}
