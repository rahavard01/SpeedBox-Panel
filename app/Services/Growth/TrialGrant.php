<?php

namespace App\Services\Growth;

final readonly class TrialGrant
{
    public function __construct(public string $service, public int $hours, public int $mb) {}
}
