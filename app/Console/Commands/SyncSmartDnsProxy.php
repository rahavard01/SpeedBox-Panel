<?php

namespace App\Console\Commands;

use App\Services\SmartDnsProxyPilot;
use App\Services\SmartDnsGaming;
use Illuminate\Console\Command;

final class SyncSmartDnsProxy extends Command
{
    protected $signature = 'smartdns:sync-proxy {--status=} {--pause=} {--resume=} {--enable=} {--disable=}
        {--capacity=} {--profile=} {--limits=}';
    protected $description = 'Refresh the TLS pilot or manage the Gaming proxy of a test service by ID';

    public function handle(SmartDnsProxyPilot $pilot, SmartDnsGaming $gaming): int
    {
        $choices = array_filter(array_intersect_key($this->options(), array_flip(['status', 'pause', 'resume', 'enable', 'disable', 'capacity'])), fn ($value) => $value !== null);
        $tuning = $this->option('profile') !== null || $this->option('limits') !== null;
        if ($tuning && !array_intersect(array_keys($choices), ['enable', 'capacity'])) return self::INVALID;
        if ($choices) {
            if (count($choices) !== 1 || !ctype_digit((string) reset($choices)) || (int) reset($choices) < 1) return self::INVALID;
            $action = array_key_first($choices);
            $id = (int) $choices[$action];
            try {
                if (in_array($action, ['enable', 'disable', 'capacity'], true)) {
                    if ($action === 'capacity' && !$tuning) return self::INVALID;
                    if ($this->option('profile') !== null && $this->option('profile') !== 'balanced') return self::INVALID;
                    $limits = $this->option('profile') ? SmartDnsGaming::BALANCED : [];
                    if ($this->option('limits') !== null) {
                        $custom = json_decode($this->option('limits'), true, flags: JSON_THROW_ON_ERROR);
                        if (!is_array($custom) || array_is_list($custom)) return self::INVALID;
                        $limits = array_replace($limits, $custom);
                    }
                    $result = $gaming->configure($id, ['enable' => true, 'disable' => false][$action] ?? null, $limits ?: null);
                } elseif ($action === 'status') {
                    $result = $gaming->status($id);
                } else {
                    $gaming->control($id, $action === 'pause');
                    $result = ['state' => $action === 'pause' ? 'pausing' : 'resuming'];
                }
                $this->line(json_encode($result, JSON_THROW_ON_ERROR));
            } catch (\RuntimeException | \InvalidArgumentException | \JsonException $error) {
                $this->error(preg_match('/^gaming_[a-z_]+$/D', $error->getMessage()) ? $error->getMessage() : 'gaming_management_failed');
                return self::FAILURE;
            }
            return self::SUCCESS;
        }
        $root = storage_path('app/private');
        if (!is_dir($root) && !@mkdir($root, 0700, true) && !is_dir($root)) return self::FAILURE;
        $lock = @fopen($root.'/smartdns-proxy.lock', 'c+e');
        if (!$lock) return self::FAILURE;
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) return self::SUCCESS;
            $this->line(json_encode($pilot->synchronize(), JSON_THROW_ON_ERROR));
            return self::SUCCESS;
        } finally {
            fclose($lock);
        }
    }
}
