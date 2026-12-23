@php
    $unlimited = ($service_type ?? null) === 'smartdns';
    $available = $unlimited ? 'نامحدود' : $faNumber(preg_replace('/\s*GB$/i', '', $data_remaining));
    $ratio = $unlimited || (float) $data_limit <= 0 ? 0 : (100 - $usageWidth) / 100;
    $scene = match ($theme) {
        'snow' => 'winter', 'nitro', 'ducati' => 'arcade', 'aurora' => 'sky',
        'emerald' => 'balance', 'luxury' => 'gold', default => 'group',
    };
@endphp
@if($theme === 'midnight')
    <div @class(['primary', 'wide-identity' => !$unlimited && mb_strlen($username) > 10])>
        @unless($unlimited)
            <div class="gauge">
                <svg viewBox="0 0 200 200" aria-hidden="true">
                    @for($i = 0; $i <= 60; $i++)
                        <path d="M100 4V{{ $i % 5 ? 10 : 14 }}" transform="rotate({{ $i * 4.6 - 138 }} 100 100)" stroke="{{ $i < $ratio * 61 ? '#66e7ff' : '#486795' }}" stroke-width="{{ $i % 5 ? 1 : 2 }}"/>
                    @endfor
                    <circle cx="100" cy="100" r="76" pathLength="100" fill="none" stroke="#233c68" stroke-width="11" stroke-dasharray="76.66 100" transform="rotate(132 100 100)" stroke-linecap="round"/>
                    @if($ratio > 0)
                        <circle cx="100" cy="100" r="76" pathLength="100" fill="none" stroke="url(#blue)" stroke-width="11" stroke-dasharray="{{ $ratio * 76.66 }} 100" transform="rotate(132 100 100)" stroke-linecap="round" style="filter:drop-shadow(0 0 5px #3883fd)"/>
                        <circle cx="176" cy="100" r="4" fill="white" transform="rotate({{ 132 + $ratio * 276 }} 100 100)"/>
                    @endif
                    <defs><linearGradient id="blue"><stop stop-color="#50faff"/><stop offset="1" stop-color="#375fff"/></linearGradient></defs>
                </svg>
                <div><small>حجم باقی‌مانده</small><strong style="--digits:{{ mb_strlen($available) }}">{{ $available }}</strong><small>گیگابایت</small></div>
            </div>
        @endunless
@endif
@if($seasonal)
<div class="season-scene" style="--art: url('/speedbox/themes/images/{{ $theme }}.webp')">
    <div class="season-art" aria-hidden="true">
        <canvas id="season-fx" width="1100" height="550"></canvas>
    </div>
    <div class="season-greeting" aria-hidden="true" dir="{{ in_array($theme, ['christmas', 'halloween'], true) ? 'ltr' : 'rtl' }}">
        @switch($theme)
            @case('yalda')
                یلدا مبارک
                @break
            @case('ramadan')
                رمضان کریم
                @break
            @case('nowruz')
                نوروز مبارک
                @break
            @case('christmas')
                <span>
                    <svg class="season-hat" viewBox="0 0 80 88">
                        <defs><linearGradient id="season-hat-red" x1="0" x2=".87" y1=".8" y2="0"><stop stop-color="#850619"/><stop offset=".48" stop-color="#db051c"/><stop offset="1" stop-color="#ff4034"/></linearGradient></defs>
                        <path fill="url(#season-hat-red)" stroke="#810117" stroke-width="2" d="M12 76Q0 39 15 20Q27 2 49 3Q62 2 72 19L25 43Q16 55 15 76Z"/>
                        <path fill="#9e0714" d="M14 67Q12 35 35 16Q26 28 27 36Q37 28 51 26L18 60Z"/>
                        <path fill="#ff5a49" d="M14 34Q25 8 52 7Q24 13 14 34"/>
                        <g fill="#fffffb" stroke="#d2d5e2" stroke-width="1.5"><path d="M16 55Q12 47 18 39L15 40Q16 35 25 31L22 30Q25 25 34 24L33 21Q39 17 45 18L44 15Q52 17 61 14Q67 12 70 17Q78 16 77 23L75 23Q80 29 73 29L71 31Q63 27 61 31L58 29Q52 34 48 32L45 36Q38 35 36 40L34 38Q33 44 28 45L27 50L24 49Q20 51 19 56Z"/><path d="M3 74Q1 68 9 68Q11 63 16 66Q23 64 23 70Q28 73 24 78Q25 84 19 83Q14 89 9 84Q3 84 4 80Q0 79 3 74Z"/></g>
                    </svg>Merry</span>Christmas
                @break
            @case('halloween')
                <span>Happy</span>Halloween
                @break
        @endswitch
    </div>
