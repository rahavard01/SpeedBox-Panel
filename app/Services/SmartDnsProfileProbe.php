<?php

namespace App\Services;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

class SmartDnsProfileProbe
{
    /** A fresh transaction is mandatory when emitting a file. List views share a brief result. */
    public function ready(string $endpoint, string $hostname, array $addresses, string $key, bool $delivery): bool
    {
        if (!$addresses || count($addresses) > 2 || !filter_var($hostname, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || !str_contains($hostname, '.') || filter_var($hostname, FILTER_VALIDATE_IP)) return false;
        foreach ($addresses as $ip) if (!is_string($ip) || SmartDnsService::publicIp($ip) !== $ip) return false;

        $cacheKey = 'smartdns:profile-probe:'.hash('sha256', $endpoint.'|'.implode(',', $addresses));
        $previous = Cache::get($cacheKey);
        if (!$delivery && is_array($previous)) return $previous['ready'];
        $check = function () use ($cacheKey, $previous, $hostname, $addresses, $key): bool {
            // Concurrent deliveries can share a challenge completed since they arrived.
            $latest = Cache::get($cacheKey);
            if (is_array($latest) && $latest !== $previous) return $latest['ready'];
            $ready = true;
            foreach ($addresses as $ip) {
                if (!$this->exchange($hostname, $ip, $key)) {
                    $ready = false;
                    break;
                }
            }
            Cache::put($cacheKey, ['ready' => $ready, 'id' => bin2hex(random_bytes(8))], $ready ? 45 : 15);
            return $ready;
        };
        $lock = Cache::lock($cacheKey.':lock', 8);
        try {
            return $delivery ? $lock->block(5, $check) : (bool) $lock->get($check);
        } catch (LockTimeoutException) {
            return false;
        }
    }

    private function exchange(string $hostname, string $ip, string $key, int $port = 443): bool
    {
        $nonce = bin2hex(random_bytes(16));
        $challenge = time().'.'.$nonce;
        $scope = 'doh443-v1|'.$hostname.'|'.$challenge;
        $token = hash_hmac('sha256', 'request|'.$scope, $key);
        $proof = hash_hmac('sha256', 'answer|'.$scope, $key);
        $id = hexdec(substr($nonce, 0, 4));
        $question = "\x07profile\x07invalid\0\0\x10\0\x01"; // IN TXT
        $query = pack('n6', $id, 0, 1, 0, 0, 0).$question;
        $expected = pack('n6', $id, 0x8000, 1, 1, 0, 0).$question
            .pack('nnnNnC', 0xc00c, 16, 1, 0, 65, 64).$proof;
        // Connect to this IP directly and authenticate the hostname using the panel's CA store.
        $literal = str_contains($ip, ':') ? '['.$ip.']' : $ip;
        $context = stream_context_create(['ssl' => ['peer_name' => $hostname, 'SNI_enabled' => true,
            'verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false,
            'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
            'alpn_protocols' => 'http/1.1']]);
        $deadline = hrtime(true) + 2_000_000_000;
        $socket = @stream_socket_client('tls://'.$literal.':'.$port, $errno, $message, 1, STREAM_CLIENT_CONNECT, $context);
        if (!$socket) return false;
        try {
            $request = "POST /dns-query/$token HTTP/1.1\r\nHost: $hostname\r\nConnection: close\r\n"
                ."Content-Type: application/dns-message\r\nX-Speedbox-Profile-Check: $challenge\r\n"
                .'Content-Length: '.strlen($query)."\r\n\r\n".$query;
            stream_set_timeout($socket, 1);
            if (@fwrite($socket, $request) !== strlen($request)) return false;
            $reply = '';
            while (strlen($reply) < 2048 && ($us = intdiv($deadline - hrtime(true), 1000)) > 0) {
                stream_set_timeout($socket, intdiv($us, 1_000_000), $us % 1_000_000);
                $chunk = @fread($socket, 2048 - strlen($reply));
                if ($chunk === false || $chunk === '') break;
                $reply .= $chunk;
                if (($end = strpos($reply, "\r\n\r\n")) === false) continue;
                if (strlen($reply) < $end + 4 + strlen($expected)) continue;
                $headers = strtolower(substr($reply, 0, $end))."\r\n";
                return str_starts_with($headers, 'http/1.1 200 ')
                    && str_contains($headers, "\r\ncontent-type: application/dns-message\r\n")
                    && str_contains($headers, "\r\ncontent-length: ".strlen($expected)."\r\n")
                    && hash_equals($expected, substr($reply, $end + 4));
            }
            return false;
        } finally {
            fclose($socket);
        }
    }
}
