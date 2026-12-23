<?php

namespace App\Console\Commands;

use App\Models\SmartDnsInstance;
use App\Services\{SmartDnsProcessLock, SmartDnsService};
use Illuminate\Console\Command;
use Illuminate\Support\Facades\{Cache, Schema};
use Symfony\Component\Process\Process;

final class RefreshSmartDnsIngressAccess extends Command
{
    protected $signature = 'smartdns:refresh-ingress-access {--host=}';
    protected $description = 'Renew the access policy on active Smart DNS ingress hosts';

    public function handle(SmartDnsService $service): int
    {
        $uid = function_exists('posix_geteuid') ? posix_geteuid() : @fileowner('/proc/self');
        if ($uid === 0 && ($owner = fileowner(storage_path())) !== 0) {
            $account = function_exists('posix_getpwuid') ? posix_getpwuid($owner) : null;
            if (!$account || !is_executable('/usr/sbin/runuser')) { $this->error('panel_storage_owner_unavailable'); return self::FAILURE; }
            $args = ['/usr/sbin/runuser', '-u', $account['name'], '--', PHP_BINARY, base_path('artisan'), $this->getName()];
            if ($id = $this->option('host')) $args[] = '--host='.(int) $id;
            return (new Process($args, base_path(), timeout: 90))->run(fn ($type, $line) => $this->output->write($line));
        }
        if (!Schema::hasColumn('speedbox_smart_dns_instances', 'lease_attempt_at')) return self::SUCCESS;
        if ($host = $this->option('host')) return $service->renewAccess((int) $host) ? self::SUCCESS : self::FAILURE;
        $lock = config('cache.default') === 'file' ? new SmartDnsProcessLock('lease-sweep') : Cache::lock('smartdns:lease-sweep-lock', 75);
        if (!$lock->get()) return self::SUCCESS;
        try {
            $ids = $service->leaseHosts()->pluck('id')->all();
            $workers = max(1, min(8, (int) config('smartdns.renewal_workers', 4)));
            return $this->sweep($ids, $workers, 32, fn ($id) => new Process(
                [PHP_BINARY, base_path('artisan'), $this->getName(), '--host='.$id], base_path(), timeout: 26));
        } finally {
            $lock->release();
        }
    }

    private function sweep(array $ids, int $workers, float $launchSeconds, callable $create): int
    {
        $started = time();
        $report = ['started_at' => $started, 'finished_at' => null, 'eligible' => count($ids),
            'launched' => 0, 'deferred' => 0, 'failed' => 0];
        Cache::put('smartdns:lease-heartbeat', $started, 86400);
        Cache::put('smartdns:lease-sweep', $report, 86400);
        $deadline = hrtime(true) + (int) ($launchSeconds * 1e9);
        $children = [];
        $next = 0;
        try {
            do {
                foreach ($children as $id => $child) {
                    try {
                        $child->checkTimeout();
                        if ($child->isRunning()) continue;
                        if (!$child->isSuccessful()) {
                            $this->mark([$id], $started, 'renewal_worker_failed');
                            $report['failed']++;
                        }
                    } catch (\Symfony\Component\Process\Exception\ProcessTimedOutException) {
                        $this->mark([$id], $started, 'renewal_worker_timeout');
                        $report['failed']++;
                    }
                    unset($children[$id]);
                }
                while ($next < count($ids) && count($children) < $workers && hrtime(true) < $deadline) {
                    $id = $ids[$next++];
                    try {
                        $child = $create($id);
                        $child->disableOutput()->start();
                        $children[$id] = $child;
                        $report['launched']++;
                    } catch (\RuntimeException) {
                        $this->mark([$id], $started, 'renewal_worker_failed');
                        $report['failed']++;
                    }
                }
                if ($children) usleep(50000);
            } while ($children || ($next < count($ids) && hrtime(true) < $deadline));
        } finally {
            foreach ($children as $child) $child->stop(0.2);
            $deferred = array_slice($ids, $next);
            foreach (array_chunk($deferred, 200) as $batch) $this->mark($batch, $started, 'renewal_deferred');
            $report['deferred'] = count($deferred);
            $report['finished_at'] = time();
            Cache::put('smartdns:lease-sweep', $report, 86400);
        }
        if ($report['deferred'] || $report['failed']) {
            logger()->warning('Smart DNS lease sweep incomplete.', $report);
            return self::FAILURE;
        }
        return self::SUCCESS;
    }

    private function mark(array $ids, int $started, string $reason): void
    {
        $fields = ['lease_error' => $reason];
        // Deferred hosts keep their place at the head of the next fair sweep.
        if ($reason !== 'renewal_deferred') $fields['lease_attempt_at'] = $started;
        SmartDnsInstance::whereKey($ids)
            ->where(fn ($q) => $q->whereNull('lease_ack_at')->orWhere('lease_ack_at', '<', $started))
            ->where(fn ($q) => $q->whereNull('lease_error')->orWhereIn('lease_error',
                ['renewal_deferred', 'renewal_worker_failed', 'renewal_worker_timeout']))
            ->update($fields);
    }
}
