<?php

namespace App\Services;

use App\Jobs\SyncSmartDns;
use App\Models\{ManagedServer, SmartDnsInstance, VpnOperation};
use Illuminate\Support\Facades\{Cache, DB, Schema};
use RuntimeException;
use Throwable;

final class SmartDnsService
{
    private const PROOF_LIFETIME = 600;
    private const QUERY_LIFETIME = 300;

    public function __construct(private readonly ManagedVpnHost $remote)
    {
    }

    public static function publicIp(?string $ip): ?string
    {
        if (!$ip || !filter_var($ip, FILTER_VALIDATE_IP)) return null;
        $packed = inet_pton($ip);
        if (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\0", 10)."\xff\xff") {
            return self::publicIp(inet_ntop(substr($packed, 12)));
        }
        $canonical = inet_ntop($packed);
        return filter_var($canonical, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) ? $canonical : null;
    }

    private function token(object $user, SmartDnsInstance $instance): string
    {
        $message = implode(':', ['smartdns-doh-v1', $instance->owner_id, $user->id, $user->token]);
        return hash_hmac('sha256', $message, (string) config('app.key'));
    }

    private function hasAccess(object $user): bool
    {
        return !$user->banned && (int) ($user->expired_at ?? 0) > time();
    }

    public function details(object $user, bool $profileDelivery = false, ?string $profileTicket = null): ?array
    {
        $details = $this->connectionDetails($user, $profileDelivery, $profileTicket);
        if ($details && !empty($details['profile_server'])) {
            $details['ios_profile'] = SmartDnsIosProfile::ticket($user, $details['profile_server'], $details['profile_addresses']);
        }
        return $details;
    }

    private function connectionDetails(object $user, bool $profileDelivery = false, ?string $profileTicket = null): ?array
    {
        if (SubscriptionServiceType::of($user) !== 'smartdns' || !$user->smart_dns_instance_id) return null;
        $instance = SmartDnsInstance::with('ingress')->find($user->smart_dns_instance_id);
        if (!$instance) return null;
        $ingressOnly = $this->usesIngressEndpoint($instance);
        $registration = $this->registrationState($user, $ingressOnly ? $instance->ingress : $instance, $ingressOnly);
        $display = $this->displayState($instance, $user, $registration, $ingressOnly);
        if ($ingressOnly) {
            $ingress = $instance->ingress;
            $primaryReady = $instance->isReady() && $ingress->isReady();
            $backupReady = $this->backupReady($instance);
            $active = ($primaryReady || $backupReady) && $this->hasAccess($user);
            $profile = $active && $primaryReady ? $this->profileEndpoint($user, $ingress, $profileDelivery, $profileTicket, $instance) : [];
            return $profile + $display + [
                'profile_server' => null, 'active' => $active, 'primary' => $ingress->dns_primary,
                'secondary' => $instance->configuration['ingress_dns_secondary'] ?? $instance->dns_secondary,
                'doh' => $active && $primaryReady ? $this->httpsOrigin($ingress).'/dns-query/'.$this->token($user, $ingress) : null,
                'ingress_doh' => null, 'ingress_ip' => null,
                'ip' => DB::table('speedbox_smart_dns_ingress_accounts')->where('user_id', $user->id)
                    ->where('instance_id', $ingress->id)->value('source_ip'),
                'registration' => $registration,
                'registration_available' => $active && $primaryReady, 'services' => [],
            ];
        }
        $active = $instance->enabled && $this->hasAccess($user) && ($instance->isReady() || $instance->ingress?->isReady());
        $doh = $active && $instance->isReady() && $instance->doh_host
            ? $this->httpsOrigin($instance).'/dns-query/'.$this->token($user, $instance)
            : null;
        $profile = $doh ? $this->profileEndpoint($user, $instance, $profileDelivery, $profileTicket) : [];
        if (!$profile && $active && $instance->ingress?->isReady()) {
            $profile = $this->profileEndpoint($user, $instance->ingress, $profileDelivery, $profileTicket, $instance);
        }
        return $profile + $display + [
            'profile_server' => null, 'active' => $active,
            'primary' => $instance->dns_primary,
            'secondary' => $instance->ingress?->dns_primary ?? $instance->dns_secondary,
            'doh' => $doh,
            'ingress_doh' => $active && $instance->ingress?->isReady() && $instance->ingress->doh_host
                ? $this->httpsOrigin($instance->ingress).'/dns-query/'.$this->token($user, $instance->ingress) : null,
            'ip' => DB::table('speedbox_smart_dns_accounts')->where('user_id', $user->id)
                ->where('instance_id', $instance->id)->value('source_ip'),
            'ingress_ip' => $instance->ingress ? DB::table('speedbox_smart_dns_ingress_accounts')->where('user_id', $user->id)
                ->where('instance_id', $instance->ingress->id)->value('source_ip') : null,
            'registration' => $registration,
            'registration_available' => $active && ($instance->doh_host || $instance->ingress?->doh_host),
            'services' => [],
        ];
    }

    private function ingressAddresses(SmartDnsInstance $host, ?SmartDnsInstance $parent = null): array
    {
        $primary = self::publicIp($host->dns_primary);
        if (!$primary) return [];
        // dns_secondary on a tunneled service may be a different physical host.
        $alias = self::publicIp($parent?->configuration['ingress_dns_secondary'] ?? $host->configuration['secondary_dns_address'] ?? null);
        return $alias && $alias !== $primary && str_contains($alias, ':') === str_contains($primary, ':')
            ? [$primary, $alias] : [$primary];
    }

    private function profileEndpoint(object $user, SmartDnsInstance $host, bool $delivery, ?string $ticket, ?SmartDnsInstance $parent = null): array
    {
        if (!$host->doh_host) return [];
        $addresses = $this->ingressAddresses($host, $parent);
        $installed = Cache::get($this->profileCapability($host));
        if (!$addresses || !is_array($installed) || ($installed['host'] ?? null) !== $host->doh_host
            || ($installed['addresses'] ?? null) !== $addresses || !is_int($installed['checked_at'] ?? null)
            || $installed['checked_at'] < time() - 120 || $installed['checked_at'] > time() + 2) return [];
        $url = 'https://'.$host->doh_host.'/dns-query/'.$this->token($user, $host);
        if ($ticket !== null && !hash_equals(SmartDnsIosProfile::ticket($user, $url, $addresses,
            (int) (explode('.', $ticket)[1] ?? 0)), $ticket)) return [];
        if (!app(SmartDnsProfileProbe::class)->ready($this->endpoint($host), $host->doh_host, $addresses,
            $this->registrationKey($host->id), $delivery) || !$this->hasAccess($user)) return [];
        return ['profile_server' => $url,
            'profile_addresses' => $addresses];
    }

    private function profileCapability(SmartDnsInstance $host): string
    {
        return 'smartdns:profile-443:v1:'.$this->endpoint($host);
    }

    private function encodeNetworkTokens(array &$policy): void
    {
        // Old engines only recognize token_hash. During a rolling upgrade they
        // continue ordinary IP DNS and can never accept a bearer-only DoH grant.
        foreach ($policy['access'] as &$grant) {
            if ($grant['token_hash'] !== null) {
                $grant['bound_token_hash'] = $grant['token_hash'];
                $grant['token_hash'] = null;
            }
        }
        unset($grant);
    }

