<?php

namespace App\Services;

use App\Models\ManagedServer;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

final class ManagedVpnHost
{
    private const SCRIPTS = ['openvpn', 'smartdns', 'outline', 'ipsec'];
    private const IPSEC_FILES = ['host.py', 'strongswan.py', 'l2tp_gateway.py', 'l2tp_relay.py', 'radius.py'];
    private const SMARTDNS_FILES = ['host.py', 'smart_lease.py', 'smart_policy.py', 'smart_resolver.py', 'smart_relay.py', 'smart_networks.py', 'smart_discovery.py',
        'smart_proxy.py', 'tls_listener.py', 'smart_gaming.py', 'gaming-domains.json', 'runtime-prerequisites.sh'];

    public function __construct(private readonly SshExecutor $ssh)
    {
    }

    public function withinBudget(int $seconds, callable $callback): mixed
    {
        return $this->ssh->withinBudget($seconds,$callback);
    }

    public function request(string $service, ManagedServer $server, string $action, array $policy): array
    {
        if (!in_array($service, self::SCRIPTS, true)) throw new \InvalidArgumentException('Unknown managed service.');
        $checksums = self::checksums($service);
        $version = self::version($checksums);
        $directory = match ($service) {
            'ipsec' => '/current',
            // Legacy OpenVPN units on the same host must keep their original hook protocol.
            'openvpn' => '/runtime-v2',
            'smartdns' => '/release-'.$version,
            default => '',
        };
        $helper = '/opt/speedbox-'.$service.$directory.'/host.py';
        $sudo = ($server->ssh_user ?: 'root') === 'root' ? '' : 'sudo -n ';
        if (in_array($service, ['ipsec','outline'], true)) {
            // Read polls and configuration jobs can start together on a new release.
            $key = $service.':helper:'.$server->id.':'.$version.':'.hash('sha256', (string) $server->updated_at);
            if (!Cache::get($key)) {
                $lock = Cache::lock($service.':deploy:'.$server->id, 300);
                $lock->block($action === 'report_online' ? 2 : 60,
                    fn () => $this->deploy($service, $helper, $server, $sudo, $checksums, $version));
            }
        } else {
            $this->deploy($service, $helper, $server, $sudo, $checksums, $version);
        }
        $payload = json_encode(compact('action', 'policy'), JSON_THROW_ON_ERROR);
        $timeout = match ($action) {
            'install', 'install_link', 'apply' => $service === 'ipsec' ? 235 : 180,
            'stop', 'remove' => $service === 'ipsec' ? 160 : 35,
            'install_asn' => 80,
            default => 35,
        };
        $priority = $action === 'install_asn' ? 'nice -n 10 ' : '';
        $raw = $this->ssh->run($server, $sudo.$priority.'python3 '.$helper, $timeout, $payload);
        $answer = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        if (($answer['ok'] ?? false) !== true) {
            throw new RuntimeException(mb_substr((string) ($answer['error'] ?? 'پاسخ سرور سرویس معتبر نیست.'), 0, 600));
        }
        return $answer;
    }

    public static function smartDnsVersion(): string
    {
        return self::version(self::checksums('smartdns'));
    }

    public function distributeSmartDnsAsn(ManagedServer $server, string $owner, string $bundle, array $manifest, ?callable $observe = null): void
    {
        $observe && $observe('status');
        $probe = $this->request('smartdns', $server, 'asn_status', ['owner' => $owner])['asn'] ?? [];
        if (($probe['state'] ?? null) === 'ready' && (($probe['version'] ?? null) === $manifest['version']
                || ($probe['source_modified_at'] ?? 0) > $manifest['source_modified_at'])) {
            $observe && $observe('current', $probe['version'] ?? null);
            return;
        }

        $observe && $observe('stage');
        $temporary = trim($this->ssh->run($server, 'mktemp -d /tmp/speedbox-asn.XXXXXXXX', 12));
        if (!preg_match('~^/tmp/speedbox-asn\.[A-Za-z0-9]{8}$~D', $temporary)) {
            throw new \RuntimeException('asn_staging_path_invalid');
        }
        try {
            $upload = $temporary.'/asn.sqlite3.gz';
            $observe && $observe('upload');
            $this->ssh->upload($server, $bundle, $upload, 80);
            $observe && $observe('verify_install');
            $result = $this->request('smartdns', $server, 'install_asn', compact('owner', 'upload', 'manifest'));
            if (($result['version'] ?? null) !== $manifest['version']) {
                throw new \RuntimeException('asn_installed_version_mismatch');
            }
            $observe && $observe('installed', $manifest['version']);
        } finally {
            try {
                $this->ssh->run($server, 'rm -rf -- '.escapeshellarg($temporary), 8);
            } catch (\Throwable) {
                \Illuminate\Support\Facades\Log::warning('Smart DNS ASN staging cleanup failed.', ['server_id' => $server->id]);
            }
        }
    }

    private static function checksums(string $service): array
    {
        $files = match ($service) {
            'ipsec' => self::IPSEC_FILES,
            'outline' => ['host.py', 'engine.sha256'],
            'smartdns' => self::SMARTDNS_FILES,
            default => ['host.py'],
        };
        $checksums = [];
        foreach ($files as $file) {
            $checksums[$file] = hash_file('sha256', base_path('scripts/'.$service.'/'.$file));
        }
        return $checksums;
    }

