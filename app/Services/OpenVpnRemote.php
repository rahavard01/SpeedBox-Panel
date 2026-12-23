<?php

namespace App\Services;

use App\Models\ManagedServer;

final class OpenVpnRemote
{
    public function __construct(private readonly SshExecutor $ssh)
    {
    }

    public function withinBudget(int $seconds, callable $callback): mixed
    {
        return $this->ssh->withinBudget($seconds, $callback);
    }

    public function request(ManagedServer $server, string $action, array $policy): void
    {
        (new ManagedVpnHost($this->ssh))->request('openvpn', $server, $action, $policy);
    }
}
