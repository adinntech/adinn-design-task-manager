{{-- Preview check: every artwork of the printing files against the pictures of the Progress Updates. --}}
@php
    $c = $previewCheck['counts'];
    $labels = ['matched' => 'Matched', 'mismatch' => 'Mismatch', 'missing' => 'Missing Preview', 'review' => 'Needs Review', 'pending' => 'Checking…'];
    $order = ['mismatch' => 0, 'missing' => 1, 'review' => 2, 'pending' => 3, 'matched' => 4];
    $sorted = collect($previewCheck['items'])->sortBy(fn ($i) => ($i['resolved'] ? 10 : 0) + $order[$i['status']])->groupBy(fn ($i) => $i['resolved'] ? 'settled' : 'open');
    $serious = collect($previewCheck['items'])->filter(fn ($i) => ! $i['resolved'] && in_array($i['status'], ['mismatch', 'missing'], true))->count();
@endphp
<section class="ppf-fg pvc is-open" data-testid="ppf-preview-check" id="ppfPreviewCheck">
    <div class="ppf-fg-bar pvc-bar">
        <span class="ppf-fg-name">Preview check</span>
        <span class="ppf-fg-count"><b>{{ $c['total'] }} {{ $c['total'] === 1 ? 'artwork' : 'artworks' }}</b></span>
        @if($c['total'] > 0 && $c['pending'] === 0)
            <button type="button" class="btn btn-secondary ppf-btn" wire:click="recheckPreviews" wire:loading.attr="disabled" wire:target="recheckPreviews">Check again</button>
        @endif
    </div>
    <div class="ppf-fg-body">
        @if($c['total'] === 0)
            <div class="ppf-empty">Save a printing file and every artwork in it is compared with the previews in the Progress Updates.</div>
        @else
            <dl class="pvc-sum" data-testid="ppf-preview-summary">
                <div><dt>Total artworks</dt><dd>{{ $c['total'] }}</dd></div>
                <div class="is-matched"><dt>Matched</dt><dd>{{ $c['matched'] }}</dd></div>
                <div class="is-mismatch"><dt>Mismatched</dt><dd>{{ $c['mismatch'] }}</dd></div>
                <div class="is-missing"><dt>Missing previews</dt><dd>{{ $c['missing'] }}</dd></div>
                <div class="is-review"><dt>Needs review</dt><dd>{{ $c['review'] }}</dd></div>
            </dl>
            @if($c['pending'] > 0)
                {{-- The browser asks for the comparison step by step, so the page stays usable. --}}
                <div class="pvc-run" wire:key="pvc-run-{{ $previewCheck['key'] }}-{{ md5(json_encode(array_column($previewCheck['items'], 'key'))) }}" x-data x-init="window.ppfCheckPreviews && window.ppfCheckPreviews()" role="status" aria-live="polite">
                    <span class="pvc-spin" aria-hidden="true"></span><span id="pvcProgress" wire:ignore>Comparing the printing files with the Progress Update previews…</span>
                    <button type="button" class="btn btn-secondary ppf-btn" id="pvcRetry" wire:ignore hidden onclick="window.ppfCheckPreviews()">Try again</button>
                </div>
            @elseif($c['open'] > 0)
                <div class="pvc-alert {{ $serious ? 'is-bad' : '' }}" role="alert" data-testid="ppf-preview-alert">
                    <b>{{ $c['open'] }} {{ $c['open'] === 1 ? 'artwork needs' : 'artworks need' }} your attention before this ticket can be moved.</b>
                    <span>Open Compare and confirm the artwork, upload a corrected file, or select the artworks and acknowledge that there is no preview.</span>
                </div>
            @else
                <div class="pvc-alert is-ok" data-testid="ppf-preview-ok"><b>Every artwork is settled.</b>@if($c['confirmed'] + $c['acknowledged'] > 0)<span>{{ $c['confirmed'] }} confirmed by the Designer, {{ $c['acknowledged'] }} acknowledged without a matching preview.</span>@endif</div>
            @endif
            @error('previewCheck')<div class="ppf-error" role="alert" data-testid="ppf-preview-error">{{ $message }}</div>@enderror

            @foreach(['open', 'settled'] as $part)
                @continue(($sorted[$part] ?? collect())->isEmpty())
                <details class="pvc-list" wire:key="pvc-{{ $part }}" @if($part === 'open') open @endif data-testid="ppf-preview-{{ $part }}">
                    <summary>{{ $part === 'open' ? 'To settle' : 'Settled' }} ({{ $sorted[$part]->count() }})</summary>
                    @foreach($sorted[$part] as $item)
                        <div class="pvc-row is-{{ $item['status'] }}" wire:key="pvc-item-{{ $item['key'] }}" data-testid="ppf-preview-item" data-status="{{ $item['status'] }}">
                            @if($part === 'open' && $item['status'] !== 'pending')
                                <input type="checkbox" value="{{ $item['key'] }}" wire:model="previewSelected" aria-label="Select {{ $item['label'] }}">
                            @endif
                            <span class="pvc-pics">
                                @if($item['picture'])<img src="{{ $item['picture'] }}" alt="Artwork in the printing file" loading="lazy" onerror="this.replaceWith(Object.assign(document.createElement('i'),{textContent:'—'}))">@else<i>No picture</i>@endif
                                @if($item['candidate'])<img src="{{ $previewUrl($item['candidate']['key'], 'thumb') }}" alt="Progress Update preview" loading="lazy" onerror="this.replaceWith(Object.assign(document.createElement('i'),{textContent:'—'}))">@else<i>No preview</i>@endif
                            </span>
                            <span class="pvc-text">
                                <b>{{ $item['label'] }}</b>
                                <small>Print file: {{ $item['file_name'] }}</small>
                                @if($item['candidate'])<small>{{ $item['status'] === 'missing' ? 'Closest preview' : 'Preview' }}: {{ $item['candidate']['name'] }} · {{ $item['candidate']['reference'] }}@if($item['likeness'] !== null) · {{ $item['likeness'] }}% alike @endif</small>@endif
                                <span>{{ $item['reason'] }}</span>
                                @if($item['decision'] === 'confirmed')<span class="pvc-decided">Confirmed as the same artwork by {{ $item['decided_by'] }}</span>@endif
                                @if($item['decision'] === 'acknowledged')<span class="pvc-decided">Acknowledged by {{ $item['decided_by'] }}: {{ $item['decision_reason'] }}</span>@endif
                            </span>
                            <span class="pvc-badge is-{{ $item['status'] }}">{{ $labels[$item['status']] }}</span>
                            <span class="pvc-actions">
                                @if($item['picture'] && $item['status'] !== 'pending')<button type="button" class="btn btn-secondary ppf-btn" data-pvc-compare="{{ $item['key'] }}" data-label="{{ $item['label'] }}" data-file="{{ $item['file_name'] }}" data-picture="{{ $item['picture'] }}" data-candidate="{{ $item['candidate']['key'] ?? '' }}" data-settled="{{ $item['resolved'] ? 1 : 0 }}">Compare</button>@endif
                                @if($item['decision'])<button type="button" class="btn btn-secondary ppf-btn" wire:click="undoPreviewDecision('{{ $item['key'] }}')" wire:loading.attr="disabled">Undo</button>@endif
                            </span>
                        </div>
                    @endforeach
                    @if($part === 'open' && $c['open'] > 0)
                        <div class="pvc-ack">
                            <button type="button" class="btn btn-secondary ppf-btn" wire:click="selectOpenPreviews">Select all</button>
                            <input type="text" class="premium-input" maxlength="300" wire:model="previewReason" placeholder="Why is there no matching preview?" aria-label="Reason for going on without a matching preview">
                            <button type="button" class="btn btn-secondary ppf-btn" wire:click="acknowledgePreviews" wire:loading.attr="disabled" wire:target="acknowledgePreviews" data-testid="ppf-preview-acknowledge">Acknowledge selected</button>
                        </div>
                        @error('previewReason')<div class="ppf-error" role="alert">{{ $message }}</div>@enderror
                    @endif
                </details>
            @endforeach
        @endif
    </div>
</section>
