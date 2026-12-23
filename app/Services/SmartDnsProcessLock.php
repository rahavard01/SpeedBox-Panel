<?php

namespace App\Services;

use RuntimeException;
use Symfony\Component\Process\Process;

final class SmartDnsProcessLock
{
    private $file;

    public function __construct(string $name)
    {
        $dir = storage_path('app/private/smartdns-locks');
        $path = $dir.'/'.$name.'.lock';
        $owner = fileowner(storage_path());
        $uid = function_exists('posix_geteuid') ? posix_geteuid() : @fileowner('/proc/self');
        if ($uid === 0 && $owner) {
            $account = function_exists('posix_getpwuid') ? posix_getpwuid($owner) : null;
            if (!$account) throw new RuntimeException('smartdns_lock_panel_user_unavailable');
            // A privileged invocation never creates or changes ownership inside the web user's directory.
            $prepare = '[$cmd,$dir,$file]=$argv; if ((!is_dir($dir) && !@mkdir($dir,0700,true) && !is_dir($dir))'
                .' || is_link($dir) || is_link($file) || !($h=fopen($file,"c+e"))) exit(1); fclose($h);';
            $process = new Process(['/usr/sbin/runuser', '-u', $account['name'], '--', PHP_BINARY, '-r', $prepare, $dir, $path],
                base_path(), timeout: 5);
            if ($process->run() !== 0 || is_link($path) || !is_file($path)) throw new RuntimeException('smartdns_lock_prepare_failed');
            $this->file = fopen($path, 're');
        } else {
            if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) throw new RuntimeException('smartdns_lock_directory_unavailable');
            if (is_link($dir) || is_link($path)) throw new RuntimeException('smartdns_lock_invalid_path');
            $this->file = fopen($path, 'c+e');
        }
        if (!$this->file) throw new RuntimeException('smartdns_lock_unavailable');
    }

    public function get(): bool
    {
        if (flock($this->file, LOCK_EX | LOCK_NB, $busy)) return true;
        if ($busy) return false;
        throw new RuntimeException('smartdns_lock_failed');
    }

    public function release(): void
    {
        flock($this->file, LOCK_UN);
        fclose($this->file);
    }
}
