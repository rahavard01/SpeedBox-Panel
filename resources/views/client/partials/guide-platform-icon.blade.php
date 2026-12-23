@php
    $icon = match ($platform) {
        'ios', 'macos' => 'apple',
        'android', 'android_tv' => 'android',
        'windows' => 'windows',
        default => null,
    };
@endphp
@if($icon)
    <svg @class(['apple-logo' => $icon === 'apple']) viewBox="{{ $icon === 'apple' ? '0 0 384 512' : '0 0 24 24' }}" aria-hidden="true">
        <use href="/speedbox/subscription-guide-icons.svg#{{ $icon }}"></use>
    </svg>
@elseif($platform === 'ps5')
    <span aria-hidden="true">🎮</span>
@elseif($platform === 'linux')
    <span aria-hidden="true">🖥</span>
@endif
