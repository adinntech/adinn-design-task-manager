@php
    $dash = html_entity_decode('&mdash;', ENT_QUOTES, 'UTF-8');
    $activeFilters = collect([$zoho, $vertical, $mediaType, $designer])->filter(fn ($v) => $v !== '')->count();
@endphp
<div class="ops sj rw" x-data="{ filtersOpen: false }">
    <header class="sj-head">
        <div class="sj-title">
            <h1>Rework</h1>
            <span class="sj-pill" data-testid="rw-open">{{ $openCount }} with Designers</span>
        </div>
        <p>Jobs sent back to the Designer for correction. Once a job is resolved and approved, it moves to Approved Jobs.</p>
    </header>

    <section class="sj-card sj-filters" aria-label="Filters">
        <div class="sj-filters-head">
            <button type="button" class="sj-filters-title" @click="filtersOpen = !filtersOpen" :aria-expanded="filtersOpen" aria-controls="rwFilterGrid">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 6h10M18 6h2M4 12h4M12 12h8M4 18h12M20 18h0"/><circle cx="16" cy="6" r="2"/><circle cx="10" cy="12" r="2"/><circle cx="18" cy="18" r="2"/></svg>
                <span>Filters</span>
                @if($activeFilters)<span class="sj-filter-count">{{ $activeFilters }}</span>@endif
            </button>
            <button type="button" class="sj-clear" wire:click="clearFilters" wire:loading.attr="disabled" wire:target="clearFilters" @disabled(! $hasFilters)>Clear filters</button>
        </div>

        <div class="sj-filter-grid rw-filter-grid" id="rwFilterGrid" :class="filtersOpen && 'is-open'">
            <div class="sj-field">
                <label for="rwZoho">Zoho Project Number</label>
                <div class="sj-input">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
                    <input id="rwZoho" type="search" wire:model.live.debounce.350ms="zoho" placeholder="Search Zoho Project Number" maxlength="100" autocomplete="off">
                </div>
            </div>
            <div class="sj-field">
                <label for="rwVertical">Vertical</label>
                <div class="sj-select">
                    <select id="rwVertical" wire:model.live="vertical">
                        <option value="">All verticals</option>
                        @foreach($options['verticals'] as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                    </select>
                </div>
            </div>
            <div class="sj-field">
                <label id="rwDesignerLabel">Designer</label>
                <div class="sj-combo" wire:ignore x-data="opsCombo({ value: $wire.$entangle('designer', true), options: @js(collect($options['designers'])->map(fn ($d) => [(string) $d['id'], $d['name']])->values()), allLabel: 'All designers', labelledby: 'rwDesignerLabel' })" x-bind="root">
                    @include('livewire.operations.partials.combo')
                </div>
            </div>
            <div class="sj-field">
                <label for="rwMedia">Media Type</label>
                <div class="sj-select">
                    <select id="rwMedia" wire:model.live="mediaType">
                        <option value="">All media types</option>
                        @foreach($options['media_types'] as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                    </select>
                </div>
            </div>
        </div>
    </section>

    @if($filterError)
        <div class="sj-alert" role="alert">{{ $filterError }} The filter was cleared.</div>
    @endif

    <section class="sj-card sj-jobs" wire:loading.class="is-loading" wire:target="zoho,vertical,mediaType,designer,search,clearFilters,perPage,gotoPage,nextPage,previousPage">
        <div class="sj-jobs-head">
            <h2>Rework Jobs</h2>
            <div class="sj-input sj-search">
                <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
                <input type="search" wire:model.live.debounce.400ms="search" placeholder="Search Task ID, Print ID or client" aria-label="Search by Task ID, Print ID, Zoho Project Number or client" maxlength="100" autocomplete="off">
            </div>
        </div>

        <div class="sj-table-wrap">
            <table class="sj-table rw-table">
                <thead>
                    <tr>
                        <th>Task ID / Print ID</th>
                        <th>Zoho Project Number</th>
                        <th>Client Name</th>
                        <th>Production Method</th>
                        <th>Rework Round</th>
                        <th>Correction Details &amp; Stage</th>
                        <th>Assigned Designer</th>
                        <th>Date of Rework</th>
                        <th>Rework Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($rows as $row)
                        <tr wire:key="rw-{{ $row['id'] }}">
                            <td data-label="Task ID / Print ID"><b class="sj-strong">{{ $row['task_id'] }}</b><small class="rw-time">{{ $row['print_id'] }}</small></td>
                            <td class="sj-mono" data-label="Zoho Project Number">{{ $row['zoho_project_number'] ?: $dash }}</td>
                            <td data-label="Client Name">{{ $row['client'] ?: $dash }}</td>
                            <td data-label="Production Method">{{ $row['method'] ?? $dash }}</td>
                            <td data-label="Rework Round"><span class="rw-round">Rework {{ $row['round'] }}</span></td>
                            @php
                                // Short note: one line per stage with its reasons; the full detail is in the tooltip and on View.
                                $byStage = collect($row['corrections'])->groupBy(fn ($c) => $c['stage_no'] ? 'Stage '.$c['stage_no'] : $c['stage']);
                                $fullNote = collect($row['corrections'])->map(fn ($c) => ($c['stage_no'] ? 'Stage '.$c['stage_no'] : $c['stage']).': '.$c['reason'].($c['remark'] ? ' ('.$c['remark'].')' : ''))->join("\n");
                                $issues = count($row['corrections']);
                            @endphp
                            <td data-label="Correction Details" class="rw-corrections">
                                <div class="rw-note" title="{{ $fullNote }}" data-testid="rw-note">
                                    <strong>{{ $issues }} {{ $issues === 1 ? 'issue' : 'issues' }} &middot; {{ $byStage->count() }} {{ $byStage->count() === 1 ? 'stage' : 'stages' }}</strong>
                                    @foreach($byStage->take(3) as $label => $items)
                                        <span class="rw-note-line"><span class="rw-stage">{{ $label }}</span>{{ \Illuminate\Support\Str::limit($items->pluck('reason')->unique()->join(', '), 48) }}</span>
                                    @endforeach
                                    @if($byStage->count() > 3)<span class="rw-note-more">+{{ $byStage->count() - 3 }} more {{ $byStage->count() - 3 === 1 ? 'stage' : 'stages' }}</span>@endif
                                </div>
                            </td>
                            <td data-label="Assigned Designer">{{ $row['designer'] ?? $dash }}</td>
                            <td data-label="Date of Rework">{{ $row['date']?->format('d M Y') }}<small class="rw-time">{{ $row['date']?->format('h:i A') }}</small></td>
                            <td data-label="Rework Status"><span class="sj-status sj-st-{{ $row['status']['tone'] }}">{{ $row['status']['label'] }}</span></td>
                            <td data-label="Actions"><a class="sj-view" href="{{ $row['view_url'] }}" aria-label="View {{ $row['task_id'] }}">View</a></td>
                        </tr>
                    @empty
                        <tr class="sj-empty-row">
                            <td colspan="10">
                                <div class="sj-empty">
                                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 12a9 9 0 0 1 15.5-6.2L21 8"/><path d="M21 3v5h-5"/><path d="M21 12a9 9 0 0 1-15.5 6.2L3 16"/><path d="M3 21v-5h5"/></svg>
                                    @if($hasFilters || $search !== '')
                                        <strong>No rework jobs match these filters.</strong>
                                        <span>Try another filter, or <button type="button" wire:click="clearFilters">clear all filters</button>.</span>
                                    @else
                                        <strong>No rework jobs yet.</strong>
                                        <span>Jobs marked for correction in Job Review appear here, grouped by rework round.</span>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="sj-skeleton" aria-hidden="true">
            @for($i = 0; $i < 5; $i++)<div class="sj-skeleton-row"><span></span><span></span><span></span><span></span><span></span><span></span></div>@endfor
        </div>

        @if($paginator->total() > 0)
            <nav class="sj-pager" aria-label="Pagination">
                <span class="sj-showing" aria-live="polite">Showing {{ $paginator->firstItem() }}&ndash;{{ $paginator->lastItem() }} of {{ $paginator->total() }} {{ $paginator->total() === 1 ? 'record' : 'records' }}</span>
                <div class="sj-pager-right">
                    <label class="sj-rows">Rows per page
                        <span class="sj-select sj-select-sm">
                            <select wire:model.live="perPage" aria-label="Rows per page">
                                @foreach($perPageOptions as $n)<option value="{{ $n }}">{{ $n }}</option>@endforeach
                            </select>
                        </span>
                    </label>
                    @php
                        $last = $paginator->lastPage();
                        $current = $paginator->currentPage();
                        $start = max(1, min($current - 2, $last - 4));
                        $end = min($last, $start + 4);
                    @endphp
                    <div class="sj-pages">
                        <button type="button" class="sj-page-nav" wire:click="previousPage" @disabled($paginator->onFirstPage())><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m15 6-6 6 6 6"/></svg>Previous</button>
                        @for($p = $start; $p <= $end; $p++)
                            <button type="button" wire:click="gotoPage({{ $p }})" class="sj-page {{ $p === $current ? 'is-current' : '' }}" @if($p === $current) aria-current="page" @endif>{{ $p }}</button>
                        @endfor
                        <button type="button" class="sj-page-nav" wire:click="nextPage" @disabled(! $paginator->hasMorePages())>Next<svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg></button>
                    </div>
                </div>
            </nav>
        @endif
    </section>
</div>