@elseif(!$digital)
<div class="{{ $scene }}">
    @if(in_array($theme, ['snow', 'nitro', 'ducati'], true))
        <img class="photo" src="/speedbox/themes/images/{{ $theme }}.webp" alt="" fetchpriority="high">
    @elseif(in_array($theme, ['aurora', 'emerald', 'luxury'], true))
        <img class="{{ ['aurora' => 'mountains', 'emerald' => 'lines', 'luxury' => 'orn'][$theme] }}" src="/speedbox/themes/images/{{ $theme }}.svg" alt="">
    @endif
@endif
    <div class="who">
        <div class="person"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><circle cx="12" cy="8" r="4"/><path d="M4.5 21a7.5 7.5 0 0 1 15 0"/></svg></div>
        <div class="ident"><small>نام کاربری</small><b class="account-name" dir="ltr" title="{{ $username }}">{{ $username }}</b></div>
        <span class="status-badge {{ $status === 'active' ? 'active live' : 'inactive' }}">
            <span class="status-dot"></span>{{ $status === 'active' ? 'فعال' : 'غیرفعال' }}
        </span>
    </div>
    @if($theme === 'luxury')
        <div class="jewel"><svg width="48" height="28" viewBox="0 0 48 28" fill="none" stroke="currentColor"><path d="M11 9 17 3h14l6 6-13 15zM11 9h26M17 3l7 21 7-21M19 9l5-6 5 6"/></svg></div>
    @endif
    @if($digital)
        <div class="focus">
    @endif
    @if($seasonal)
        <div class="season-value">
            <span id="season-emblem" aria-hidden="true"></span>
            <b>{{ $unlimited ? 'حجم کل' : 'حجم باقی‌مانده' }}</b>
            <div><strong @class(['compact' => mb_strlen($available) > 4])>{{ $available }}</strong> {{ $unlimited ? '' : 'گیگابایت' }}</div>
        </div>
    </div>
    <div class="season-data">
    @elseif($theme === 'midnight' && !$unlimited)
        <div class="vol">
            <div><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><path d="M3 17h3l4-12 4 14 3-9 2 7h3"/></svg><small>حجم مصرفی</small><strong>{{ $faTraffic($data_used) }}</strong></div>
            <div><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><path d="M12 2 3 6v5q0 7 9 11 9-4 9-11V6zM8 12l3 3 5-6"/></svg><small>حجم کل</small><strong>{{ $faTraffic($data_limit) }}</strong></div>
        </div>
    @else
        <div class="mainval">
            <small>{{ $unlimited ? 'حجم کل' : 'حجم باقی‌مانده' }}</small>
            <div><strong @class(['num', 'compact' => mb_strlen($available) > 4])>{{ $available }}</strong> {{ $unlimited ? '' : 'گیگابایت' }}</div>
        </div>
    @endif
    @if($digital)
            <div class="figure"><canvas width="540" height="480" aria-hidden="true"></canvas></div>
        </div>
        <div class="meters">
            @unless($unlimited)
                <div class="usage"><span>میزان مصرف ترافیک</span><b>٪{{ $faNumber($usageWidth) }}</b></div>
            @endunless
    @elseif($theme === 'midnight')
        </div></div>
    @elseif($theme === 'luxury')
        @unless($unlimited)
            <div class="inscription">{{ $faTraffic($data_used) }} مصرف از {{ $faTraffic($data_limit) }}</div>
        @endunless
        </div>
    @elseif(!$seasonal && $theme !== 'emerald')
        </div><div class="under">
    @endif
    @if(!$unlimited && !in_array($theme, ['midnight', 'luxury'], true))
        <div class="bar" role="progressbar" aria-label="میزان مصرف ترافیک" aria-valuenow="{{ $usageWidth }}"><i style="width:{{ $usageWidth }}%"></i></div>
        <div class="bardata"><span>مصرف‌شده <b>{{ $faTraffic($data_used) }}</b></span><span>حجم کل <b>{{ $faTraffic($data_limit) }}</b></span></div>
    @endif
@if($digital || $theme === 'emerald')
    </div>
@endif
<div @class(['info', 'unlimited' => $unlimited])>
    <div><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg><small>اعتبار باقی‌مانده</small><strong>{{ $remainingDays }}</strong></div>
    <div><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><rect x="3" y="5" width="18" height="16" rx="3"/><path d="M8 3v4m8-4v4M3 10h18M8 15h3"/></svg><small>تاریخ انقضا</small><strong><bdi>{{ $faNumber($expired_date) }}</bdi></strong></div>
    @unless($unlimited)
        <div><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><rect x="2" y="3" width="14" height="12" rx="2"/><path d="M6 19h5m-2-4v4"/><rect x="14" y="9" width="8" height="13" rx="2"/></svg><small>دستگاه آنلاین</small><strong class="{{ $onlineState }}"><bdi dir="ltr">{{ $faNumber($onlineCount) }} / {{ $onlineLimit > 0 ? $faNumber($onlineLimit) : '∞' }}</bdi></strong></div>
    @endunless
</div>
@if($seasonal || in_array($theme, ['snow', 'nitro', 'ducati', 'aurora'], true))
    </div>
@endif