    // Presentation only. Never use subscription validity to mint credentials or bypass readiness.
    private function displayState(SmartDnsInstance $service, object $user, array $registration, bool $ingressOnly): array
    {
        $valid = $this->hasAccess($user);
        $entry = $service->ingress ?? $service;
        $display = ['subscription_valid' => $valid, 'sync_notice' => null, 'gaming_notice' => null];
        if (!$valid) return $display;
        if (!$service->enabled || $service->status === 'deleting') {
            $display['sync_notice'] = 'اشتراک اعتبار دارد، اما سرویس DNS در دسترس نیست.';
            return $display;
        }
        if (!$service->isReady() || !$entry->isReady()) {
            $display['sync_notice'] = 'اشتراک اعتبار دارد. وضعیت یک یا چند مسیر DNS به‌روز نیست. تنظیمات فعلی دستگاه را حفظ کنید.';
        }
        if (!$this->automatic($service) || !SmartDnsGaming::selected($service->id)) return $display;
        if (app(SmartDnsGaming::class)->paused($service->id)) {
            $display['gaming_notice'] = 'گیمینگ موقتاً توسط مدیر متوقف شده است.';
            return $display;
        }
        if ($service->ingress && !$ingressOnly) $registration = $this->registrationState($user, $entry, true);
        if (!$registration['verified']) {
            $display['gaming_notice'] = match (true) {
                !$registration['method'] => 'برای استفاده از گیمینگ، IP فعلی را با اینترنت محل بازی ثبت کنید.',
                $registration['method'] !== 'dns_proof' => 'ثبت دستی IP برای DNS عادی است. برای گیمینگ، IP فعلی را با اینترنت محل بازی تأیید کنید.',
                $registration['proof_expires'] <= time() => 'مهلت تأیید IP گیمینگ تمام شده است. با اینترنت محل بازی، IP فعلی را دوباره تأیید کنید.',
                default => 'مسیر گیمینگ به تأیید دوبارهٔ IP فعلی نیاز دارد.',
            };
        } elseif ($registration['proof_expires'] < $user->expired_at) {
            $date = \App\Support\JalaliDateFormatter::format($registration['proof_expires'], 'Y/m/d H:i');
            $display['gaming_notice'] = "اشتراک تمدید شده است. برای ادامهٔ گیمینگ، پیش از $date با اینترنت محل بازی، IP فعلی را دوباره تأیید کنید.";
        }
        return $display;
    }

    private function registrationState(object $user, SmartDnsInstance $route, bool $ingress): array
    {
        $row = DB::table($ingress ? 'speedbox_smart_dns_ingress_accounts' : 'speedbox_smart_dns_accounts')
            ->where('instance_id', $route->id)->where('user_id', $user->id)->first();
        if (!$row) return ['method' => null, 'verified' => false];
        $row->expired_at = $user->expired_at;
        return ['method' => $row->registration_method, 'verified_at' => $row->verified_at, 'proof_expires' => (int) $row->proof_expires,
            'verified' => $this->hasAccess($user) && (bool) $this->sensitiveFields($row, $route)];
    }

    private function httpsOrigin(SmartDnsInstance $instance): string
    {
        return 'https://'.$instance->doh_host.((int) $instance->doh_port === 443 ? '' : ':'.$instance->doh_port);
    }

    private function usesIngressEndpoint(SmartDnsInstance $instance): bool
    {
        return !empty($instance->configuration['relay_address']) && $instance->ingress !== null
            && $instance->ingress->doh_host === $instance->doh_host;
    }

    public function engineTopology(SmartDnsInstance $instance): array
    {
        $ingress = $instance->ingress;
        if (!$ingress) {
            return ['dns' => ['entry' => [$instance->dns_primary, $instance->dns_secondary]],
                'relay' => 'none'];
        }

        $dns = ['entry' => [$ingress->dns_primary]];
        if (!$this->usesIngressEndpoint($instance)) {
            $dns['exit'] = [$instance->dns_primary];
        } elseif ($alias = $instance->configuration['ingress_dns_secondary'] ?? null) {
            $dns['entry'][] = $alias;
        } elseif ($instance->dns_secondary && $instance->dns_secondary !== $ingress->dns_primary) {
            $dns['exit'] = [$instance->dns_secondary];
        }

        $relay = empty($instance->configuration['relay_address']) || $this->localPilot($instance)
            ? 'none' : ($this->automatic($instance) ? 'fallback' : 'required');
        return ['dns' => $dns, 'relay' => $relay];
    }

    private function backupReady(SmartDnsInstance $instance): bool
    {
        return (!empty($instance->configuration['managed_tunnel']) && $instance->dns_secondary) && $instance->enabled
            && $instance->last_synced_at?->gt(now()->subMinutes(3))
            && in_array($instance->status, ['ready', 'failed'], true);
    }

    public function registrationEndpoints(object $user): array
    {
        if (!$this->hasAccess($user)) return [];
        $instance = SmartDnsInstance::with('ingress')->find($user->smart_dns_instance_id);
        if (!$instance?->enabled) return [];
        $endpoints = [];
        $ingressOnly = $this->usesIngressEndpoint($instance);
        $routes = $ingressOnly ? [$instance->ingress] : array_filter([$instance, $instance->ingress]);
        foreach ($routes as $route) {
            if (!$route->isReady() || !$route->doh_host || ($ingressOnly && !$instance->isReady())) continue;
            $query = $this->registrationQuery($route->id, $user->token);
            $endpoints[] = ['id' => $route->id, 'url' => $this->httpsOrigin($route).'/register-ip/'.rtrim($query, '.')];
        }
        return ['endpoints' => $endpoints,
            'partial' => count($routes) > count($endpoints)];
    }

    private function registrationKey(int $instanceId): string
    {
        return hash_hmac('sha256', 'smartdns-registration-v1:'.$instanceId, (string) config('app.key'));
    }

    private function endpoint(SmartDnsInstance $route): string
    {
        return hash('sha256', implode('|', [$route->id, $route->owner_id, $route->managed_server_id,
            $route->dns_primary, $route->doh_host, $route->doh_port, $route->proof_epoch]));
    }

    private function challengeAccount(SmartDnsInstance $route, object $user, string $table): string
    {
        $generation = DB::table($table)->where('instance_id', $route->id)->where('user_id', $user->id)->value('grant_generation');
        $context = implode('|', ['proof-v2', $user->token, $user->smart_dns_instance_id, $this->endpoint($route), $generation]);
        return substr(hash_hmac('sha256', $context, $this->registrationKey($route->id)), 0, 32);
    }

    public function registrationQuery(int $instanceId, string $token): string
    {
        $key = $this->registrationKey($instanceId);
        // Leave headroom for clock differences between the panel and resolver.
        $expires = time() + self::QUERY_LIFETIME;
        $route = SmartDnsInstance::findOrFail($instanceId);
        $user = DB::table('v2_user')->where('token', $token)->where('service_type', 'smartdns')->first();
        abort_unless($user, 404);
        $table = (int) $user->smart_dns_instance_id === $instanceId ? 'speedbox_smart_dns_accounts' : 'speedbox_smart_dns_ingress_accounts';
        $account = $this->challengeAccount($route, $user, $table);
        $signature = substr(hash_hmac('sha256', "query:$expires:$account", $key), 0, 32);

        return "$expires.$account.$signature.speedbox-ip.invalid.";
    }

    public function activateFromDns(string $token, string $proof, ?int $routeId = null): void
    {
        abort_unless(preg_match('/\Asbip1:([0-9]{10}):([a-f0-9:.]{1,45}):([a-f0-9]{64})\z/', trim(trim($proof), '"'), $matches),
            422, 'تأیید IP انجام نشد. دوباره تلاش کنید.');
        [, $expires, $address, $signature] = $matches;
        $now = time();
        abort_unless((int) $expires >= $now && (int) $expires <= $now + self::PROOF_LIFETIME,
            422, 'زمان تأیید IP تمام شد. دوباره تلاش کنید.');

        $instanceId = DB::table('v2_user')->where('token', $token)->where('service_type', 'smartdns')
            ->value('smart_dns_instance_id');
        abort_unless($instanceId, 404);
        $routeId ??= (int) $instanceId;
        $this->register($token, $address, (int) $instanceId, $routeId, [$expires, $signature]);
    }

    public function activate(string $token, ?string $address, ?int $verifiedInstanceId = null, ?int $routeId = null): void
    {
        $this->register($token, $address, $verifiedInstanceId, $routeId);
    }

