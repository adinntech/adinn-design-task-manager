{{-- What the Designer sent back for one rework round. Expects $round with a submission. --}}
@php($sent = $round['submission'])
@php($corrected = fn ($stage, $item) => ($sent['answers'][$stage['key'].'|'.$item['key']]['answer'] ?? null) === 'corrected')
<section class="orw orw-card" data-testid="orw-designer-checklist">
    <div class="orw-head">
        <h3>Designer Rework Checklist<small>{{ $round['label'] }} · submitted {{ $sent['at']?->format('d M Y, g:i A') }}{{ $sent['by'] ? ' by '.$sent['by'] : '' }}</small></h3>
        <span class="orw-tag is-ok">{{ count(array_filter($sent['answers'], fn ($a) => $a['answer'] === 'corrected')) }} corrected</span>
    </div>
    <div class="orw-body">
        @foreach($round['stages'] as $stage)
            @if($fixed = array_filter($stage['items'], fn ($i) => $corrected($stage, $i)))
                <div class="orw-stage">
                    <h4>{{ $loop->iteration }}. {{ $stage['label'] }}</h4>
                    <ul>
                        @foreach($fixed as $item)
                            @php($a = $sent['answers'][$stage['key'].'|'.$item['key']])
                            <li class="orw-item is-corrected" data-item="{{ $item['key'] }}" data-answer="corrected">
                                <span class="orw-mark" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="m7 12.5 3.5 3.5L17 9"/></svg></span>
                                <div>
                                    <div class="orw-title"><span class="orw-name">{{ $item['label'] }}</span><span class="orw-tag is-ok">Corrected</span></div>
                                    <p class="orw-note"><b>Designer remark:</b> {{ filled($a['remark'] ?? null) ? $a['remark'] : 'None' }}</p>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif
        @endforeach
        <p class="orw-note orw-quiet">Items that did not fail needed no answer.</p>
    </div>
</section>
<section class="orw orw-card" data-testid="orw-designer-files">
    <div class="orw-head"><h3>New creatives and remarks</h3><span class="orw-tag">{{ count($sent['files']) }} {{ count($sent['files']) === 1 ? 'file' : 'files' }}</span></div>
    <div class="orw-body">
        <div class="orw-label">Designer remarks</div>
        <p class="orw-note">{{ filled($sent['remarks']) ? $sent['remarks'] : 'No remarks were added.' }}</p>
        <div class="orw-label">New creatives (also on Progress Updates)</div>
        <div class="orw-files">
            @foreach($sent['files'] as $file)
                <div class="orw-file">
                    <div class="orw-thumb"><span>{{ strtoupper(pathinfo($file['name'], PATHINFO_EXTENSION)) ?: 'FILE' }}</span>@if($file['picture'])<a href="{{ $file['picture'] }}" target="_blank" rel="noopener"><img src="{{ $file['picture'] }}" loading="lazy" alt="Preview of {{ $file['name'] }}" onerror="this.parentNode.remove()"></a>@endif</div>
                    <div class="orw-file-foot"><div><b title="{{ $file['name'] }}">{{ $file['name'] }}</b><small>{{ $file['size'] }}</small></div>
                    <a class="btn btn-secondary" href="{{ $file['url'] }}" target="_blank" rel="noopener" aria-label="Download {{ $file['name'] }}">Download</a></div>
                </div>
            @endforeach
        </div>
        @if($sent['verified_at'])<p class="orw-verified">Verified by {{ $sent['verified_by'] ?? 'BD' }} on {{ $sent['verified_at']->format('d M Y, g:i A') }}</p>@endif
    </div>
</section>
