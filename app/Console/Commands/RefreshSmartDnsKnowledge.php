<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

final class RefreshSmartDnsKnowledge extends Command
{
    protected $signature = 'smartdns:refresh-knowledge {--force} {--enqueue}';
    protected $description = 'Refresh the informational Smart DNS domain catalog';

    public function handle(): int
    {
        if ($this->option('enqueue')) {
            \App\Jobs\RefreshSmartDnsKnowledge::dispatch();
            return self::SUCCESS;
        }
        $args = ['/usr/bin/python3', '-I', '-B', base_path('scripts/smartdns/knowledge_catalog.py'),
            storage_path('app/private/smartdns-knowledge'), $this->option('force') ? 'force-refresh' : 'refresh'];
        $owner = fileowner(storage_path());
        $effective = function_exists('posix_geteuid') ? posix_geteuid() : @fileowner('/proc/self');
        if ($effective === 0) {
            $account = $owner && function_exists('posix_getpwuid') ? posix_getpwuid($owner) : false;
            if (!$account || !is_executable('/usr/sbin/runuser')) {
                $this->error('panel_storage_owner_unavailable');
                return self::FAILURE;
            }
            $args = ['/usr/sbin/runuser', '-u', $account['name'], '--', ...$args];
        } elseif ($effective !== $owner) {
            $this->error('panel_storage_owner_mismatch');
            return self::FAILURE;
        }
        $process = new Process($args, base_path(), timeout: 120);
        try {
            $process->run();
            $data = json_decode($process->getOutput(), true);
        } catch (\Symfony\Component\Process\Exception\RuntimeException) {
            $data = null;
        }
        $data ??= ['status' => 'failed', 'error' => 'knowledge_refresh_process_failed'];
        $this->line(json_encode($data, JSON_THROW_ON_ERROR));
        return ($data['status'] ?? 'failed') === 'failed' ? self::FAILURE : self::SUCCESS;
    }
}