    private function register(string $token, ?string $address, ?int $verifiedInstanceId, ?int $routeId, ?array $proof = null): void
    {
        $ip = self::publicIp($address);
        abort_unless($ip, 422, 'IP عمومی اینترنت فعلی قابل تشخیص نیست.');
        $account = DB::table('v2_user')->where('token', $token)->where('service_type', 'smartdns')->first();
        abort_unless($account?->smart_dns_instance_id, 404);
        abort_if($verifiedInstanceId !== null && (int) $account->smart_dns_instance_id !== $verifiedInstanceId,
            409, 'سرور اشتراک تغییر کرده است. صفحه را تازه‌سازی کنید و دوباره درخواست DNS بفرستید.');
        DB::transaction(function () use ($account, $token, $ip, $routeId, $proof) {
            $instance = SmartDnsInstance::whereKey($account->smart_dns_instance_id)->lockForUpdate()->first();
            $user = DB::table('v2_user')->where('id', $account->id)->lockForUpdate()->first();
            abort_unless($instance?->enabled && $user && (int) $user->smart_dns_instance_id === $instance->id
                && hash_equals($user->token, $token) && $this->hasAccess($user), 403, 'سرویس در دسترس نیست یا اعتبار آن به پایان رسیده است.');
            abort_if($routeId === null && $instance->ingress_instance_id, 422, 'IP باید از مسیر Smart DNS تأیید شود.');
            $isIngress = $routeId !== null && $routeId !== $instance->id;
            abort_if($isIngress && (int) $instance->ingress_instance_id !== $routeId, 403, 'مسیر ثبت IP معتبر نیست.');
            $route = $isIngress ? SmartDnsInstance::whereKey($routeId)->lockForUpdate()->first() : $instance;
            abort_unless($route?->isReady(), 403, 'مسیر DNS در دسترس نیست.');
            abort_if(!$isIngress && (!empty($instance->configuration['managed_tunnel']) || $this->usesIngressEndpoint($instance)), 403,
                'IP برای DNS اصلی و دوم از ورودی ایران تأیید می‌شود.');
            abort_if(!$proof && $routeId !== null && str_contains($ip, ':') !== str_contains($route->dns_primary, ':'), 422,
                'نوع IP اتصال با آدرس DNS این مسیر یکسان نیست.');
            $primaryTable = 'speedbox_smart_dns_accounts';
            $ingressTable = 'speedbox_smart_dns_ingress_accounts';
            $table = $isIngress ? $ingressTable : $primaryTable;
            if ($proof) {
                [$expires, $signature] = $proof;
                $challenge = $this->challengeAccount($route, $user, $table);
                $expected = hash_hmac('sha256', "proof:$expires:$challenge:$ip", $this->registrationKey($route->id));
                abort_unless((int) $expires >= time() && hash_equals($expected, $signature), 422, 'کد تأیید DNS متعلق به این اشتراک نیست یا معتبر نیست.');
            }
            SmartDnsNetworkBinding::register((int) $user->id, $ip, $instance);
            // A proof for an earlier network must not revive on a later move back.
            $other = $isIngress ? $primaryTable : $ingressTable;
            DB::table($other)->where('user_id', $user->id)->where('source_ip', '!=', $ip)->delete();
            $registrations = DB::table($table);
            foreach ([$primaryTable, $ingressTable] as $registry) {
                $this->releaseExpiredIp($registry, $route->id, $ip, (int) $user->id);
            }
            $registrations->upsert([
                'user_id' => $user->id, 'instance_id' => $route->id, 'source_ip' => $ip,
                'created_at' => now(), 'updated_at' => now(),
                'registration_method' => $proof ? 'dns_proof' : 'unverified',
                'verified_at' => $proof ? time() : null, 'proof_expires' => $proof ? $user->expired_at : null,
                'verified_endpoint' => $proof ? $this->endpoint($route) : null, 'grant_generation' => bin2hex(random_bytes(16)),
            ], ['user_id'], ['instance_id', 'source_ip', 'updated_at', 'registration_method', 'verified_at',
                'proof_expires', 'verified_endpoint', 'grant_generation']);
            SyncSmartDns::dispatch($route->id)->afterCommit();
        }, 3);
    }

    private function releaseExpiredIp(string $table, int $instanceId, string $ip, int $userId): void
    {
        $registrations = DB::table($table);
        $previous = (clone $registrations)->where('instance_id', $instanceId)->where('source_ip', $ip)->first();
        if (!$previous || (int) $previous->user_id === $userId) return;
        $owner = DB::table('v2_user')->where('id', $previous->user_id)->lockForUpdate()->first();
        $ownerInstance = $owner ? SmartDnsInstance::find($owner->smart_dns_instance_id) : null;
        $ownerRoute = $table === 'speedbox_smart_dns_accounts' ? $ownerInstance?->id : $ownerInstance?->ingress_instance_id;
        abort_if($ownerRoute === $instanceId && $ownerInstance->enabled && $this->hasAccess($owner), 409,
            'این IP قبلاً روی یک اشتراک فعال همین ورودی ثبت شده است. برای این اشتراک از یک شبکهٔ دیگر استفاده کنید.');
        $registrations->where('user_id', $previous->user_id)->delete();
    }

    public function tick(): void
    {
        if (!Schema::hasTable('speedbox_smart_dns_instances')) return;
        SmartDnsInstance::whereNull('configuration->managed_ingress')->where(function ($query) {
            $query->where(fn ($active) => $active->where('enabled', true)->whereNot('status', 'deleting'))
                ->orWhere('status', 'deleting')
                ->orWhere(fn ($cleanup) => $cleanup->whereNotNull('configuration->retiring_ingresses')
                    ->orWhereNotNull('configuration->retiring_tunnels')->orWhereNotNull('configuration->retiring_hosts'));
        })->orderBy('id')->eachById(
            function (SmartDnsInstance $instance) {
                $config = $instance->configuration ?? [];
                if ($instance->status !== 'ready' || !empty($config['retiring_ingresses'])
                    || !empty($config['retiring_tunnels']) || !empty($config['retiring_hosts'])) {
                    SyncSmartDns::dispatch($instance->id);
                    return;
                }
                \App\Jobs\PeriodicSmartDnsSync::dispatch($instance->id, time());
            }
        );
    }

    public function refreshManagedIngressAccess(): bool
    {
        if (!Schema::hasTable('speedbox_smart_dns_instances')) return true;

        $success = true;
        foreach ($this->leaseHosts()->where('configuration->managed_ingress', true)->pluck('id') as $id) {
            if (!$this->renewAccess($id)) $success = false;
        }
        return $success;
    }

    public function leaseHosts()
    {
        return SmartDnsInstance::query()->where('enabled', true)->where('status', '!=', 'deleting')
            ->where(fn ($available) => $available->whereNotNull('last_synced_at')->orWhereNotNull('lease_ack_at'))
            ->where(fn ($q) => $q->whereNull('configuration->managed_ingress')->orWhereExists(fn ($parent) => $parent->selectRaw('1')
                ->from('speedbox_smart_dns_instances as parent')->whereColumn('parent.ingress_instance_id', 'speedbox_smart_dns_instances.id')
                ->where('parent.enabled', true)->where('parent.status', '!=', 'deleting')))
            ->orderBy('lease_attempt_at')->orderBy('id');
    }

