{{-- The complete Operations checklist of one rework round: failed items first, the others collapsed. Expects $round
     (OperationsReworkRecord); $answer = true adds the Designer's answer fields under each failed item (OperationRework only). --}}
@php($total = array_sum(array_map(fn ($s) => count($s['items']), $round['stages'])))
@php($answering = $answer ?? false)
@php($passed = array_sum(array_map(fn ($s) => count(array_filter($s['items'], fn ($i) => $i['status'] === 'passed')), $round['stages'])))
@php($unchecked = $total - $round['failed'] - $passed)
<section class="orw orw-card" data-testid="orw-operations-checklist">
    <div class="orw-head">
        <h3>Operations Checklist<small>{{ $round['label'] }} · sent {{ $round['sent_at']?->format('d M Y, g:i A') }}{{ $round['sent_by'] ? ' by '.$round['sent_by'] : '' }}</small></h3>
        <span class="orw-tag is-bad">{{ $round['failed'] }} of {{ $total }} failed</span>
    </div>
    <div class="orw-body">
        @if($answering)
            <div class="orw-progress" role="status">
                <span><b x-text="fixed()">0</b> of {{ $round['failed'] }} marked as corrected</span>
                <i aria-hidden="true"><i :style="'width:' + (fixed() / {{ max(1, (int) $round['failed']) }} * 100) + '%'"></i></i>
            </div>
        @endif
        @foreach($round['stages'] as $stage)
            @if($failed = array_filter($stage['items'], fn ($i) => $i['status'] === 'failed'))
                <div class="orw-stage" data-stage="{{ $stage['key'] }}">
                    <h4>{{ $loop->iteration }}. {{ $stage['label'] }}</h4>
                    <ul>
                        @foreach($failed as $item)
                            <li class="orw-item is-failed" data-item="{{ $item['key'] }}" data-status="failed" @if($item['remark_id']) wire:key="orw-{{ $item['remark_id'] }}" @endif>
                                <span class="orw-mark" role="img" aria-label="Failed"><svg viewBox="0 0 24 24"><path class="orw-x" d="m8 8 8 8M16 8l-8 8"/><path class="orw-v" d="m7 12.5 3.5 3.5L17 9"/></svg></span>
                                <div>
                                    <div class="orw-title"><span class="orw-name">{{ $item['problem'] }}</span>@if($item['code'])<span class="orw-code">{{ $item['code'] }}</span>@endif</div>
                                    @if($item['problem'] !== $item['label'])<p class="orw-check-name">Failed check: {{ $item['label'] }}</p>@endif
                                    @if(filled($item['instruction']))<div class="orw-say"><b>Operations remark</b><p>{{ $item['instruction'] }}</p></div>@endif
                                    @if($item['voice_url'])<audio controls preload="none" src="{{ $item['voice_url'] }}" aria-label="Voice remark from Operations"></audio>@endif
                                    @if($answering)
                                        <div class="orw-answer">
                                            <label class="orw-check"><input type="checkbox" wire:model="rework.{{ $item['remark_id'] }}.corrected" data-testid="orw-corrected"> Mark as corrected</label>
                                            <textarea class="premium-input" rows="1" maxlength="1000" wire:model="rework.{{ $item['remark_id'] }}.remark" placeholder="What did you change? (optional)" aria-label="Your remark on: {{ $item['label'] }}"></textarea>
                                        </div>
                                        @error('rework.'.$item['remark_id'])<div class="orw-err" role="alert">{{ $message }}</div>@enderror
                                    @endif
                                </div>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif
        @endforeach
        @if($total > $round['failed'])
            <details class="orw-rest" wire:ignore.self>
                <summary><svg class="orw-chev" viewBox="0 0 24 24" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg>{{ implode(' · ', array_filter([$passed ? $passed.($passed === 1 ? ' check passed' : ' checks passed') : null, $unchecked ? $unchecked.' not checked' : null])) }}</summary>
                <div class="orw-rest-grid">
                    @foreach($round['stages'] as $stage)
                        @if($rest = array_filter($stage['items'], fn ($i) => $i['status'] !== 'failed'))
                            <div>
                                <h4>{{ $loop->iteration }}. {{ $stage['label'] }}</h4>
                                <ul>
                                    @foreach($rest as $item)
                                        <li class="orw-item is-{{ $item['status'] }}" data-item="{{ $item['key'] }}" data-status="{{ $item['status'] }}">
                                            <span class="orw-mark" role="img" aria-label="{{ $item['status'] === 'passed' ? 'Passed' : 'Not checked' }}">@if($item['status'] === 'passed')<svg viewBox="0 0 24 24"><path d="m7 12.5 3.5 3.5L17 9"/></svg>@endif</span>
                                            <div><span class="orw-name">{{ $item['label'] }}</span>@if($item['status'] !== 'passed') <span class="orw-tag">Not checked</span>@endif</div>
                                        </li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif
                    @endforeach
                </div>
            </details>
        @endif
    </div>
</section>
