@if(!empty($countries))
    <select class="sb-country" aria-label="کشور" data-country-picker>
        <option value="" disabled @selected(!$selectedCountry)>انتخاب کشور</option>
        @foreach($countries as $id => $name)
            <option value="{{ $id }}" @selected($selectedCountry == $id)>{{ $name }}</option>
        @endforeach
    </select>
    @if(!empty($custom) && !$selectedCountry)
        <div class="country-prompt">
            <svg aria-hidden="true" width="80" height="80" viewBox="0 0 80 80" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round">
                <circle cx="36" cy="42" r="31" fill="currentColor" fill-opacity=".08"/>
                <ellipse cx="36" cy="42" rx="14" ry="31"/>
                <path d="M6 42h60M11 24q25 12 50 0M11 60q25-12 50 0"/>
                <path d="M61 40C57 35 47 24 47 17a14 14 0 0 1 28 0c0 7-10 18-14 23Z" fill="var(--panel)"/>
                <circle cx="61" cy="17" r="5"/>
            </svg>
            <span>برای نمایش اطلاعات اتصال، کشور را انتخاب کنید.</span>
        </div>
    @endif
@endif
