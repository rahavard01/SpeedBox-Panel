<?php

namespace App\Services;

use App\Models\SmartDnsInstance;
use Illuminate\Support\Facades\{Log, Schema};
use Symfony\Component\Process\Process;

final class SmartDnsAsn
{
    public function __construct(private readonly ManagedVpnHost $remote)
    {
    }

    public static function candidates(): \Illuminate\Database\Eloquent\Builder
    {
        return SmartDnsInstance::where('enabled', true)->where('status', 'ready')
            ->whereNotNull('last_synced_at');
    }

    public function synchronize(): array
    {
        if (!Schema::hasTable('speedbox_smart_dns_instances')) {
            return ['status' => 'no_targets'];
        }
        $targets = self::candidates()->with('server')->orderBy('id')->get()
            ->filter(function (SmartDnsInstance $instance) {
                $configuration = $instance->configuration ?? [];
                return $instance->server && array_key_exists('upstream', $configuration) && $configuration['upstream'] === null;
            });
        if ($targets->isEmpty()) {
            return ['status' => 'no_targets'];
        }
        $root = storage_path('app/private/smartdns-asn');
        if ((!is_dir($root) && !@mkdir($root, 0700, true) && !is_dir($root))
            || !($lock = @fopen($root.'/panel.lock', 'c+e'))) {
            return ['status' => 'failed', 'error' => ['code' => 'asn_lock_path_unwritable']];
        }
        try {
            // The inode is never removed; kernel ownership ends when this process exits.
            if (!flock($lock, LOCK_EX | LOCK_NB, $wouldBlock)) {
                return $wouldBlock ? ['status' => 'already_running'] : ['status' => 'failed', 'error' => ['code' => 'asn_lock_failed']];
            }
            $catalog = $this->refresh($root);
            if (!($catalog['ready'] ?? false)) {
                return ['status' => 'no_fresh_snapshot', 'attempts' => $catalog['attempts'] ?? []] + array_intersect_key($catalog, ['error' => true]);
            }

            $manifest = $catalog['current'];
            $bundle = $root.'/'.$manifest['bundle_sha256'].'.sqlite3.gz';
            $path = $root.'/delivery.json';
            $previous = is_file($path) ? json_decode((string) file_get_contents($path), true) : [];
            $states = [];
            foreach ($targets as $instance) {
                $id = $instance->id;
                $identity = hash('sha256', $instance->owner_id.'|'.$instance->server->id.'|'.$instance->server->updated_at.'|'.$manifest['version']);
                $states[$id] = ($previous[$id]['identity'] ?? null) === $identity ? $previous[$id]
                    : ['state' => 'pending', 'identity' => $identity, 'server_id' => $instance->server->id,
                        'desired_version' => $manifest['version']];
            }
            // New and longest-waiting hosts take precedence when a batch fills.
            $eligible = $targets->filter(fn ($instance) => ($states[$instance->id]['retry_at'] ?? 0) <= time())
                ->sortBy(fn ($instance) => $states[$instance->id]['retry_at'] ?? 0)->take(4);
            $success = $failures = 0;
            foreach ($eligible as $instance) {
                $id = $instance->id;
                $state = $states[$id];
                $stage = 'connect';
                $installed = null;
                $observe = function (string $step, ?string $version = null) use (&$stage, &$installed) {
                    $stage = $step;
                    $installed = $version;
                };
                try {
                    $this->remote->withinBudget(115, fn () => $this->remote->distributeSmartDnsAsn(
                        $instance->server, $instance->owner_id, $bundle, $manifest, $observe));
                    $new = ['state' => 'ready', 'installed_version' => $installed, 'last_success_at' => time(), 'retry_at' => time() + 1800];
                    $success++;
                } catch (\Throwable $error) {
                    $attempts = ($state['attempts'] ?? 0) + 1;
                    $new = ['state' => 'failed', 'attempts' => $attempts,
                        'error' => $this->reason($error), 'retry_at' => time() + min(3600, 300 * 2 ** min(4, $attempts - 1))]
                        + array_intersect_key($state, ['installed_version' => true, 'last_success_at' => true]);
                    Log::warning('Smart DNS ASN distribution failed.', ['instance_id' => $id, 'stage' => $stage,
                        'code' => $new['error'], 'retry_at' => $new['retry_at']]);
                    $failures++;
                }
                $states[$id] = $new + ['stage' => $stage, 'attempted_at' => time()]
                    + array_intersect_key($state, ['identity' => true, 'server_id' => true, 'desired_version' => true]);
            }
            try {
                if ($states !== $previous) $this->saveDelivery($root, $path, $states);
            } catch (\RuntimeException $error) {
                return ['status' => 'failed', 'error' => ['code' => $error->getMessage()]];
            }
            $partial = array_filter($states, fn ($state) => $state['state'] !== 'ready');
            return ['status' => $partial ? 'partial' : 'ready', 'provider' => $manifest['provider'], 'version' => $manifest['version'],
                'source_modified_at' => $manifest['source_modified_at'], 'synced' => $success, 'failures' => $failures,
                'hosts' => array_map(fn (array $state) => array_diff_key($state, ['identity' => true]), $states)];
        } finally {
            fclose($lock);
        }
    }

    private function reason(\Throwable $error): string
    {
        $reason = $error->getMessage();
        if (preg_match('/^(?:(?:asn|bundle|database|source|artifact|invalid|manifest)_[a-z_]+)$/D', $reason)) {
            return $reason;
        }
        return match ($error->getCode()) {
            1001 => 'ssh_connection_failed',
            1002 => 'ssh_command_failed_or_timed_out',
            default => 'delivery_failed',
        };
    }

    private function saveDelivery(string $root, string $path, array $states): void
    {
        $file = tempnam($root, '.delivery-');
        if ($file === false || dirname($file) !== $root) {
            throw new \RuntimeException('asn_delivery_state_unwritable');
        }
        try {
            if (file_put_contents($file, json_encode($states, JSON_THROW_ON_ERROR)) === false || !rename($file, $path)) {
                throw new \RuntimeException('asn_delivery_state_unwritable');
            }
        } finally {
            if (is_file($file)) unlink($file);
        }
    }

    private function refresh(string $root): array
    {
        $process = new Process(['/usr/bin/python3', '-B', base_path('scripts/smartdns/asn_catalog.py'), 'refresh', $root], base_path());
        $process->setTimeout(720);
        try {
            $process->run();
        } catch (\Symfony\Component\Process\Exception\RuntimeException) {
            return ['error' => ['code' => 'catalog_process_timeout_or_failed']];
        }
        $catalog = json_decode($process->getOutput(), true);
        if (!$process->isSuccessful() || !is_array($catalog)) {
            return ['error' => ['code' => 'invalid_catalog_result']];
        }
        if (($catalog['ready'] ?? false) && !preg_match('/^[0-9a-f]{64}$/D', $catalog['current']['bundle_sha256'] ?? '')) {
            return ['error' => ['code' => 'invalid_bundle_reference']];
        }
        return $catalog;
    }
}
