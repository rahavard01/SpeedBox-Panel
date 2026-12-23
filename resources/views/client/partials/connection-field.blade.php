<div class="subscription-connection-field connection-entry">
    <b><bdi dir="{{ $labelDirection ?? 'rtl' }}">{{ $label }}</bdi></b>
    <div class="connection-value" dir="ltr">
        <div class="link-box"><code dir="ltr">{{ $value }}</code></div>
        <button type="button" class="copy-button" data-copy-value="{{ $value }}"
            @isset($copyAriaLabel) aria-label="{{ $copyAriaLabel }}" @endisset
            data-copy-success="{{ $copySuccess ?? $label.' کپی شد' }}" onclick="copySubscription(this)">
            <svg class="copy-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <rect x="9" y="9" width="11" height="11" rx="2"></rect>
                <path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"></path>
            </svg>
            <span class="copy-text" aria-live="polite">{{ $copyLabel ?? 'کپی '.$label }}</span>
        </button>
    </div>
</div>
