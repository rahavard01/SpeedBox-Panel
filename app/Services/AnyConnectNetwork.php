<?php

namespace App\Services;

use App\Models\{AnyConnectInstance, OpenVpnNode, WireGuardInstance};

final class AnyConnectNetwork
{
    /** Allocate while holding the managed-server rows for both sides. */
    public function allocate(array $settings, ?int $except = null): array
    {
        $exit = (int) $settings['managed_server_id'];
        $entry = (int) ($settings['ingress_server_id'] ?? 0);
        $hosts = $entry ? [$exit, $entry] : [$exit];
        $ports = [];
        foreach ([AnyConnectInstance::class, WireGuardInstance::class] as $model) {
            foreach ($model::where(fn ($q) => $q->whereIn('managed_server_id', $hosts)
                ->orWhereIn('ingress_server_id', $hosts))
                ->when($except && $model === AnyConnectInstance::class, fn ($query) => $query->whereKeyNot($except))->get() as $row) {
                $foreign = (int) $row->managed_server_id;
                $iran = (int) $row->ingress_server_id;
                $ports[$foreign][] = (int) $row->listen_port;
                if ($iran) {
                    $port = (int) ($row->link_port ?? $row->tunnel_port);
                    $ports[$foreign][] = $port;
                    $ports[$iran][] = $port;
                    $ports[$iran][] = (int) $row->endpoint_port;
                }
            }
        }

        if (\Illuminate\Support\Facades\Schema::hasTable('speedbox_openvpn_nodes')) {
            $nodes = OpenVpnNode::with('instance:id,port')->where(fn ($q) => $q->whereIn('managed_server_id', $hosts)
                ->orWhereIn('ingress_server_id', $hosts))->get();
            foreach ($nodes as $node) {
                foreach (array_filter([$node->managed_server_id, $node->ingress_server_id]) as $host) {
                    $ports[$host][] = (int) $node->instance?->port;
                    $ports[$host][] = (int) $node->link_port;
                }
            }
        }
        abort_if(in_array((int) $settings['listen_port'], $ports[$exit] ?? [], true), 422, 'پورت خروجی روی سرور رزرو شده است.');
        abort_if($entry && in_array((int) $settings['endpoint_port'], $ports[$entry] ?? [], true), 422, 'پورت ورودی روی سرور رزرو شده است.');

        $exitNetworks = WireGuardNetworks::used([$exit], exceptAnyConnect: $except);
        $network = $settings['network'] ?? null;
        if ($network !== null) {
            abort_unless(self::privateNetwork($network, 20) || self::privateNetwork($network, 24), 422,
                'شبکهٔ داخلی باید یک شبکهٔ خصوصی IPv4 با پیشوند /20 یا /24 باشد.');
            abort_unless(WireGuardNetworks::available($network, $exitNetworks), 422, 'شبکهٔ داخلی با یکی از شبکه‌های رزروشدهٔ سرور خروجی تداخل دارد.');
        } else {
            $network = self::clientNetwork($exitNetworks);
        }
        $settings['network'] = $network;
        $settings['link_network'] = null;
        if ($entry) {
            $settings['link_network'] = self::linkNetwork([
                ...WireGuardNetworks::used($hosts, exceptAnyConnect: $except), $network,
            ]);
            $occupied = [...($ports[$exit] ?? []), ...($ports[$entry] ?? []), (int) $settings['listen_port'], (int) $settings['endpoint_port']];
            $port = isset($settings['link_port']) ? (int) $settings['link_port'] : null;
            if ($port === null) {
                for ($candidate = 51821; $candidate < 52000; $candidate++) {
                    if (!in_array($candidate, $occupied, true)) {
                        $port = $candidate;
                        break;
                    }
                }
                abort_if($port === null, 422, 'پورت ارتباط دو سرور آزاد یافت نشد. پورت دلخواه وارد کنید.');
            }
            abort_if(in_array($port, $occupied, true), 422, 'پورت ارتباط دو سرور اشغال است یا با پورت اتصال کاربران یکسان است.');
            $settings['link_port'] = $port;
        } else {
            $settings['link_port'] = null;
        }
        return $settings;
    }

    public static function checkTarget(AnyConnectInstance $target): void
    {
        $hosts = [(int) $target->managed_server_id];
        $used = WireGuardNetworks::used($hosts, exceptAnyConnect: $target->id);
        abort_unless(WireGuardNetworks::available($target->network, $used), 422, 'شبکهٔ داخلی روی سرور جدید رزرو شده است.');
        if ($target->ingress_server_id) {
            $hosts[] = (int) $target->ingress_server_id;
            $used = WireGuardNetworks::used($hosts, exceptAnyConnect: $target->id);
            $used[] = $target->network;
            abort_unless(WireGuardNetworks::available($target->link_network, $used), 422, 'شبکهٔ تونل روی مسیر جدید رزرو شده است.');
        }
    }

    private static function clientNetwork(array $used): string
    {
        foreach ([90, ...range(126, 141)] as $octet) {
            for ($block = 0; $block < 256; $block += 16) {
                $candidate = "10.$octet.$block.0/20";
                if (WireGuardNetworks::available($candidate, $used)) return $candidate;
            }
        }
        abort(422, 'شبکهٔ آزاد AnyConnect یافت نشد.');
    }

    private static function linkNetwork(array $used): string
    {
        for ($subnet = 1; $subnet <= 254; $subnet++) {
            for ($tail = 0; $tail < 256; $tail += 4) {
                $candidate = "10.251.$subnet.$tail/30";
                if (WireGuardNetworks::available($candidate, $used)) return $candidate;
            }
        }
        abort(422, 'شبکهٔ آزاد تونل AnyConnect یافت نشد.');
    }

    private static function privateNetwork(string $value, int $prefix): bool
    {
        [$address, $bits] = array_pad(explode('/', $value, 2), 2, '');
        $ip = ip2long($address);
        return $bits === (string) $prefix && $ip !== false
            && filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && preg_match('/^(10\.|172\.(1[6-9]|2[0-9]|3[01])\.|192\.168\.)/', $address)
            && ($ip & ((1 << (32 - $prefix)) - 1)) === 0;
    }
}