    private static function version(array $checksums): string
    {
        return count($checksums) === 1 ? $checksums['host.py'] : hash('sha256', implode('', $checksums));
    }

    private function deploy(string $service, string $helper, ManagedServer $server, string $sudo,
        array $checksums, string $version): void
    {
        $key = $service.':helper:'.$server->id.':'.$version.':'.hash('sha256', (string) $server->updated_at);
        if (Cache::get($key)) return;

        $tmp = trim($this->ssh->run($server, 'mktemp -d /tmp/speedbox-vpnhost.XXXXXXXX', 15));
        if (!preg_match('~^/tmp/speedbox-vpnhost\.[A-Za-z0-9]+$~D', $tmp)) {
            throw new RuntimeException('مسیر موقت معتبر نیست.');
        }
        try {
            $verify = [];
            $engineInstall = '';
            if ($service === 'outline') {
                // Only upload the matching archive when the installed engine differs.
                $engine = dirname($helper).'/speedbox-outline-sb2';
                $probe = trim($this->ssh->run($server, 'uname -m; if [ -x '.$engine.' ]; then sha256sum '.$engine.'; fi', 15));
                $parts = preg_split('/\s+/', $probe);
                $arch = match ($parts[0]) {
                    'x86_64', 'amd64' => 'amd64',
                    'aarch64', 'arm64' => 'arm64',
                    default => throw new RuntimeException('معماری سرور Outline پشتیبانی نمی‌شود.'),
                };
                $manifest = file_get_contents(base_path('scripts/outline/engine.sha256'));
                if (hash('sha256', $manifest) !== $checksums['engine.sha256']) {
                    throw new RuntimeException('نسخهٔ موتور Outline هنگام نصب تغییر کرد.');
                }
                unset($checksums['engine.sha256']);
                $archive = 'engine-linux-'.$arch.'.gz';
                $hashes = [];
                foreach (explode("\n", $manifest) as $line) {
                    if (preg_match('/^([a-f0-9]{64})  ([a-z0-9.-]+)$/D', $line, $m)) $hashes[$m[2]] = $m[1];
                }
                if (!isset($hashes[$arch], $hashes[$archive])) throw new RuntimeException('فهرست موتور Outline معتبر نیست.');
                if (($parts[1] ?? '') !== $hashes[$arch]) {
                    $checksums[$archive] = $hashes[$archive];
                    $engineInstall = 'stage="$(mktemp '.dirname($helper).'/.engine.XXXXXXXX)"; '
                        .'trap \'rm -f -- "$stage"\' EXIT; gzip -dc '.escapeshellarg($tmp.'/'.$archive).' > "$stage"; '
                        .'test "$(sha256sum "$stage" | cut -d " " -f 1)" = '.$hashes[$arch].'; '
                        .'chmod 0755 "$stage"; mv -Tf "$stage" '.$engine.'; ';
                }
            }
            foreach ($checksums as $file => $checksum) {
                $upload = $tmp.'/'.$file;
                $this->ssh->upload($server, base_path('scripts/'.$service.'/'.$file), $upload);
                $verify[] = 'test "$(sha256sum '.escapeshellarg($upload).' | cut -d " " -f 1)" = '.escapeshellarg($checksum);
            }
            if ($service === 'ipsec') {
                $root = dirname($helper, 2);
                $install = 'install -d -m 0755 '.$root
                    .'; stage="$(mktemp -d '.$root.'/release.XXXXXXXX)"; chmod 0755 "$stage"'
                    .'; for source in '.escapeshellarg($tmp).'/*.py; do install -m 0755 "$source" "$stage/"; done'
                    .'; ln -s "$stage" "$stage.link"; mv -Tf "$stage.link" '.$root.'/current'
                    .'; for release in '.$root.'/release.*; do if [ -d "$release" ] && [ "$release" != "$stage" ]; then rm -rf -- "$release"; fi; done';
            } elseif ($service === 'smartdns') {
                $root = dirname($helper, 2);
                $target = escapeshellarg(dirname($helper));
                // The versioned directory is immutable, including across concurrent ACL refresh and deploy jobs.
                $install = 'install -d -m 0755 '.$root.'; if [ ! -d '.$target.' ]; then '
                    .'stage="$(mktemp -d '.$root.'/.install.XXXXXXXX)"; chmod 0755 "$stage"; '
                    .'trap \'rm -rf -- "$stage"\' EXIT; '
                    .'for source in '.escapeshellarg($tmp).'/*; do install -m 0644 "$source" "$stage/"; done; '
                    .'mv -T -- "$stage" '.$target.' 2>/dev/null || test -d '.$target.'; fi';
            } else {
                $install = 'install -d -m 0755 '.dirname($helper).'; '.$engineInstall.'install -m 0755 '.escapeshellarg($tmp.'/host.py').' '.$helper.'.new; mv '.$helper.'.new '.$helper;
            }
            $this->ssh->run($server, $sudo.'sh -ec '.escapeshellarg(implode('; ', $verify).'; '.$install), 55);
            Cache::put($key, true, 3600);
        } finally {
            $this->ssh->run($server, 'rm -rf -- '.escapeshellarg($tmp), 15);
        }
    }
}