    public function renewAccess(int $id): bool
    {
        $host = $this->leaseHosts()->with('server')->whereKey($id)->first();
        if (!$host) return true;
        $lock = $this->workerLock('lease', $id, 32);
        if (!$lock->get()) return true;
        try {
            $host->update(['lease_attempt_at' => time()]);
            if ($host->lease_deadline && $host->lease_deadline - time() < 75) {
                logger()->warning('Smart DNS access lease approaches expiry.', ['instance_id' => $id,
                    'seconds_remaining' => max(0, $host->lease_deadline - time())]);
            }
            $tickets = SmartDnsNetworkBinding::pending($host);
            $lease = $this->accessLease($host);
            // A handoff receipt acknowledges this precise, drained snapshot.
            if ($tickets) $lease['access'] = array_values(array_filter($lease['access'], fn ($r) => !isset($tickets[$r['subject']])));

            $this->encodeNetworkTokens($lease);
            $result = $this->remote->withinBudget(20, fn () => $this->remote->request('smartdns', $host->server,
                'refresh_access', ['owner' => $host->owner_id] + $lease));
            if (empty($result['refreshed'])) throw new RuntimeException('lease_not_acknowledged');
            if (($result['doh_network_binding'] ?? 0) === 1) {
                SmartDnsNetworkBinding::acknowledge($host, $tickets);
            }
            $front = $result['profile_443'] ?? null;
            if (($result['doh_network_binding'] ?? 0) === 1 && is_array($front) && ($front['host'] ?? null) === $host->doh_host
                && is_int($front['checked_at'] ?? null) && $front['checked_at'] >= time() - 45 && $front['checked_at'] <= time() + 2
                && !empty($front['addresses']) && is_array($front['addresses'])) {
                Cache::put($this->profileCapability($host), array_intersect_key($front, array_flip(['host', 'addresses', 'checked_at'])),
                    $front['checked_at'] + 120 - time());
            } else {
                Cache::forget($this->profileCapability($host));
            }
            $fields = ['lease_ack_at' => time(), 'lease_deadline' => $lease['valid_until'], 'lease_error' => null];
            // Old helpers acknowledge only the 180-second lease during a rolling update.
            $fields['ordinary_lease_deadline'] = min((int) ($result['ordinary_until'] ?? $lease['valid_until']), $lease['dns_lease']['until']);
            if ($host->configuration['managed_ingress'] ?? false) $fields['last_synced_at'] = now();
            $host->update($fields);
            try {
                SmartDnsPresence::receive($host, $lease['access'], $result['activity'] ?? null);
            } catch (Throwable $error) {
                // A failed telemetry cache must not turn a successful lease into a failure.
                logger()->warning('Smart DNS activity unavailable.', ['instance_id' => $id, 'type' => get_class($error)]);
            }
            return true;
        } catch (Throwable $error) {
            $reason = $error->getMessage() === 'lease_not_acknowledged' ? 'lease_not_acknowledged' : match ($error->getCode()) {
                1001 => 'ssh_connection_failed', 1002 => 'ssh_command_failed_or_timed_out', default => 'host_refresh_failed',
            };
            $host->update(['lease_error' => $reason]);
            logger()->warning('Smart DNS access renewal failed.', ['instance_id' => $id, 'reason' => $reason,
                'seconds_remaining' => max(0, (int) $host->lease_deadline - time())]);
            return false;
        } finally {
            $lock->release();
        }
    }

    private function workerLock(string $purpose, int $id, int $seconds)
    {
        return config('cache.default') === 'file' ? new SmartDnsProcessLock($purpose.'-'.$id)
            : Cache::lock('smartdns:'.$purpose.':'.$id, $seconds);
    }

    public function queue(SmartDnsInstance $instance, string $action, ?SmartDnsInstance $previous = null): void
    {
        $instance->update(['status' => $action === 'delete' ? 'deleting' : 'queued', 'last_error' => null, 'last_synced_at' => null]);
        VpnOperation::record('smartdns', $instance->id, $action, $previous ? ['smartdns_previous' => $previous->getRawOriginal()] : null);
        SyncSmartDns::dispatch($instance->id)->afterCommit();
        if ($instance->ingress_instance_id && empty($instance->configuration['managed_tunnel'])) {
            SyncSmartDns::dispatch($instance->ingress_instance_id)->afterCommit();
        }
    }

