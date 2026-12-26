@php
    $dash = html_entity_decode('&mdash;', ENT_QUOTES, 'UTF-8');
    $activeFilters = collect([$zoho, $vertical, $mediaType, $designer])->filter(fn ($v) => $v !== '')->count();
@endphp
<div class="ops sj rw sjx" x-data="{ filtersOpen: false }">
    <header class="sj-head sjx-head">
        <div class="sj-title">
            <h1>Rework</h1>
            <span class="sj-pill" data-testid="rw-open">{{ $openCount }} with Designers</span>
        </div>
        <p>Jobs sent back to the Designer for correction. Once a job is resolved and approved, it moves to Approved Jobs.</p>
    </header>

    <section class="sj-card sj-filters sjx-filter-card" aria-label="Filters">
        <div class="sj-filters-head sjx-card-head">
            <button type="button" class="sj-filters-title sjx-filters-title" @click="filtersOpen = !filtersOpen" :aria-expanded="filtersOpen" aria-controls="rwFilterGrid">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 4h18l-7 8.5V19l-4 2v-8.5z"/></svg>
                <span>Filters</span>
                @if($activeFilters)<span class="sj-filter-count">{{ $activeFilters }}</span>@endif
            </button>
            <button type="button" class="sj-clear" wire:click="clearFilters" wire:loading.attr="disabled" wire:target="clearFilters" @disabled(! $hasFilters)><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 11a8 8 0 1 0-2.3 5.7"/><path d="M20 4v7h-7"/></svg>Clear filters</button>
        </div>

        <div class="sj-filter-grid rw-filter-grid sjx-filters" id="rwFilterGrid" role="group" aria-label="Filters" :class="filtersOpen && 'is-open'">
            <div class="sj-field">
                <label for="rwZoho">Zoho Project Number</label>
                <div class="sj-input">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
                    <input id="rwZoho" type="search" wire:model.live.debounce.350ms="zoho" placeholder="Search Zoho Project Number" maxlength="100" autocomplete="off">
                </div>
            </div>
            <div class="sj-field">
                <label for="rwVertical">Vertical</label>
                <div class="sj-select og-has-ico {{ $vertical !== '' ? 'is-picked' : '' }}">
                    @include('operations.partials.vertical-icon', ['v' => $vertical])
                    <select id="rwVertical" wire:model.live="vertical">
                        <option value="">All verticals</option>
                        @foreach($options['verticals'] as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                    </select>
                </div>
            </div>
            <div class="sj-field">
                <label id="rwDesignerLabel">Designer</label>
                <div class="sj-combo og-ico-user" wire:ignore x-data="opsCombo({ value: $wire.$entangle('designer', true), options: @js(collect($options['designers'])->map(fn ($d) => [(string) $d['id'], $d['name']])->values()), allLabel: 'All designers', labelledby: 'rwDesignerLabel' })" x-bind="root">
                    @include('livewire.operations.partials.combo')
                </div>
            </div>
            <div class="sj-field">
                <label for="rwMedia">Media Type</label>
                <div class="sj-select og-ico-layers">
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

    <section class="sj-card sj-jobs sjx-panel" wire:loading.class="is-loading" wire:target="zoho,vertical,mediaType,designer,search,clearFilters,perPage,gotoPage,nextPage,previousPage">
        <div class="sj-jobs-head sjx-bar">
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
                        <th>Rework Deadline</th>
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
                            <td data-label="Production Method">@if($row['method'] ?? null)<span class="rw-method {{ $row['method'] === 'Outsource' ? 'is-out' : 'is-in' }}">@if($row['method'] === 'Outsource')<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 18V6a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2v11a1 1 0 0 0 1 1h2"/><path d="M15 18H9"/><path d="M19 18h2a1 1 0 0 0 1-1v-3.65a1 1 0 0 0-.22-.624l-3.48-4.35A1 1 0 0 0 17.52 8H14"/><circle cx="17" cy="18" r="2"/><circle cx="7" cy="18" r="2"/></svg>@else<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 9V3h12v6"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8" rx="1"/></svg>@endif{{ $row['method'] }}</span>@else{{ $dash }}@endif</td>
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
                            <td data-label="Rework Deadline">@if($row['deadline'] ?? null)<span class="rw-dl {{ $row['status']['label'] === 'With Designer' && $row['deadline']->isPast() ? 'is-late' : '' }}" data-testid="rw-deadline" title="Rework Deadline"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M8 2v4"/><path d="M16 2v4"/><rect width="18" height="18" x="3" y="4" rx="2"/><path d="M3 10h18"/></svg>{{ $row['deadline']->format('d M Y') }}</span><small class="rw-time">{{ $row['deadline']->format('h:i A') }}</small>@else{{ html_entity_decode('&mdash;', ENT_QUOTES, 'UTF-8') }}@endif<small class="rw-sent" data-testid="rw-sent">Sent {{ $row['date']?->format('d M Y, h:i A') }}</small></td>
                            <td data-label="Rework Status"><span class="sj-status sj-st-{{ $row['status']['tone'] }}">{{ $row['status']['label'] }}</span></td>
                            <td data-label="Actions"><a class="sj-view" href="{{ $row['view_url'] }}" aria-label="View {{ $row['task_id'] }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2.062 12.348a1 1 0 0 1 0-.696 10.75 10.75 0 0 1 19.876 0 1 1 0 0 1 0 .696 10.75 10.75 0 0 1-19.876 0"/><circle cx="12" cy="12" r="3"/></svg>View</a></td>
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
