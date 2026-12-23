@if(!empty($reservation))
    <aside class="reservation-note" aria-label="طرح رزرو">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"></circle><path d="M12 7v5l3 2"></path></svg>
        <div class="reservation-note-content">
            <span class="reservation-note-heading">طرح رزرو</span>
            <span class="reservation-note-details">{{ $faNumber($reservation['traffic_label']) }}@if(($reservation['duration_days'] ?? 0) > 0) · {{ $faNumber($reservation['duration_days']) }} روزه@endif</span>
            <p class="reservation-note-hint">{{ $reservation['activation_label'] }}</p>
        </div>
    </aside>
@endif
