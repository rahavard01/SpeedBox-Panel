<?php

namespace App\Services;

use App\Models\ProxyServer;
use Illuminate\Validation\ValidationException;

/** Only the admin editor uses these projections. The runtime still needs the actual key. */
final class NodeCertificateEditor
{
    public static function settings(ProxyServer $node): array
    {
        return $node->cert_config ?: ($node->protocol_settings['cert_config'] ?? []);
    }

    public static function present(ProxyServer $node): array
    {
        $data = $node->toArray();
        foreach (['cert_config', 'protocol_settings.cert_config'] as $path) {
            $cert = data_get($data, $path);
            if (!is_array($cert)) continue;
            $cert['has_saved_key'] = !empty($cert['key_content']);
            unset($cert['key_content']);
            if (isset($cert['cert_content'])) $cert['cert_content'] = self::publicChain($cert['cert_content']);
            data_set($data, $path, $cert);
        }
        if ($node->relationLoaded('parent') && $node->parent) {
            $data['parent'] = self::present($node->parent);
        }
        return $data;
    }

    public static function publicChain(string $pem): string
    {
        // A combined PEM may contain more than certificates. Never send its other blocks.
        preg_match_all('~-----BEGIN CERTIFICATE-----[a-zA-Z0-9+/=\s]+-----END CERTIFICATE-----~', $pem, $matches);
        return implode("\n", $matches[0]);
    }

    public static function restore(array $data, ?ProxyServer $node = null): array
    {
        $previous = $node ? self::settings($node) : [];
        $paths = ['cert_config', 'protocol_settings.cert_config'];
        foreach ($paths as $path) {
            $cert = data_get($data, $path);
            if (!is_array($cert)) continue;
            unset($cert['has_saved_key']);
            if (($cert['cert_mode'] ?? '') === 'content' && empty($cert['key_content'])) {
                $saved = $node ? data_get($node, $path) : null;
                if (!$saved || empty($saved['key_content'])) $saved = $previous;
                if (($saved['cert_mode'] ?? '') === 'content' && !empty($saved['key_content'])) {
                    $cert['key_content'] = $saved['key_content'];
                    $old = (string) ($saved['cert_content'] ?? '');
                    if (trim((string) ($cert['cert_content'] ?? '')) === trim(self::publicChain($old))) {
                        $cert['cert_content'] = $old;
                    } elseif (!@openssl_x509_check_private_key((string) ($cert['cert_content'] ?? ''), $cert['key_content'])) {
                        throw ValidationException::withMessages([$path.'.key_content' => 'کلید خصوصی متناظر با گواهی جدید را وارد کنید.']);
                    }
                }
            }
            data_set($data, $path, $cert);
        }
        return $data;
    }
}
