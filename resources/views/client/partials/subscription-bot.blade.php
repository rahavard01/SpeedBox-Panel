@if(!empty($telegram_bot_url))
    <a class="subscription-bot-link" @if(empty($preview)) href="{{ $telegram_bot_url }}" target="_blank" @else aria-disabled="true" @endif rel="noopener noreferrer">
        <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">
            <path d="M22 3 2 11l7 2m13-10L9 13m13-10-4 18-9-8m0 0v6l4-3" />
        </svg>
        <span>ربات تلگرام</span>
    </a>
@endif
