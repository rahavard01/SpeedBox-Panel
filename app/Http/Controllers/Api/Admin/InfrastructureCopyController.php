<?php

namespace App\Http\Controllers\Api\Admin;

use App\Models\{AnyConnectInstance, IpsecInstance, ManagedServer, ProxyServer, ServerTunnel, SmartDnsInstance};
use App\Services\{NodeCertificateEditor, TunnelCdn};
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Support\Facades\{Cache, Hash, Log, RateLimiter};

final class InfrastructureCopyController
{
    private const TTL = 300;

    private function reply(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status)->header('Cache-Control', 'private, no-store');
    }

    private function certificate(string $kind, int $id): ?array
    {
        if ($kind === 'smartdns') {
            $dns = SmartDnsInstance::findOrFail($id);
            if ($dns->configuration['managed_tunnel'] ?? false) $dns = $dns->ingress;
            return $dns?->certificate_config;
        }
        return match ($kind) {
            'ipsec' => IpsecInstance::findOrFail($id)->certificate_config,
            'anyconnect' => AnyConnectInstance::findOrFail($id)->certificate_config,
            'node' => NodeCertificateEditor::settings(ProxyServer::findOrFail($id)),
            'tunnel' => TunnelCdn::reveal(ServerTunnel::findOrFail($id)->settings)['cdn']['cert_config'] ?? null,
            default => null,
        };
    }

    // The certificate pair belongs only to the selected manual editor, never a list or ACME backup.
    public function manual(Request $request, string $kind, int $id): JsonResponse
    {
        abort_unless($request->user()?->can('admin') && $request->bearerToken(), 403);
        abort_unless($request->isJson(), 415);
        $config = $this->certificate($kind, $id);
        if (($config['cert_mode'] ?? $config['mode'] ?? '') !== 'content'
            || empty($config['cert_content']) || empty($config['key_content'])) {
            return $this->reply([], 404);
        }
        Log::info('Manual certificate opened', ['admin_id' => $request->user()->getKey(), 'kind' => $kind, 'resource_id' => $id]);
        return $this->reply(['certificate' => $config['cert_content'], 'key' => $config['key_content']]);
    }

    public function copy(Request $request, int $id, string $field): JsonResponse
    {
        $user = $request->user();
        abort_unless($user?->can('admin') && $request->bearerToken() && $user->currentAccessToken(), 403);
        abort_unless($request->isJson(), 415);
        $audit = ['admin_id' => $user->getKey(), 'kind' => 'server', 'resource_id' => $id, 'field' => $field];
        $session = hash('sha256', implode('|', [$user->getKey(), $request->bearerToken(), $user->getAuthPassword()]));
        $key = 'infra:copy:'.$session;
        $proof = $request->json('proof');
        $grant = Cache::get($key);
        if (!is_string($proof) || !is_array($grant) || $grant['until'] <= time()
            || !hash_equals($grant['digest'], hash('sha256', $proof))) {
            $password = $request->json('password');
            if (!is_string($password) || $password === '' || strlen($password) > 1024) {
                return $this->reply(['confirm' => true], 423);
            }
            $attempts = 'infra:confirm:'.$user->getKey();
            if (RateLimiter::tooManyAttempts($attempts, 5)) return $this->reply([], 429);
            RateLimiter::hit($attempts, 60);
            if (!Hash::check($password, $user->getAuthPassword())) {
                Log::notice('Infrastructure copy confirmation failed', $audit);
                return $this->reply(['confirm' => true], 422);
            }
            RateLimiter::clear($attempts);
            $proof = bin2hex(random_bytes(32));
            $grant = ['until' => time() + self::TTL, 'digest' => hash('sha256', $proof)];
            Cache::put($key, $grant, self::TTL);
        }
        $server = ManagedServer::findOrFail($id);
        $value = match ($field) {
            'password' => $server->auth_type === 'password' ? $server->password : null,
            'private_key' => $server->auth_type === 'key' ? $server->private_key : null,
            'private_key_passphrase' => $server->auth_type === 'key' ? $server->private_key_passphrase : null,
            default => null,
        };
        if ($value === null || $value === '') return $this->reply([], 404);
        Log::info('Infrastructure copy authorized', $audit);
        return $this->reply(['value' => $value, 'proof' => $proof, 'ttl' => max(0, $grant['until'] - time())]);
    }
}
