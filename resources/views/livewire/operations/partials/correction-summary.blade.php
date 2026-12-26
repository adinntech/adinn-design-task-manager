{{-- Consolidated Correction Summary: failed items grouped by stage, numbered across stages. --}}
<div class="opsr-summary">
    @foreach($summary as $group)
        <div class="opsr-summary-stage {{ $group['issues'] === [] ? 'is-clean' : '' }}" data-stage="{{ $group['key'] }}">
            <h3>{{ $group['label'] }}</h3>
            @if($group['issues'] === [])
                <p class="opsr-muted">No issues.</p>
            @else
                @foreach($group['issues'] as $issue)
                    <div class="opsr-issue">
                        <div class="opsr-issue-head">
                            <strong>Issue {{ $issue['number'] }}</strong>
                            @if($issue['remark_code'])<span class="opsr-code">{{ $issue['remark_code'] }}</span>@endif
                        </div>
                        <dl>
                            <div><dt>Checklist Item</dt><dd>{{ $issue['item'] }}</dd></div>
                            <div><dt>Issue</dt><dd>{{ $issue['issue'] }}</dd></div>
                            <div><dt>Correction Instruction</dt><dd>{{ $issue['instruction'] }}</dd></div>
                        </dl>
                    </div>
                @endforeach
            @endif
        </div>
    @endforeach
</div>
