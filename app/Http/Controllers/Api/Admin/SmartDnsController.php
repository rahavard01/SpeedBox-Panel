<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\SyncSmartDns;
use App\Services\ManagedVpnTransfer;
use App\Models\{ManagedServer, SmartDnsInstance, VpnOperation};
use App\Services\{ManagedServiceCertificate, SmartDnsService, SmartDnsTunnel, VpnServiceRetirement};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class SmartDnsController extends Controller
{
    public function index()
    {
        $instances = SmartDnsInstance::with(['server:id,name', 'ingress'])
            ->whereNull('configuration->managed_ingress')->withCount('accounts')->orderBy('name')->get();
        return response()->json(['data' => VpnOperation::attachLatest('smartdns', $instances)])->header('Cache-Control', 'no-store');
    }

    public function serverAddress(ManagedServer $server)
    {
        return response()->json(['address' => $this->serverDnsAddress($server)])
            ->header('Cache-Control', 'no-store');
    }

    public function operations(Request $request, int $instance)
    {
        return response()->json(['data' => VpnOperation::history('smartdns', $instance, SmartDnsInstance::find($instance), $request->boolean('latest'))])
            ->header('Cache-Control', 'no-store');
    }

    public function save(Request $request, SmartDnsService $service, ?int $instance = null)
    {
        $domain = 'regex:/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/iD';
        $data = $request->validate([
            'name' => 'required|string|max:100',
            'managed_server_id' => 'required|integer|exists:speedbox_managed_servers,id',
            'offline_recovery' => 'sometimes|boolean',
            'ingress_instance_id' => 'sometimes|nullable|integer|exists:speedbox_smart_dns_instances,id',
            'ingress_server_id' => 'sometimes|nullable|integer|different:managed_server_id|exists:speedbox_managed_servers,id',
            'ingress_address' => 'nullable|ip', 'ingress_dns_secondary' => 'sometimes|nullable|ip',
            'dns_primary' => 'nullable|ip', 'dns_secondary' => 'nullable|ip',
            'doh_host' => ['nullable', 'string', 'max:253', $domain],
            'doh_port' => 'nullable|integer|between:1,65535|not_in:53',
            'configuration' => 'nullable|array:upstream,upstream_port,domains,relay_address,relay_port,pilot',
            'configuration.upstream' => 'nullable|ip', 'configuration.upstream_port' => 'nullable|integer|between:1,65535',
            'configuration.relay_address' => 'nullable|ip',
            'configuration.relay_port' => 'nullable|integer|between:1,65535|not_in:53',
            'configuration.pilot' => 'nullable|array:resolve_from,ecs|required_array_keys:resolve_from,ecs',
            'configuration.pilot.resolve_from' => 'required_with:configuration.pilot|in:iran,foreign',
            'configuration.pilot.ecs' => 'required_with:configuration.pilot|boolean',
        ]);
        unset($data['offline_recovery']);
        $data['doh_host'] = isset($data['doh_host']) ? strtolower($data['doh_host']) : null;
        $data['doh_port'] = (int) ($data['doh_port'] ?? 443);
        $server = ManagedServer::findOrFail($data['managed_server_id']);
        $data['dns_primary'] = isset($data['dns_primary']) ? $this->publicIp($data['dns_primary'], 'dns_primary')
            : $this->serverDnsAddress($server, empty($data['ingress_server_id']) && empty($data['ingress_instance_id']) ? ($data['dns_secondary'] ?? null) : null);
        $data['dns_secondary'] = isset($data['dns_secondary']) ? $this->publicIp($data['dns_secondary'], 'dns_secondary') : null;
        if (isset($data['ingress_dns_secondary'])) {
            $data['ingress_dns_secondary'] = $this->publicIp($data['ingress_dns_secondary'], 'ingress_dns_secondary');
        }
        abort_if(empty($data['ingress_server_id']) && $data['dns_primary'] === $data['dns_secondary'], 422, 'نشانی پشتیبان باید متفاوت باشد.');
        if (!empty($data['ingress_server_id'])) {
            return $this->saveTunneled($request, $data, $instance, $service);
        }
        abort_if(!empty($data['configuration']['pilot']), 422, 'پایلوت PlayStation به ورودی تونلی مدیریت‌شده نیاز دارد.');
        $hasIngressAlias = array_key_exists('ingress_dns_secondary', $data);
        $ingressAlias = $data['ingress_dns_secondary'] ?? null;
        unset($data['ingress_server_id'], $data['ingress_address'], $data['ingress_dns_secondary']);
        $saved = DB::transaction(function () use ($instance, $data, $service, $request, $hasIngressAlias, $ingressAlias) {
            $entry = $instance ? SmartDnsInstance::whereKey($instance)->lockForUpdate()->firstOrFail() : new SmartDnsInstance();
            if ($instance) {
                $this->assertIdle($entry);
                abort_if(isset($entry->configuration['managed_tunnel']) &&
                    (!array_key_exists('ingress_instance_id', $data) || $data['ingress_instance_id'] !== null),
                    422, 'برای تغییر به حالت مستقیم، ورودی تونلی را غیرفعال کنید.');
            } else {
                $host = ManagedServer::whereKey($data['managed_server_id'])->lockForUpdate()->firstOrFail();
                abort_if($host->status === 'removing', 422, 'سرور در حال حذف است.');
                abort_if(SmartDnsInstance::where('managed_server_id', $host->id)->exists(), 422, 'سرویس Smart DNS دیگری روی این سرور تعریف شده است.');
                $entry->owner_id = (string) Str::uuid();
                $entry->enabled = true;
            }
            $source = clone $entry;
            $ingressId = array_key_exists('ingress_instance_id', $data) ? $data['ingress_instance_id'] : $entry->ingress_instance_id;
            $ingress = $ingressId ? SmartDnsInstance::whereKey($ingressId)->lockForUpdate()->firstOrFail() : null;
            $parent = $entry->id ? SmartDnsInstance::where('ingress_instance_id', $entry->id)->first() : null;
            $config = $this->resolverConfiguration($data, $entry);
            abort_if($config['upstream'] === null && ($ingress || $parent), 422,
                'برای انتخاب خودکار روی این مسیر قدیمی، ورودی ایران را در حالت تونلی مدیریت‌شده تعریف کنید.');
            $config += array_intersect_key($entry->configuration ?? [], ['retiring_ingresses' => true, 'retiring_tunnels' => true, 'retiring_hosts' => true]);
            $previousRoute = $source->configuration['managed_tunnel'] ?? null;
            if ($previousRoute) {
                $config['retiring_ingresses'][] = ['ingress_id' => $source->ingress_instance_id, 'route' => $previousRoute];
                if ($source->doh_host === $data['doh_host']) {
                    $entry->certificate_config = $source->ingress?->certificate_config;
                }
            }
            if ($ingress) {
                $config += array_intersect_key($entry->configuration ?? [], array_flip(['relay_address', 'relay_port']));
            }
            $relay = !empty($config['relay_address']);
            abort_if($relay && !$ingress, 422, 'برای بالادست تونلی یک ورودی مدیریت‌شده انتخاب کنید.');
            abort_if($parent && (!$data['doh_host'] || $data['dns_primary'] === $parent->dns_primary
                || ($data['doh_host'] === $parent->doh_host && empty($parent->configuration['relay_address']))),
                422, 'تنظیمات ورودی دوم با سرویس اصلی سازگار نیست.');
            if ($ingress) {
                abort_if(($ingress->configuration['managed_ingress'] ?? false) || $ingress->id === $entry->id || $ingress->ingress_instance_id
                    || (int) $ingress->managed_server_id === (int) $data['managed_server_id']
                    || !$ingress->doh_host || !$data['doh_host'] || (!$relay && $ingress->doh_host === $data['doh_host'])
                    || $ingress->dns_primary === $data['dns_primary']
                    || SmartDnsInstance::where('ingress_instance_id', $ingress->id)->where('id', '!=', $entry->id ?? 0)->exists()
                    || $parent, 422, 'ورودی دوم باید سرویس Smart DNS مستقل روی سرور و نشانی دیگری باشد.');
            }
            if ($relay) {
                $config['relay_address'] = $this->unicastAddress($config['relay_address']);
                $config['relay_port'] = isset($config['relay_port']) ? (int) $config['relay_port'] : null;
                abort_if($config['relay_address'] === $ingress->dns_primary
                    && ($config['relay_port'] ?? $data['doh_port']) === (int) $ingress->doh_port,
                    422, 'مقصد تونل باید به سرور خروجی برسد.');
            } else {
                unset($config['relay_address'], $config['relay_port']);
            }
            if ($ingress && $relay && $ingress->doh_host === $data['doh_host']) {
                $alias = $hasIngressAlias ? $ingressAlias : ($entry->configuration['ingress_dns_secondary'] ?? null);
                $this->validateAlias($alias, $ingress->dns_primary, [$data['dns_primary'], $config['upstream']], 'ingress_dns_secondary');
                if ($alias) $config['ingress_dns_secondary'] = $alias;
                if ($hasIngressAlias) $data['dns_secondary'] = null;
            } elseif (!$ingress && $data['dns_secondary']) {
                $this->validateAlias($data['dns_secondary'], $data['dns_primary'], [$config['upstream']], 'dns_secondary');
                $config['secondary_dns_address'] = $data['dns_secondary'];
            }
            $data['configuration'] = $config;
            if ($entry->id && $entry->ingress_instance_id !== $ingress?->id) {
                abort_if(!$previousRoute && (int) $entry->managed_server_id !== (int) $data['managed_server_id'], 422,
                    'تغییر ورودی دوم را جدا از انتقال سرور ذخیره کنید.');
                $users = DB::table('v2_user')->where('smart_dns_instance_id', $entry->id)->select('id');
                if (!$previousRoute) DB::table('speedbox_smart_dns_ingress_accounts')->whereIn('user_id', $users)->delete();
            }
            if ($data['doh_host'] && $request->has('certificate')) {
                $entry->certificate_config = $this->certificateSettings($request, $entry, $data['doh_host'], $data['doh_port']);
            }
            $data['configuration']['domains'] = [];
            if ($instance && (int) $source->managed_server_id !== (int) $data['managed_server_id']) {
                abort_if($relay, 422, 'برای انتقال این مسیر قدیمی، ورودی ایران را در فرم تونلی دوباره تعریف کنید.');
                $data['certificate_config'] = $entry->certificate_config;
                app(ManagedVpnTransfer::class)->enqueue('smartdns', $source, $data, false);
                return $source;
            }
            $entry->fill($data)->save();
            \App\Services\SmartDnsGaming::initialize($entry);
            if ($entry->enabled || $previousRoute) $service->queue($entry, $instance ? 'sync' : 'install', $previousRoute ? $source : null);
            if (!$previousRoute && $source->ingress_instance_id && $source->ingress_instance_id !== $entry->ingress_instance_id) {
                SyncSmartDns::dispatch($source->ingress_instance_id)->afterCommit();
            }
            return $entry;
        }, 3);
        return response()->json(['data' => $saved], VpnOperation::transferPending('smartdns', $saved->id) ? 202 : ($instance ? 200 : 201));
    }

    private function saveTunneled(Request $request, array $data, ?int $id, SmartDnsService $service)
    {
        abort_unless($data['doh_host'], 422, 'دامنه HTTPS برای ثبت IP و عبور DNS از تونل لازم است.');
        abort_if(!empty($data['ingress_instance_id']) || !empty($data['configuration']['relay_address'])
            || !empty($data['configuration']['relay_port']), 422, 'پنل مقصد داخلی تونل را تعیین می‌کند.');
        $iranId = (int) $data['ingress_server_id'];
        $foreignId = (int) $data['managed_server_id'];
        $saved = DB::transaction(function () use ($request, $data, $id, $service, $iranId, $foreignId) {
            $hosts = ManagedServer::whereIn('id', [$iranId, $foreignId])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $iran = $hosts->get($iranId);
            $foreign = $hosts->get($foreignId);
            abort_unless($iran && $foreign && $iran->status !== 'removing' && $foreign->status !== 'removing'
                && $iran->host !== $foreign->host && (!$iran->machine_id || $iran->machine_id !== $foreign->machine_id),
                422, 'دو سرور فعال و متفاوت برای ایران و خارج انتخاب کنید.');
            $address = isset($data['ingress_address']) ? $this->publicIp($data['ingress_address'], 'ingress_address')
                : $this->publicEndpoint($iran->host, 'ingress_address', 'آدرس عمومی DNS سرور ایران را وارد کنید.', $data['ingress_dns_secondary'] ?? null);
            abort_if($address === $data['dns_primary'], 422, 'آدرس DNS ایران باید با آدرس خروجی متفاوت باشد.');

            $entry = $id ? SmartDnsInstance::whereKey($id)->lockForUpdate()->firstOrFail()
                : new SmartDnsInstance(['owner_id' => (string) Str::uuid(), 'enabled' => true]);
            if ($id) {
                $this->assertIdle($entry);
                abort_if(SmartDnsInstance::where('ingress_instance_id', $id)->exists(), 422,
                    'این ورودی از سرویس Smart DNS اصلی مدیریت می‌شود.');
            } else {
                abort_if(SmartDnsInstance::where('managed_server_id', $foreignId)->exists(), 422,
                    'روی سرور خارج از قبل سرویس Smart DNS تعریف شده است.');
            }
            $previous = clone $entry;
            $route = $entry->configuration['managed_tunnel'] ?? null;
            $previousIngress = $entry->ingress;
            $sameIngress = $previousIngress && (int) $previousIngress->managed_server_id === $iranId;
            $data['configuration'] = $this->resolverConfiguration($data, $entry);
            abort_if($data['configuration']['upstream'] !== null && $address === $data['configuration']['upstream'], 422,
                'آدرس DNS ایران باید با آدرس DNS بالادست متفاوت باشد.');
            $hasIngressAlias = array_key_exists('ingress_dns_secondary', $data);
            $alias = $hasIngressAlias ? $data['ingress_dns_secondary'] : ($sameIngress ? ($entry->configuration['ingress_dns_secondary'] ?? null) : null);
            $this->validateAlias($alias, $address, [$data['dns_primary'], $data['configuration']['upstream']], 'ingress_dns_secondary');
            $backupIp = $hasIngressAlias ? null : $data['dns_secondary'];
            abort_if($backupIp && $backupIp !== $data['dns_primary'], 422,
                'آدرس پشتیبان خروجی باید IP عمومی سرور خروجی باشد.');
            $pilot = array_key_exists('pilot', $data['configuration'])
                ? $data['configuration']['pilot'] : ($entry->configuration['pilot'] ?? null);
            if ($data['configuration']['upstream'] === null) {
                abort_if(!empty($data['configuration']['pilot']), 422, 'برای تنظیم آزمایشی ECS یا مسیر، یک بالادست مشخص وارد کنید.');
                abort_if($backupIp, 422, 'در انتخاب خودکار، DNS دوم باید روی ورودی ایران باشد.');
                $pilot = null;
            }
            abort_if($pilot && $backupIp, 422, 'برای پایلوت، DNS دوم باید روی ورودی ایران باشد.');
            $resolver = array_intersect_key($data['configuration'], array_flip(['upstream', 'upstream_port'])) + ['domains' => []];
            $pilotConfig = $pilot ? ['pilot' => ['resolve_from' => $pilot['resolve_from'], 'ecs' => (bool) $pilot['ecs']]] : [];
            $moving = $id && (int) $entry->managed_server_id !== $foreignId;
            if ($moving) {
                abort_unless($route && $sameIngress && $previousIngress->dns_primary === $address
                    && $entry->doh_host === $data['doh_host'] && (int) $entry->doh_port === $data['doh_port'],
                    422, 'هنگام انتقال خروجی، ورودی ایران و تنظیمات DoH فعلی را نگه دارید.');
                abort_if(SmartDnsInstance::where('managed_server_id', $foreignId)->exists(), 422,
                    'روی سرور مقصد از قبل سرویس Smart DNS تعریف شده است.');
                $newRoute = app(SmartDnsTunnel::class)->provision($iran, $foreign, $address, $data['doh_port'], $data['name']);
                $config = $entry->configuration;
                unset($config['backup_doh_host'], $config['ingress_dns_secondary'], $config['pilot']);
                if ($alias) $config['ingress_dns_secondary'] = $alias;
                $config['relay_address'] = '127.0.0.1';
                $config['relay_port'] = $newRoute['port'];
                $config['managed_tunnel'] = $newRoute;
                $config['retiring_tunnels'][] = $route;
                $config['upstream'] = $data['configuration']['upstream'];
                $config['upstream_port'] = $data['configuration']['upstream_port'];
                app(ManagedVpnTransfer::class)->enqueue('smartdns', $entry, [
                    'name' => $data['name'], 'managed_server_id' => $foreignId, 'dns_primary' => $data['dns_primary'],
                    'dns_secondary' => $backupIp, 'configuration' => $config + $pilotConfig,
                ], false);
                return $entry->load('ingress');
            }
            $ingress = $sameIngress && $route ? $previousIngress : null;
            $retiring = $entry->configuration['retiring_ingresses'] ?? [];
            if ($ingress) {
                abort_if((int) $entry->doh_port !== $data['doh_port'], 422,
                    'برای تغییر پورت، ابتدا سرویس را در حالت مستقیم ذخیره کنید.');
            } else {
                abort_if(SmartDnsInstance::where('managed_server_id', $iranId)->exists(), 422,
                    'روی سرور ایران از قبل Smart DNS تعریف شده است یا ورودی قبلی در حال جمع‌آوری است.');
                $ingress = new SmartDnsInstance(['owner_id' => (string) Str::uuid(), 'managed_server_id' => $iranId]);
                if ($route && $previousIngress) {
                    $retiring[] = ['ingress_id' => $previousIngress->id, 'route' => $route];
                }
                $certificateSource = $route ? $previousIngress : $entry;
                if ($certificateSource?->doh_host === $data['doh_host']) {
                    $ingress->certificate_config = $certificateSource->certificate_config;
                    if ($certificateSource->recovery_certificate) {
                        $ingress->recovery_certificate = $certificateSource->recovery_certificate;
                    }
                }
            }

            $endpoint = ['doh_host' => $data['doh_host'], 'doh_port' => $data['doh_port']];
            if ($request->has('certificate')) {
                $ingress->certificate_config = $this->certificateSettings($request, $ingress, $data['doh_host'], $data['doh_port']);
            }
            if (!$route && ($backup = $entry->certificateForOtherIngress($data['doh_host']))) {
                $ingress->recovery_certificate = ['domain' => $data['doh_host']] + $backup;
            }
            $tunnel = app(SmartDnsTunnel::class);
            if (!$route || !$sameIngress) {
                $route = $tunnel->provision($iran, $foreign, $address, $data['doh_port'], $data['name']);
            }
            $ingress->fill($endpoint + [
                'name' => mb_substr($data['name'].' · ایران', 0, 100), 'dns_primary' => $address,
                'enabled' => $entry->enabled, 'configuration' => $resolver + ['managed_ingress' => true],
            ])->save();
            $entry->fill($endpoint + [
                'name' => $data['name'], 'managed_server_id' => $foreignId, 'dns_primary' => $data['dns_primary'],
                'dns_secondary' => $backupIp, 'ingress_instance_id' => $ingress->id, 'certificate_config' => null,
                'configuration' => $resolver + $pilotConfig
                    + ['relay_address' => '127.0.0.1', 'relay_port' => $route['port'], 'managed_tunnel' => $route]
                    + ($alias ? ['ingress_dns_secondary' => $alias] : [])
                    + ($retiring ? ['retiring_ingresses' => $retiring] : [])
                    + array_intersect_key($entry->configuration ?? [], ['retiring_tunnels' => true, 'retiring_hosts' => true]),
            ])->save();
            \App\Services\SmartDnsGaming::initialize($entry);
            if ($entry->enabled || $retiring) {
                if ($id && $entry->enabled) $tunnel->retry($entry);
                $service->queue($entry, $id ? 'sync' : 'install', $id && !$sameIngress ? $previous : null);
            }
            if ($previousIngress && !$sameIngress && empty($previous->configuration['managed_tunnel'])) {
                SyncSmartDns::dispatch($previousIngress->id)->afterCommit();
            }
            return $entry->load('ingress');
        }, 3);
        return response()->json(['data' => $saved], VpnOperation::transferPending('smartdns', $saved->id) ? 202 : ($id ? 200 : 201));
    }

    public function action(Request $request, int $instance, SmartDnsService $service)
    {
        $action = $request->validate(['action' => 'required|in:enable,disable,sync'])['action'];
        DB::transaction(function () use ($action, $instance, $service) {
            $entry = SmartDnsInstance::whereKey($instance)->lockForUpdate()->firstOrFail();
            $this->assertIdle($entry);
            if ($action !== 'sync') $entry->update(['enabled' => $action === 'enable']);
            $service->queue($entry, $action);
        }, 3);
        return response()->json(['message' => 'عملیات در صف قرار گرفت.'], 202);
    }

    public function destroy(int $instance, SmartDnsService $service, VpnServiceRetirement $retirement)
    {
        DB::transaction(function () use ($instance, $service, $retirement) {
            $entry = SmartDnsInstance::whereKey($instance)->lockForUpdate()->firstOrFail();
            $this->assertIdle($entry);
            $retirement->assertDeletable('smartdns', $entry->id);
            abort_if(($entry->ingress_instance_id && empty($entry->configuration['managed_tunnel'])) || SmartDnsInstance::where('ingress_instance_id', $entry->id)->exists(),
                409, 'ابتدا اتصال ورودی دوم را بردارید.');
            $entry->update(['enabled' => false]);
            $service->queue($entry, 'delete');
        }, 3);
        return response()->json(['message' => 'حذف Smart DNS در صف قرار گرفت.'], 202);
    }

    private function assertIdle(SmartDnsInstance $instance): void
    {
        abort_if(($instance->configuration['managed_ingress'] ?? false), 422, 'این ورودی از سرویس Smart DNS اصلی مدیریت می‌شود.');
        abort_if(VpnOperation::pending('smartdns', $instance->id), 409, 'عملیات قبلی Smart DNS در حال اجراست.');
    }

    private function certificateSettings(Request $request, SmartDnsInstance $instance, string $domain, int $port): ?array
    {
        abort_if($request->input('certificate.mode') === 'reuse_smartdns', 422,
            'یکی از روش‌های DNS، HTTP یا بارگذاری گواهی را انتخاب کنید.');
        return ManagedServiceCertificate::settings($request, $domain, $instance->certificate_config, $port);
    }

    private function resolverConfiguration(array $data, SmartDnsInstance $entry): array
    {
        $config = $data['configuration'] ?? [];
        $old = $entry->configuration ?? [];
        $input = array_key_exists('upstream', $config) ? $config['upstream'] : ($old['upstream'] ?? null);
        $address = $input === null || $input === '' ? null : $this->unicastAddress($input);
        $port = array_key_exists('upstream_port', $config) ? ($config['upstream_port'] ?? 53)
            : ($address === ($old['upstream'] ?? null) ? ($old['upstream_port'] ?? 53) : 53);
        if ($address === null) {
            $previouslyAutomatic = array_key_exists('upstream', $old) && $old['upstream'] === null;
            if (!$previouslyAutomatic && !config('smartdns.allow_automatic')) {
                throw ValidationException::withMessages(['configuration.upstream' =>
                    'انتخاب خودکار بالادست هنوز برای این پنل فعال نشده است. آدرس بالادست را وارد کنید.']);
            }
            if ((int) $port !== 53) {
                throw ValidationException::withMessages(['configuration.upstream_port' =>
                    'در انتخاب خودکار، پورت بالادست را خالی بگذارید یا ۵۳ وارد کنید.']);
            }
        } elseif (in_array($address, [$data['dns_primary'], $data['dns_secondary']], true)) {
            throw ValidationException::withMessages(['configuration.upstream' => 'DNS بالادست باید نشانی مستقلی داشته باشد.']);
        }
        $config['upstream'] = $address;
        $config['upstream_port'] = (int) $port;
        return $config;
    }

    private function validateAlias(?string $alias, string $main, array $excluded, string $field): void
    {
        if (!$alias) return;
        if ($alias === $main || in_array($alias, $excluded, true)) {
            throw ValidationException::withMessages([$field => 'آدرس DNS دوم باید یک IP متفاوت روی همان سرور DNS باشد.']);
        }
        if (str_contains($alias, ':') !== str_contains($main, ':')) {
            throw ValidationException::withMessages([$field => 'نوع IP آدرس DNS دوم باید با DNS اصلی یکسان باشد.']);
        }
    }

    private function publicIp(string $ip, string $field): string
    {
        return SmartDnsService::publicIp($ip) ?? throw ValidationException::withMessages([$field => 'نشانی IP عمومی معتبر لازم است.']);
    }

    private function unicastAddress(string $address): string
    {
        $packed = inet_pton($address);
        $first = ord($packed[0]);
        $invalid = strlen($packed) === 4
            ? $first >= 224 && $first <= 239
            : $first === 255 || substr($packed, 0, 12) === str_repeat("\0", 10)."\xff\xff";
        abort_if($invalid || trim($packed, "\0") === '', 422, 'آدرس بالادست باید یک نشانی معتبر یونیکست باشد.');
        return inet_ntop($packed);
    }

    private function serverDnsAddress(ManagedServer $server, ?string $alias = null): string
    {
        return $this->publicEndpoint($server->host, 'dns_primary',
            'آدرس عمومی سرور پیدا نشد. «آدرس DNS برای دستگاه کاربر» را وارد کنید.', $alias);
    }

    private function publicEndpoint(string $host, string $field, string $message, ?string $alias = null): string
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $addresses = [$host];
        } else {
            $addresses = gethostbynamel($host) ?: [];
        }
        return $this->primaryFromRecords($addresses, $alias) ?? throw ValidationException::withMessages([$field => $message]);
    }

    private function primaryFromRecords(array $records, ?string $alias): ?string
    {
        $addresses = array_unique(array_map([SmartDnsService::class, 'publicIp'], $records));
        if (count($addresses) === 2 && $alias && in_array($alias, $addresses, true)) {
            $addresses = array_values(array_diff($addresses, [$alias]));
        }
        return count($addresses) === 1 ? reset($addresses) : null;
    }
}
