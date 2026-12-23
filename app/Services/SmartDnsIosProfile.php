<?php

namespace App\Services;

use DOMDocument;
use DOMElement;
use Ramsey\Uuid\Uuid;

final class SmartDnsIosProfile
{
    public const FILENAME = 'SPEEDBOX.mobileconfig';
    public const TYPE = 'application/x-apple-aspen-config';

    // Only the POST body carries this short-lived, profile-only capability.
    public static function ticket(object $user, string $url, array $addresses, ?int $until = null): string
    {
        $until ??= min(time() + 900, (int) $user->expired_at);
        $id = $user->id.'.'.$until;
        $mac = hash_hmac('sha256', implode('|', ['ios-profile-v2', $id, $user->smart_dns_instance_id, $url, implode(',', $addresses)]), config('app.key'));
        return $id.'.'.$mac;
    }

    public static function content(object $user, array $details): string
    {
        abort_unless(!empty($details['active']) && !empty($details['ios_profile']) && !empty($details['profile_server']) && !empty($details['profile_addresses']), 403);
        $identity = hash_hmac('sha256', 'ios-subscription:'.$user->id, config('app.key'));
        $identifier = 'ir.speedbox.dns.'.$identity;
        $xml = new DOMDocument('1.0', 'UTF-8');
        $xml->formatOutput = true;
        $plist = $xml->appendChild($xml->createElement('plist'));
        $plist->setAttribute('version', '1.0');
        $root = $plist->appendChild($xml->createElement('dict'));
        self::identity($xml, $root, 'Configuration', $identifier);
        self::value($xml, $root, 'PayloadDescription', 'پس از تغییر شبکه، اگر صفحه اشتراک باز نشد، موقتاً DNS را به حالت خودکار برگردانید. در صفحه خصوصی اشتراک، IP فعلی را ثبت و سپس پروفایل SPEEDBOX را دوباره فعال کنید.');
        $root->appendChild($xml->createElement('key', 'PayloadContent'));
        $payload = $root->appendChild($xml->createElement('array'))->appendChild($xml->createElement('dict'));
        self::identity($xml, $payload, 'com.apple.dnsSettings.managed', $identifier.'.settings');
        $payload->appendChild($xml->createElement('key', 'DNSSettings'));
        $settings = $payload->appendChild($xml->createElement('dict'));
        foreach (['DNSProtocol' => 'HTTPS', 'ServerURL' => $details['profile_server']] as $key => $value) {
            self::value($xml, $settings, $key, $value);
        }
        $settings->appendChild($xml->createElement('key', 'ServerAddresses'));
        $addresses = $settings->appendChild($xml->createElement('array'));
        foreach ($details['profile_addresses'] as $address) {
            $addresses->appendChild($xml->createElement('string', $address));
        }
        // Keep the HTTPS subscription page and the signed registration endpoint reachable
        // after a network change. Only their public names use the device's native DNS.
        $hosts = self::recoveryHosts($details);
        if ($hosts) {
            $payload->appendChild($xml->createElement('key', 'OnDemandRules'));
            $rule = $payload->appendChild($xml->createElement('array'))->appendChild($xml->createElement('dict'));
            self::value($xml, $rule, 'Action', 'EvaluateConnection');
            $rule->appendChild($xml->createElement('key', 'ActionParameters'));
            $exception = $rule->appendChild($xml->createElement('array'))->appendChild($xml->createElement('dict'));
            self::value($xml, $exception, 'DomainAction', 'NeverConnect');
            $exception->appendChild($xml->createElement('key', 'Domains'));
            $domains = $exception->appendChild($xml->createElement('array'));
            foreach ($hosts as $host) $domains->appendChild($xml->createElement('string', $host));
        }
        return $xml->saveXML();
    }

    private static function recoveryHosts(array $details): array
    {
        $urls = [config('app.url'), $details['profile_server'], $details['doh'] ?? null, $details['ingress_doh'] ?? null,
            ...explode(',', (string) RuntimeSetting::get('subscribe_url', ''))];
        $hosts = [];
        foreach (array_filter($urls) as $url) {
            $parts = parse_url(trim($url));
            $host = strtolower($parts['host'] ?? '');
            if (strtolower($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass'])
                || !str_contains($host, '.') || filter_var($host, FILTER_VALIDATE_IP)
                || !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) continue;
            $hosts[$host] = true;
        }
        return array_keys($hosts);
    }

    private static function identity(DOMDocument $xml, DOMElement $node, string $type, string $id): void
    {
        foreach (['PayloadType' => $type, 'PayloadIdentifier' => $id,
            'PayloadUUID' => Uuid::uuid5(Uuid::NAMESPACE_DNS, $id)->toString(),
            'PayloadDisplayName' => 'SPEEDBOX Smart DNS', 'PayloadVersion' => 1] as $key => $value) {
            self::value($xml, $node, $key, $value);
        }
    }

    private static function value(DOMDocument $xml, DOMElement $node, string $key, string|int $value): void
    {
        $node->appendChild($xml->createElement('key', $key));
        $item = $node->appendChild($xml->createElement(is_int($value) ? 'integer' : 'string'));
        $item->appendChild($xml->createTextNode((string) $value));
    }
}
