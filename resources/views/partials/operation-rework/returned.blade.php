{{-- What BD sent back to the Designer in one rework round, newest first, collapsed. Expects $round. --}}
@foreach($round['returned'] as $sent)
    <details class="orw orw-card orw-round" data-testid="orw-returned">
        <summary><svg class="orw-chev" viewBox="0 0 24 24" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg><span class="orw-sum">Submission {{ $sent['attempt'] }}</span> <span class="orw-tag is-bad">Sent back by BD</span></summary>
        <div class="orw-body">
            <div class="orw-label">{{ $sent['returned_by'] ?? 'BD' }} · {{ $sent['returned_at']->format('d M Y, g:i A') }}</div>
            <p class="orw-note" style="margin-bottom:12px"><b>Reason:</b> {{ $sent['return_reason'] }}</p>
            @include('partials.operation-rework.designer-checklist', ['round' => ['submission' => $sent] + $round])
        </div>
    </details>
@endforeach
