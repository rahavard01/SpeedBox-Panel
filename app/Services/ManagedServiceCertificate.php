<?php

namespace App\Services;

use App\Models\ManagedServer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Cache, Crypt};
use RuntimeException;

final class ManagedServiceCertificate
{
    public function __construct(private readonly TunnelCdnRemote $tools, private readonly AnyConnectRemote $remote)
    {
    }

    public static function publicSettings(?array $settings): array
    {
        return [
            'mode' => $settings['mode'] ?? 'existing',
            'email' => $settings['email'] ?? '',
            'dns_provider' => $settings['dns_provider'] ?? null,
            'saved_dns_fields' => array_keys($settings['dns_env'] ?? []),
            'http_port' => $settings['http_port'] ?? 80,
        ];
    }

    public static function settings(Request $request, string $domain, ?array $previous, ?int $port = null): ?array
    {
        return AnyConnectCertificate::settings($request, $domain, $previous, $port);
    }

    public static function backup(?array $stored, string $domain): ?array
    {
        if (($stored['domain'] ?? null) !== $domain || empty($stored['cert_content']) || empty($stored['key_content'])) return null;
        $certificate = openssl_x509_parse($stored['cert_content']);
        if (!$certificate || ($certificate['validTo_time_t'] ?? 0) <= time() + 60) return null;
        return array_intersect_key($stored, array_flip(['cert_content', 'key_content']));
    }

    public function withBackup(ManagedServer $issuer, string $owner, string $domain, ?array $settings, ?array $stored, bool $recovery, ?string $keyType = null): ?array
    {
        $backup = self::backup($stored, $domain);
        if ($recovery && $backup && ($settings['mode'] ?? null) !== 'content') return $backup;
        try {
            return $this->material($issuer, $owner, $domain, $settings, $keyType) ?? $backup;
        } catch (\DomainException $error) {
            return $backup ?? throw $error;
        }
    }

    public function material(ManagedServer $issuer, string $owner, string $domain, ?array $settings, ?string $keyType = null): ?array
    {
        $mode = $settings['mode'] ?? 'existing';
        if ($mode === 'existing') return null;
        if ($mode === 'content') return array_intersect_key($settings, array_flip(['cert_content', 'key_content']));
        if ($keyType !== null) $settings['key_type'] = $keyType;

        $revision = hash('sha256', json_encode([$issuer->id, $issuer->updated_at, $domain, $settings], JSON_THROW_ON_ERROR));
        try {
            $encrypted = Cache::remember('service-certificate:'.$owner.':'.$revision, now()->addHours(6), function () use ($issuer, $owner, $domain, $settings) {
                $this->tools->ensure($issuer);
                $value = $this->remote->request($issuer, 'service_certificate', [
                    'owner' => $owner, 'endpoint' => $domain, 'certificate' => $settings,
                ]);
                if (empty($value['cert_content']) || empty($value['key_content'])) {
                    throw new RuntimeException('گواهی یا کلید خصوصی از سرور صادرکننده دریافت نشد.');
                }
                return Crypt::encryptString(json_encode($value, JSON_THROW_ON_ERROR));
            });
            return json_decode(Crypt::decryptString($encrypted), true, flags: JSON_THROW_ON_ERROR);
        } catch (\Throwable $error) {
            throw new \DomainException('صدور یا تمدید گواهی کامل نشد. دسترسی سرور و تنظیمات دامنه و روش صدور گواهی را بررسی کنید.', previous: $error);
        }
    }
}