    public function synchronize(int $id): bool
    {
        $target = SmartDnsInstance::find($id);
        if ($target?->configuration['managed_ingress'] ?? false) {
            $id = (int) SmartDnsInstance::where('ingress_instance_id', $id)->value('id');
            if (!$id) return true;
        }
        $lock = $this->workerLock('sync', $id, 1150);
        if (!$lock->get()) return false;
        $operation = null;
        try {
            $instance = SmartDnsInstance::with('server')->find($id);
            if (!$instance || VpnOperation::transferPending('smartdns', $id)) return true;
            $operation = VpnOperation::start('smartdns', $id) ?? VpnOperation::where('service_type', 'smartdns')
                ->where('instance_id', $id)->where('status', 'running')->latest('id')->first();
            $route = $instance->configuration['managed_tunnel'] ?? null;
            if ($instance->status === 'deleting' && $operation?->action !== 'delete') return true;
            if ($operation?->action === 'delete') {
                if (($operation->transfer_context['cleanup_retry_at'] ?? 0) > time()) return true;
                $this->retire($instance, $operation);
                return true;
            }
            $this->cleanupTunnels($instance);
            $this->cleanupFormerHost($instance);
            if (!$instance->enabled && !$operation) {
                $this->cleanupIngresses($instance);
                return true;
            }
            if ($route && $instance->enabled && !$this->localPilot($instance)) {
                $tunnel = app(SmartDnsTunnel::class);
                if ($operation && in_array($operation->action, ['sync', 'enable'], true)
                    && empty($operation->transfer_context['smartdns_mapping_reconciled'])) {
                    try {
                        $repair = $tunnel->reconcileMapping($instance);
                        if ($operation->progress < 15) $tunnel->retry($instance);
                    } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $error) {
                        if (!$this->automatic($instance)) {
                            throw new \DomainException('آماده‌سازی نگاشت HTTPS انجام نشد. '.$error->getMessage(), previous: $error);
                        }
                        $repair = null;
                    }
                    $route = $instance->configuration['managed_tunnel'];
                    if ($repair) {
                        $operation->update(['transfer_context' => array_replace($operation->transfer_context ?? [],
                            ['smartdns_mapping_reconciled' => true])]);
                        $operation->recordProgress(15, $repair);
                    }
                }
                if (!$this->automatic($instance) && !$tunnel->ready($route, $instance)) {
                    if ($operation && $operation->progress < 15) $operation->recordProgress(15, 'در انتظار آماده‌شدن تونل ایران به خارج.');
                    return true;
                }
            }
            $operation?->recordProgress(35, 'اعمال تنظیمات و دسترسی اکانت‌ها روی سرور DNS.');
            $foreignReady = true;
            if ($route) {
                $foreignReady = $this->synchronizeTunnel($instance, $operation);
            } elseif ($instance->enabled) {
                $this->applyHost($instance);
            } else {
                $this->stopHost($instance);
            }
            $instance->update(['status' => $instance->enabled ? 'ready' : 'disabled', 'last_error' => null, 'last_synced_at' => now()]);
            $operation?->recordProgress(100, $foreignReady ? 'تنظیمات Smart DNS اعمال شد.'
                : 'Resolve ورودی ایران فعال است. مسیر پشتیبان خارج هنوز آماده نیست.', 'succeeded');
            $this->cleanupIngresses($instance);
        } catch (Throwable $error) {
            $message = $error instanceof \DomainException ? $error->getMessage() : ($error instanceof RuntimeException && $error->getCode() === 1001
                ? 'ارتباط با سرور Smart DNS برقرار نشد.' : 'اعمال تنظیمات Smart DNS ناموفق بود. سرویس و پورت‌های DNS و DoH را روی سرور بررسی کنید.');
            if (isset($instance) && $operation?->action === 'delete' && !($error instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface)) {
                $this->retryRetirement($instance, $operation, $operation->transfer_context ?? [], $instance->id, 'cleanup_unconfirmed');
                return true;
            }
            SmartDnsInstance::whereKey($id)->whereNot('status', 'deleting')->update(['status' => 'failed', 'last_error' => $message]);
            if (isset($instance) && ($previous = $operation?->transfer_context['smartdns_previous'] ?? null)) {
                try {
                    $this->restoreTopology($instance, $previous);
                    $message .= ' تنظیمات مسیر قبلی بازیابی شد.';
                } catch (Throwable) {
                    $message .= ' بازیابی مسیر قبلی کامل نشد. همگام‌سازی را اجرا کنید.';
                }
            }
            if (isset($instance) && $instance->enabled && $instance->status !== 'deleting' && $operation?->action !== 'delete'
                && (!empty($instance->configuration['managed_tunnel']) && $instance->dns_secondary)
                && !$instance->last_synced_at?->gt(now()->subSeconds(45))) {
                try {
                    $this->applyHost($instance);
                    $instance->update(['last_synced_at' => now()]);
                } catch (Throwable) {
                    // The primary failure remains the operation result.
                }
            }
            $operation?->fail($message);
            SmartDnsInstance::whereKey($id)->where('status', 'deleting')->update(['status' => 'delete_failed', 'last_error' => $message]);
            if (isset($instance) && !$operation) {
                $this->cleanupIngresses($instance->refresh());
            }
        } finally {
            $lock->release();
        }
        return true;
    }

    private function synchronizeTunnel(SmartDnsInstance $instance, ?VpnOperation $operation = null): bool
    {
        $ingress = $instance->ingress;
        if (!$ingress) throw new \DomainException('ورودی ایران برای این Smart DNS پیدا نشد.');
        $ingress->enabled = $instance->enabled;
        $ingress->save();
        $foreignReady = true;
        if ($instance->enabled) {
            if ($this->automatic($instance)) {
                $this->applyHost($ingress);
                $operation?->recordProgress(75, 'Resolve ورودی ایران فعال است. آماده‌سازی مسیر پشتیبان خارج.');
                try {
                    $foreignReady = app(SmartDnsTunnel::class)->ready($instance->configuration['managed_tunnel'], $instance);
                    if ($foreignReady) {
                        // The Iranian listener has already been applied. Allow the remote host to install missing packages.
                        $this->remote->withinBudget(180, fn () => $this->applyHost($instance));
                        if ($operation) $this->remote->withinBudget(6, fn () => $this->probeRelay($ingress));
                    }
                } catch (Throwable $error) {
                    $foreignReady = false;
                    $detail = $error instanceof \DomainException && str_starts_with($error->getMessage(), 'Runtime prerequisite (smartdns-host):')
                        ? $error->getMessage() : null;
                    logger()->warning('Smart DNS automatic foreign path is temporarily unavailable.',
                        ['instance_id' => $instance->id, 'prerequisite_error' => $detail]);
                }
            } elseif ($this->localPilot($instance)) {
                $this->applyHost($ingress);
            } else {
                $pilot = !empty($instance->configuration['pilot']);
                // When a test ingress already has a certificate, enable the receiving
                // relay endpoint before directing its queries to the new endpoint.
                $previousChain = $ingress->recovery_certificate['cert_content'] ?? null;
                $originFirst = $pilot && ManagedServiceCertificate::backup($ingress->recovery_certificate, $instance->doh_host);
                if ($originFirst) $this->applyHost($instance);
                $this->applyHost($ingress);
                if (!$originFirst || $previousChain !== ($ingress->recovery_certificate['cert_content'] ?? null)) {
                    $this->applyHost($instance);
                }
                if ($instance->dns_secondary) $instance->update(['last_synced_at' => now()]);
                $operation?->recordProgress(75, 'بررسی اتصال ایران به خارج، گواهی DoH و پاسخ DNS بالادست.');
                $this->probeRelay($ingress);
            }
        } else {
            $this->stopHost($ingress);
            $this->stopHost($instance);
        }
        $ingress->update(['status' => $instance->enabled ? 'ready' : 'disabled', 'last_error' => null, 'last_synced_at' => now()]);
        return $foreignReady;
    }

    private function localPilot(SmartDnsInstance $instance): bool
    {
        return ($instance->configuration['pilot']['resolve_from'] ?? null) === 'iran';
    }

    private function automatic(SmartDnsInstance $instance): bool
    {
        $config = $instance->configuration ?? [];
        return array_key_exists('upstream', $config) && $config['upstream'] === null;
    }

    public function activateTransfer(SmartDnsInstance $target): void
    {
        $this->applyHost($target, true);
        $ingress = $target->ingress;
        $ingress->configuration = array_replace($ingress->configuration,
            array_intersect_key($target->configuration, array_flip(['upstream', 'upstream_port'])));
        $this->applyHost($ingress, true, $target);
        if (!$this->localPilot($target) && !$this->automatic($target)) $this->probeRelay($ingress);
        $ingress->fill(['status' => 'ready', 'last_error' => null, 'last_synced_at' => now()]);
    }

    public function probeRelay(SmartDnsInstance $ingress): void
    {
        try {
            $this->remote->request('smartdns', $ingress->server, 'check_relay', ['owner' => $ingress->owner_id]);
        } catch (RuntimeException $error) {
            $detail = match ($error->getMessage()) {
                'relay_tcp' => 'اتصال TCP به پورت داخلی تونل روی سرور ایران برقرار نشد.',
                'relay_tls_certificate' => 'اعتبارسنجی نام دامنه یا زنجیرهٔ گواهی DoH روی مسیر تونل ناموفق بود.',
                'relay_tls' => 'تونل اتصال TCP را پذیرفت، اما برقراری TLS با سرور خارج کامل نشد.',
                'relay_http_403' => 'خروجی تونل درخواست احراز هویت‌شدهٔ Smart DNS را با HTTP 403 رد کرد.',
                'relay_http' => 'خروجی تونل پاسخ معتبر DoH به درخواست HTTPS نداد.',
                'relay_dns_upstream' => 'تونل و DoH پاسخ دادند، اما DNS بالادست سرور خارج جواب معتبر نداد.',
                'relay_missing' => 'مسیر تونل در تنظیمات فعال سرور ایران پیدا نشد.',
                default => match ($error->getCode()) {
                    1001 => 'اتصال مدیریتی SSH به سرور ایران برای بررسی تونل برقرار نشد.',
                    1002 => 'برنامهٔ بررسی Smart DNS روی سرور ایران با خطای اجرایی متوقف شد.',
                    default => 'اجرای بررسی تونل Smart DNS روی سرور ایران کامل نشد.',
                },
            };
            throw new \DomainException($detail, previous: $error);
        }
    }

    private function restoreTopology(SmartDnsInstance $instance, array $original): void
    {
        $currentIngressId = $instance->ingress_instance_id;
        $currentRoute = $instance->configuration['managed_tunnel'] ?? null;
        unset($original['updated_at'], $original['created_at']);
        $previous = (new SmartDnsInstance())->newFromBuilder($original);
        $config = $previous->configuration;
        if ($currentRoute && $currentIngressId && $currentIngressId !== $previous->ingress_instance_id) {
            $config['retiring_ingresses'][] = ['ingress_id' => $currentIngressId, 'route' => $currentRoute];
        }

        $instance->setRawAttributes(array_replace($instance->getAttributes(), $original));
        $instance->unsetRelation('ingress');
        $instance->fill(['configuration' => $config, 'status' => 'failed']);
        $instance->save();
        if (!$instance->enabled) return;
        if (!empty($config['managed_tunnel'])) $this->synchronizeTunnel($instance);
        else $this->applyHost($instance);
        $instance->update(['status' => 'ready', 'last_synced_at' => now()]);
    }

    private function cleanupTunnels(SmartDnsInstance $instance): void
    {
        $pending = $instance->configuration['retiring_tunnels'] ?? [];
        foreach ($pending as $route) {
            if (($instance->configuration['managed_tunnel']['id'] ?? null) === $route['id']
                || (!empty($route['wait_for_repair']) && $instance->enabled && !in_array($instance->status, ['ready', 'deleting'], true))) continue;
            try {
                if (!app(SmartDnsTunnel::class)->remove($route)) continue;
                DB::transaction(function () use ($instance, $route) {
                    $row = SmartDnsInstance::whereKey($instance->id)->lockForUpdate()->firstOrFail();
                    $config = $row->configuration;
                    $remaining = array_filter($config['retiring_tunnels'] ?? [], fn ($item) => $item['id'] !== $route['id']);
                    if ($remaining) $config['retiring_tunnels'] = array_values($remaining);
                    else unset($config['retiring_tunnels']);
                    $row->update(['configuration' => $config]);
                });
                $instance->refresh();
            } catch (Throwable) {
                // Deployment leases or an interrupted removal can be retried on the next sync.
            }
        }
    }

    private function cleanupIngresses(SmartDnsInstance $instance): void
    {
        $config = $instance->configuration;
        $items = $config['retiring_ingresses'] ?? [];
        if (!$items) return;
        $removed = [];
        foreach ($items as $item) {
            $edge = SmartDnsInstance::with('server')->find($item['ingress_id']);
            if ($edge && (empty($edge->configuration['managed_ingress'])
                || SmartDnsInstance::where('ingress_instance_id', $edge->id)->exists())) continue;
            try {
                if ($edge?->server) $this->remote->request('smartdns', $edge->server, 'remove', ['owner' => $edge->owner_id]);
                if (!app(SmartDnsTunnel::class)->remove($item['route'])) continue;
                DB::transaction(function () use ($edge, $item) {
                    DB::table('speedbox_smart_dns_ingress_accounts')->where('instance_id', $item['ingress_id'])->delete();
                    $edge?->delete();
                }, 3);
                $removed[] = $item['ingress_id'];
            } catch (Throwable $error) {
                \Illuminate\Support\Facades\Log::warning('Smart DNS ingress cleanup will be retried.', [
                    'instance_id' => $instance->id, 'ingress_id' => $item['ingress_id'], 'error_type' => get_class($error),
                ]);
            }
        }
        if (!$removed) return;
        $config = DB::transaction(function () use ($instance, $removed) {
            $locked = SmartDnsInstance::whereKey($instance->id)->lockForUpdate()->firstOrFail();
            $config = $locked->configuration;
            $remaining = array_filter($config['retiring_ingresses'] ?? [],
                fn ($item) => !in_array($item['ingress_id'], $removed, true));
            if ($remaining) $config['retiring_ingresses'] = array_values($remaining);
            else unset($config['retiring_ingresses']);
            $locked->update(['configuration' => $config]);
            return $config;
        }, 3);
        $instance->configuration = $config;
        $instance->syncOriginalAttribute('configuration');
    }

    private function cleanupFormerHost(SmartDnsInstance $instance): void
    {
        foreach ($instance->configuration['retiring_hosts'] ?? [] as $hostId => $entry) {
            if (($entry['retry_at'] ?? 0) > time()) continue;
            $lock = Cache::lock('managed-vpn:destination:'.$hostId, 35);
            if (!$lock->get()) continue;
            try {
                $current = SmartDnsInstance::where('managed_server_id', $hostId)->first();
                if ($current && $current->id !== $instance->id && $current->status !== 'ready') continue;
                $next = null;
                if (!$current) {
                    try {
                        $server = ManagedServer::find($hostId);
                        if (!$server) throw new RuntimeException('cleanup_host_missing');
                        $this->remote->withinBudget(6, fn () => $this->remote->request('smartdns', $server, 'remove', ['owner' => $entry['owner']]));
                    } catch (RuntimeException|\JsonException $error) {
                        $attempt = min(5, 1 + ($entry['attempt'] ?? 0));
                        $next = ['owner' => $entry['owner'], 'attempt' => $attempt, 'retry_at' => time() + min(900, 30 * 2 ** $attempt),
                            'error' => $error->getCode() === 1001 ? 'ssh_connection_failed' : 'cleanup_unconfirmed'];
                    }
                }
                DB::transaction(function () use ($instance, $hostId, $entry, $next) {
                    $row = SmartDnsInstance::whereKey($instance->id)->lockForUpdate()->firstOrFail();
                    $config = $row->configuration;
                    if (($config['retiring_hosts'][$hostId] ?? null) !== $entry) return;
                    if ($next) $config['retiring_hosts'][$hostId] = $next;
                    else unset($config['retiring_hosts'][$hostId]);
                    if (!$config['retiring_hosts']) unset($config['retiring_hosts']);
                    $row->update(['configuration' => $config]);
                });
                $instance->refresh();
                break; // At most one remote cleanup per service per sweep.
            } finally {
                $lock->release();
            }
        }
    }

    private function retire(SmartDnsInstance $instance, VpnOperation $operation): void
    {
        $retirement = app(VpnServiceRetirement::class);
        $retirement->assertDeletable('smartdns', $instance->id);
        $ingress = isset($instance->configuration['managed_tunnel']) ? $instance->ingress : null;
        if ($ingress) $retirement->assertDeletable('smartdns', $ingress->id);
        $context = $operation->transfer_context ?? [];
        $cleanup = new VpnCleanup('smartdns', $instance->id);
        $config = $instance->configuration;
        $edges = [];
        foreach ($config['retiring_ingresses'] ?? [] as $item) {
            $edge = SmartDnsInstance::with('server')->find($item['ingress_id']);
            if ($edge && (empty($edge->configuration['managed_ingress'])
                || SmartDnsInstance::where('ingress_instance_id', $edge->id)->exists())) continue;
            if ($edge) {
                $retirement->assertDeletable('smartdns', $edge->id);
                $edges[$edge->id] = $edge;
            }
            $cleanup->tunnel($item['route']);
        }
        if ($ingress) $edges[$ingress->id] = $ingress;
        foreach ([$instance, ...array_values($edges)] as $target) {
            $identity = $target->managed_server_id.':'.$target->owner_id;
            if (in_array($identity, $context['cleanup_ack'] ?? [], true)) continue;
            $cleanup->host($target->server, ['owner' => $target->owner_id]);
        }
        foreach ($config['retiring_hosts'] ?? [] as $hostId => $old) {
            if ($server = ManagedServer::find($hostId)) {
                $cleanup->host($server, ['owner' => $old['owner']], defer: true);
            }
        }
        foreach ($config['retiring_tunnels'] ?? [] as $route) $cleanup->tunnel($route);
        if (isset($config['managed_tunnel'])) $cleanup->tunnel($config['managed_tunnel']);
        DB::transaction(function () use ($instance, $retirement, $operation, $edges, $cleanup) {
            SmartDnsInstance::whereKey($instance->id)->lockForUpdate()->firstOrFail();
            $retirement->retire('smartdns', $instance->id);
            $instance->delete();
            foreach ($edges as $edge) {
                SmartDnsInstance::whereKey($edge->id)->lockForUpdate()->firstOrFail();
                if (SmartDnsInstance::where('ingress_instance_id', $edge->id)->exists()) {
                    throw new RuntimeException('ورودی در حال استفاده است.');
                }
                $retirement->retire('smartdns', $edge->id);
                $edge->delete();
            }
            $operation->update(['transfer_context' => null]);
            $operation->recordProgress(100, 'Smart DNS از پنل حذف شد.'.$cleanup->save(), 'succeeded');
        }, 3);
    }

    private function retryRetirement(SmartDnsInstance $instance, VpnOperation $operation, array $context, int $host, string $reason): void
    {
        $attempt = min(5, 1 + ($context['cleanup_attempt'] ?? 0));
        $operation->update(['transfer_context' => array_replace($context, ['cleanup_attempt' => $attempt,
            'cleanup_retry_at' => time() + min(900, 30 * 2 ** $attempt), 'cleanup_host_id' => $host, 'cleanup_error' => $reason])]);
        $message = 'حذف روی میزبان تأیید نشد. پاک‌سازی به‌صورت خودکار تکرار می‌شود.';
        if ($instance->last_error !== $message) {
            $instance->update(['last_error' => $message]);
            $operation->recordProgress(65, $message);
        }
    }

    public function applyHost(SmartDnsInstance $instance, bool $recovery = false, ?SmartDnsInstance $relayParent = null): void
    {
        $policy = $this->policy($instance, $relayParent);
        $this->encodeNetworkTokens($policy);
        try {
            $material = $this->certificateMaterial($instance, $recovery);
        } catch (\DomainException $error) {
            $material = null;
            $policy['certificate_source_pending'] = true;
        }
        if ($material) {
            $policy['certificate'] = $material;
        } elseif ($instance->doh_host && ($fallback = ManagedServiceCertificate::backup($instance->recovery_certificate, $instance->doh_host))) {
            $policy['certificate_fallback'] = $fallback;
        }
        try {
            $result = $this->remote->request('smartdns', $instance->server, 'apply', $policy);
        } catch (RuntimeException $error) {
            if ($error->getMessage() === 'primary_dns_address_not_assigned') {
                throw new \DomainException('برای سرویس دوآدرسه، آدرس DNS اصلی نیز باید روی همان ورودی تنظیم شده باشد.', previous: $error);
            }
            if ($error->getMessage() === 'secondary_dns_address_not_assigned') {
                throw new \DomainException('آدرس DNS دوم روی سرور پاسخ‌دهندهٔ DNS تنظیم نشده است.', previous: $error);
            }
            if (str_starts_with($error->getMessage(), 'Runtime prerequisite (smartdns-host):')) {
                throw new \DomainException($error->getMessage(), previous: $error);
            }
            throw $error;
        }
        if (($result['certificate_state'] ?? null) === 'source_pending') {
            logger()->warning('Smart DNS certificate source awaits retry.', ['instance_id' => $instance->id]);
            return;
        }
        if ($material = $result['certificate'] ?? $material) {
            $instance->recovery_certificate = ['domain' => $instance->doh_host] + $material;
            if ($instance->isDirty('recovery_certificate') && !$recovery) $instance->save();
        }
    }

    private function certificateMaterial(SmartDnsInstance $instance, bool $recovery): ?array
    {
        if (!$instance->doh_host) return null;
        if ($instance->configuration['managed_tunnel'] ?? null) {
            return ManagedServiceCertificate::backup($instance->ingress?->recovery_certificate, $instance->doh_host)
                ?? ManagedServiceCertificate::backup($instance->recovery_certificate, $instance->doh_host)
                ?? throw new \DomainException('گواهی معتبر HTTPS از ورودی ایران دریافت نشد.');
        }
        $settings = $instance->certificate_config;
        if (($settings['mode'] ?? 'existing') === 'existing') return null;
        if (($settings['mode'] ?? null) === 'reuse_smartdns') {
            $source = SmartDnsInstance::find($settings['reuse_source_id'] ?? null);
            return $source?->certificateForOtherIngress($instance->doh_host)
                ?? ManagedServiceCertificate::backup($instance->recovery_certificate, $instance->doh_host)
                ?? throw new \DomainException('گواهی معتبر دامنه در سرویس Smart DNS انتخاب‌شده پیدا نشد.');
        }
        return app(ManagedServiceCertificate::class)->withBackup(
            $instance->server, $instance->owner_id, $instance->doh_host, $settings,
            $instance->recovery_certificate, $recovery
        );
    }

    public function stopHost(SmartDnsInstance $instance): void
    {
        $this->remote->request('smartdns', $instance->server, 'stop', ['owner' => $instance->owner_id,
            'access_issued_at' => (int) (microtime(true) * 1_000_000)]);
    }

    private function accessLease(SmartDnsInstance $instance, bool $withExit = true): array
    {
        $issuedAt = (int) (microtime(true) * 1_000_000);
        $access = [];
        if ($instance->enabled) {
            $managed = !empty($instance->configuration['managed_tunnel']);
            $sharedIp = $managed && $instance->dns_secondary;
            if (!$managed || $instance->dns_secondary) {
                $ip = DB::table($sharedIp ? 'speedbox_smart_dns_ingress_accounts' : 'speedbox_smart_dns_accounts')
                    ->where('instance_id', $sharedIp ? $instance->ingress_instance_id : $instance->id);
                foreach (DB::table('v2_user as u')->leftJoinSub($ip, 'registration', 'u.id', '=', 'registration.user_id')
                    ->leftJoin(SmartDnsNetworkBinding::TABLE.' as binding', 'binding.user_id', '=', 'u.id')
                    ->where('u.service_type', 'smartdns')->where('u.smart_dns_instance_id', $instance->id)
                    ->where('u.banned', 0)->where('u.expired_at', '>', time())
                    ->select('u.id', 'u.token', 'u.expired_at', 'binding.address as network_ip', 'binding.deadline', 'registration.source_ip', 'registration.registration_method', 'registration.verified_at',
                        'registration.proof_expires', 'registration.verified_endpoint', 'registration.grant_generation')->cursor() as $user) {
                    if ($user->deadline > time() || ($user->network_ip && $user->network_ip !== $user->source_ip)) continue;
                    $address = $user->source_ip;
                    if ($sharedIp && (!$address || str_contains($address, ':') !== str_contains($instance->dns_secondary, ':'))) continue;
                    $access[] = ['ip' => $address, 'expires' => (int) $user->expired_at, 'subject' => (int) $user->id,
                        'token_hash' => $address && !$sharedIp && $instance->doh_host ? hash('sha256', $this->token($user, $instance)) : null]
                        + SmartDnsPresence::tag($user->id, $user->token, $user->source_ip, $user->grant_generation)
                        + $this->sensitiveFields($user, $instance);
                }
            }
            $parents = SmartDnsInstance::query()->where('ingress_instance_id', $instance->id)->where('enabled', true)->select('id');
            $ingressIp = DB::table('speedbox_smart_dns_ingress_accounts')->where('instance_id', $instance->id);
            foreach (DB::table('v2_user as u')->leftJoinSub($ingressIp, 'registration', 'u.id', '=', 'registration.user_id')
                ->leftJoin(SmartDnsNetworkBinding::TABLE.' as binding', 'binding.user_id', '=', 'u.id')
                ->where('u.service_type', 'smartdns')->whereIn('u.smart_dns_instance_id', $parents)
                ->where('u.banned', 0)->where('u.expired_at', '>', time())
                ->select('u.id', 'u.token', 'u.expired_at', 'binding.address as network_ip', 'binding.deadline', 'registration.source_ip', 'registration.registration_method', 'registration.verified_at',
                        'registration.proof_expires', 'registration.verified_endpoint', 'registration.grant_generation')->cursor() as $user) {
                if ($user->deadline > time() || ($user->network_ip && $user->network_ip !== $user->source_ip)) continue;
                $access[] = ['ip' => $user->source_ip, 'expires' => (int) $user->expired_at, 'subject' => (int) $user->id,
                    'token_hash' => $user->source_ip && $instance->doh_host ? hash('sha256', $this->token($user, $instance)) : null]
                    + SmartDnsPresence::tag($user->id, $user->token, $user->source_ip, $user->grant_generation)
                    + $this->sensitiveFields($user, $instance);
            }
        }
        $issued = intdiv($issuedAt, 1_000_000);
        $window = filter_var(config('smartdns.ordinary_lease_seconds'), FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 180, 'max_range' => 3600]]);
        $lease = ['access' => $access, 'valid_until' => $issued + 180, 'access_issued_at' => $issuedAt,
            'dns_lease' => ['version' => 1, 'until' => $issued + ($window === false ? 180 : $window)]];
        if ($withExit && $instance->enabled && !empty($instance->configuration['managed_tunnel']) && (SmartDnsGaming::selected($instance->id) || !empty(SmartDnsGaming::qaScope($instance->id)['participants']))
            && ($edge = $instance->ingress) && !empty($edge->configuration['managed_ingress'])) {
            $lease['gaming_exit_grants'] = [];
            foreach ($this->accessLease($edge, false)['access'] as $grant) {
                if (empty($grant['generation']) || !($network = SmartDnsGaming::network($instance->id, $grant['ip']))) continue;
                $lease['gaming_exit_grants'][SmartDnsGaming::actor($instance->id, $grant['subject'])] = [
                    'generation' => $grant['generation'], 'network' => $network, 'expires' => $grant['verified_until']];
            }
        }
        return $lease;
    }

    private function sensitiveFields(object $row, SmartDnsInstance $host): array
    {
        if ($row->registration_method !== 'dns_proof' || !$row->source_ip || !$row->verified_at
            || (int) $row->proof_expires <= time() || $row->verified_endpoint !== $this->endpoint($host)
            || !preg_match('/^[a-f0-9]{32}$/D', $row->grant_generation ?? '')) return [];
        return ['generation' => $row->grant_generation, 'verified_until' => min((int) $row->expired_at, (int) $row->proof_expires)];
    }

    public function diagnosticSelector(SmartDnsInstance $host, int $subject, string $transport): ?string
    {
        $grants = $this->accessLease($host)['access'];
        foreach ($grants as $grant) {
            if ($grant['subject'] !== $subject || empty($grant['generation'])) continue;

            $address = $grant['ip'];
            if (!$address) return null;
            $packed = inet_pton($address);
            foreach ($grants as $other) {
                if ($other['subject'] !== $subject && $other['ip'] && inet_pton($other['ip']) === $packed) return null;
            }
            $identifier = $transport === 'doh' ? $grant['token_hash'] : hash('sha256', $packed);
            return $identifier ? hash('sha256', $identifier.'|'.$grant['generation']) : null;
        }
        return null;
    }

    public function proxyGrant(SmartDnsInstance $host, int $subject): ?array
    {
        $grants = $this->accessLease($host)['access'];
        foreach ($grants as $grant) {
            if ($grant['subject'] !== $subject || empty($grant['generation']) || !SmartDnsProxyPilot::publicV4($grant['ip'])) continue;
            foreach ($grants as $other) {
                if ($other['subject'] !== $subject && $other['ip'] === $grant['ip']) return null;
            }
            return $grant;
        }
        return null;
    }

    private function policy(SmartDnsInstance $instance, ?SmartDnsInstance $relayParent = null): array
    {
        $policy = ['owner' => $instance->owner_id, 'doh_host' => $instance->doh_host, 'doh_port' => $instance->doh_port,
            'registration_key' => $this->registrationKey($instance->id),
            'config' => array_intersect_key($instance->configuration, array_flip(['upstream', 'upstream_port'])) + ['domains' => []]]
            + $this->accessLease($instance);
        if ($instance->enabled && $instance->ingress_instance_id && !empty($instance->configuration['relay_address'])) {
            $policy['relay_token_hash'] = hash('sha256', $this->relayToken($instance));
            if ($pilot = $instance->configuration['pilot'] ?? null) {
                $policy['pilot'] = ['route' => 'origin', 'ecs' => $pilot['ecs']];
            }
        }
        $parent = $relayParent ?? SmartDnsInstance::where('ingress_instance_id', $instance->id)->first();
        $addresses = $this->ingressAddresses($instance, $parent);
        $policy['profile_doh_443'] = $instance->enabled && $instance->doh_host && $addresses
            && !$this->usesIngressEndpoint($instance);
        if ($policy['profile_doh_443'] && !app(SmartDnsProxyPilot::class)->entryPort($instance)) {
            $policy['profile_port_reserved'] = true;
        }
        if ($addresses) $policy['primary_dns_address'] = $addresses[0];
        if (isset($addresses[1])) $policy['secondary_dns_address'] = $addresses[1];
        if ($instance->enabled && $parent && !empty($parent->configuration['relay_address'])) {
            $policy['relay_upstream'] = [
                'address' => $parent->configuration['relay_address'],
                'port' => (int) ($parent->configuration['relay_port'] ?? $parent->doh_port),
                'hostname' => $parent->doh_host,
                'token' => $this->relayToken($parent),
            ];
            if ($pilot = $parent->configuration['pilot'] ?? null) {
                $policy['pilot'] = ['route' => $this->localPilot($parent) ? 'local' : 'relay', 'ecs' => $pilot['ecs']];
            }
        }
        if ($this->automatic($instance)) {
            $policy['resolver'] = config('smartdns.resolver') + [
                'site' => ($instance->configuration['managed_ingress'] ?? false)
                    ? 'iran' : ($instance->ingress_instance_id ? 'foreign' : 'local'),
            ];
            $scope = ($instance->configuration['managed_ingress'] ?? false) ? $parent?->id : $instance->id;
            $managedGaming = $scope && SmartDnsGaming::selected((int) $scope);
            if ($scope && ($bank = app(SmartDnsRuleBank::class)->runtime((int) $scope, $managedGaming))) {
                $policy['resolver']['rules_revision'] = $bank['revision'];
                $policy['resolver']['evidence'] = array_slice(array_merge($bank['evidence'], $policy['resolver']['evidence']), 0, 128);
            }
            if ($scope && (config('smartdns.allow_proxy_pilot') || $managedGaming)) {
                $policy['proxy_listener'] = true;
                $visibleService = ($instance->configuration['managed_ingress'] ?? false) ? $parent : $instance;
                if (!$managedGaming && SmartDnsGaming::qaOnly((int) $scope)) {
                    $policy['qa_only'] = true;
                    $qa = SmartDnsGaming::qaScope((int) $scope);
                    if ($qa) $policy['qa_guard'] = array_intersect_key($qa, array_flip(['domain', 'targets', 'until']));
                    if (!empty($qa['participants']) && $visibleService) {
                        $policy['qa_target'] = $policy['qa_guard'];
                        foreach ($qa['participants'] as $subject => $part) {
                            $policy['qa_target']['actors'][SmartDnsGaming::actor((int) $scope, (int) $subject)] = $part['generation'];
                        }
                        if ($qaPlan = app(SmartDnsGaming::class)->runtime($visibleService, $instance)) $policy['gaming_proxy'] = $qaPlan;
                    }
                }
                if ($managedGaming) {
                    $policy['gaming_service'] = true;
                    try {
                        $gaming = app(SmartDnsGaming::class);
                        $decisions = $gaming->decisions((int) $scope);
                        $policy['resolver'] = $gaming->resolverPolicy($instance, (int) $scope, $policy['resolver'], $decisions);
                        if ($visibleService && ($gamingPolicy = $gaming->runtime($visibleService, $instance, $decisions))) $policy['gaming_proxy'] = $gamingPolicy;
                    } catch (Throwable $error) {
                        $policy['resolver']['evidence'] = [];
                        logger()->warning('Smart DNS gaming policy is temporarily unavailable.', ['service_id' => $scope, 'error_type' => get_class($error)]);
                    }
                }
                try {
                    if ($visibleService && ($proxy = app(SmartDnsProxyPilot::class)->runtime($visibleService, $instance))) $policy['tls_proxy'] = $proxy;
                } catch (Throwable $error) {
                    logger()->warning('Smart DNS experimental TLS policy is temporarily unavailable.', ['service_id' => $scope, 'error_type' => get_class($error)]);
                }
                if ($managedGaming) {
                    try {
                        $names = array_merge(array_column($policy['resolver']['evidence'], 'suffix'),
                            array_column($policy['gaming_proxy']['rules'] ?? [], 'domain'));
                        if (isset($policy['tls_proxy']['domain'])) $names[] = $policy['tls_proxy']['domain'];
                        if ($verified = app(SmartDnsKnowledge::class)->declarations($names)) $policy['gaming_verified'] = $verified;
                    } catch (Throwable $error) {
                        unset($policy['gaming_proxy'], $policy['tls_proxy']);
                        $policy['resolver']['evidence'] = [];
                        logger()->warning('Smart DNS gaming ownership is temporarily unavailable.', ['service_id' => $scope, 'error_type' => get_class($error)]);
                    }
                }
            }
        }
        return $policy;
    }

    private function relayToken(SmartDnsInstance $origin): string
    {
        return hash_hmac('sha256', 'smartdns-relay-v1:'.$origin->owner_id.':'.$origin->ingress_instance_id,
            (string) config('app.key'));
    }
}
