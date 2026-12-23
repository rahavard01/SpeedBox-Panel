<?php

namespace App\Services;

use RuntimeException;

final class OpenVpnCertificates
{
    public function issue(string $name, string $role, ?array $authority = null): array
    {
        if (!in_array($role, ['authority', 'server', 'client'], true) || ($role === 'authority') !== ($authority === null)) {
            throw new RuntimeException('نوع گواهی OpenVPN معتبر نیست.');
        }
        $config = tempnam(sys_get_temp_dir(), 'sb-ovpn-');
        if ($config === false) throw new RuntimeException('آماده‌سازی گواهی OpenVPN ناموفق بود.');
        try {
            file_put_contents($config, <<<'CONF'
[req]
distinguished_name = dn
[dn]
[authority]
basicConstraints = critical,CA:TRUE,pathlen:0
keyUsage = critical,keyCertSign,cRLSign
subjectKeyIdentifier = hash
[server]
basicConstraints = critical,CA:FALSE
keyUsage = critical,digitalSignature,keyEncipherment
extendedKeyUsage = serverAuth
[client]
basicConstraints = critical,CA:FALSE
keyUsage = critical,digitalSignature
extendedKeyUsage = clientAuth
CONF);
            $options = [
                'config' => $config,
                'digest_alg' => 'sha256',
                'private_key_type' => OPENSSL_KEYTYPE_EC,
                // Older PHP validates the generic key length before selecting the EC curve.
                'private_key_bits' => 2048,
                'curve_name' => 'prime256v1',
            ];
            $key = openssl_pkey_new($options);
            $request = $key ? openssl_csr_new(['commonName' => $name], $key, $options) : false;
            $certificate = $request ? openssl_csr_sign($request, $authority['cert'] ?? null, $authority['key'] ?? $key,
                $authority ? 3650 : 7300, $options + ['x509_extensions' => $role], random_int(1, PHP_INT_MAX)) : false;
            if (!$certificate || !openssl_x509_export($certificate, $pem) || !openssl_pkey_export($key, $secret, null, $options)) {
                throw new RuntimeException('صدور گواهی OpenVPN ناموفق بود.');
            }
            return ['cert' => $pem, 'key' => $secret];
        } finally {
            unlink($config);
        }
    }
}
