<?php

namespace App\Services;

final class SubscriptionTheme
{
    public const OPTIONS = [
        'classic' => 'Classic',
        'midnight' => 'Midnight',
        'aurora' => 'Aurora',
        'emerald' => 'Emerald',
        'luxury' => 'Luxury',
        'snow' => 'Snow',
        'matrix' => 'Matrix',
        'binary' => 'Binary',
        'terminal' => 'Terminal',
        'nitro' => 'Nitro Drift',
        'ducati' => 'Ducati Panigale V4 R',
        'halloween' => 'Halloween',
        'yalda' => 'Yalda',
        'ramadan' => 'Ramadan',
        'nowruz' => 'Nowruz',
        'christmas' => 'Christmas',
    ];

    public const EDGE_COLORS = [
        'classic' => ['#071417', '#0a0e12'],
        'midnight' => ['#0d2145', '#07142a'],
        'aurora' => ['#2e1640', '#1d123b'],
        'emerald' => ['#0d2823', '#061714'],
        'luxury' => ['#201a10', '#0c0b0a'],
        'snow' => ['#233961', '#0b1b32'],
        'matrix' => ['#040e0c', '#020a09'],
        'binary' => ['#030d1b', '#020916'],
        'terminal' => ['#0f091b', '#0c0716'],
        'nitro' => ['#241a4a', '#0d0c1b'],
        'ducati' => ['#1d131a', '#090c11'],
        'halloween' => ['#190c27', '#0e0918'],
        'yalda' => ['#250a0f', '#130609'],
        'ramadan' => ['#03232c', '#03161d'],
        'nowruz' => ['#0c251e', '#041714'],
        'christmas' => ['#0a1c34', '#050f21'],
    ];

    public const SEASONAL = ['halloween', 'yalda', 'ramadan', 'nowruz', 'christmas'];

    public static function resolve(?string $value): string
    {
        return isset(self::OPTIONS[$value]) ? $value : 'classic';
    }
}
