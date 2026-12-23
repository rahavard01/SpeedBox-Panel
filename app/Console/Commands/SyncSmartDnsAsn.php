<?php

namespace App\Console\Commands;

use App\Services\SmartDnsAsn;
use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

final class SyncSmartDnsAsn extends Command
{
    protected $signature = 'smartdns:sync-asn';
    protected $description = 'Refresh and distribute the Smart DNS ASN snapshot';

    public function handle(): int
    {
        $uid = fileowner(storage_path());
        $effective = function_exists('posix_geteuid') ? posix_geteuid() : @fileowner('/proc/self');
        // Manual root invocations use the same on-disk owner as the panel scheduler.
        if ($effective === 0) {
            $account = is_int($uid) && $uid > 0 && function_exists('posix_getpwuid') ? posix_getpwuid($uid) : false;
            if (!$account || !is_executable('/usr/sbin/runuser')) {
                $this->line('{"status":"failed","error":{"code":"panel_storage_owner_unavailable"}}');
                return self::FAILURE;
            }
            $process = new Process(['/usr/sbin/runuser', '-u', $account['name'], '--', PHP_BINARY,
                base_path('artisan'), $this->getName()], base_path());
            $process->setTimeout(1250);
            return $process->run(function ($type, $output) {
                $this->output->write($output);
            });
        }
        $result = app(SmartDnsAsn::class)->synchronize();
        $this->line(json_encode($result, JSON_THROW_ON_ERROR));
        return isset($result['error']) ? self::FAILURE : self::SUCCESS;
    }
}
