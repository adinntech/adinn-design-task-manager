@php
    $dash = html_entity_decode('&mdash;', ENT_QUOTES, 'UTF-8');
    $activeFilters = collect([$status, $zoho, $vertical, $mediaType, $designer, $group])->filter(fn ($v) => $v !== '')->count();
    // Status pill per Operations status (Submission Job reference colours).
    $statusClass = [
        'received' => 'sj-st-review', 'submitted' => 'sj-st-review', 'under_review' => 'sj-st-review', 'resubmitted' => 'sj-st-resub',
        'correction_required' => 'sj-st-rework', 'hold' => 'sj-st-hold', 'approved' => 'sj-st-ok',
        'outsource_details_pending' => 'sj-st-out', 'outsource_pending' => 'sj-st-ok',
    ];
@endphp
<div class="ops sj sjx" x-data="{ filtersOpen: false }">
    <header class="sj-head sjx-head">
        <div class="sj-title">
            <h1>Submission Jobs</h1>
            <span class="sj-pill" data-testid="sj-incoming">{{ $incomingCount }} incoming</span>
        </div>
        <p>Manage and review incoming printing jobs submitted by the Designer Team.</p>
    </header>

    {{-- Count cards (own verticals only). Total = every job listed here; each card filters the list to its status. --}}
    @php
        $statCards = [
            ['key' => 'total', 'status' => null, 'label' => 'Total', 'tone' => 'is-red', 'testid' => 'sj-card-total', 'title' => 'Show all jobs',
             'ico' => '<path d="m12.83 2.18a2 2 0 0 0-1.66 0L2.6 6.08a1 1 0 0 0 0 1.83l8.58 3.91a2 2 0 0 0 1.66 0l8.58-3.9a1 1 0 0 0 0-1.83Z"/><path d="m22 17.65-9.17 4.16a2 2 0 0 1-1.66 0L2 17.65"/><path d="m22 12.65-9.17 4.16a2 2 0 0 1-1.66 0L2 12.65"/>'],
            ['key' => 'yet_to_review', 'status' => 'under_review', 'label' => 'Yet to Review', 'tone' => 'is-amber', 'testid' => 'sj-card-yet', 'title' => 'Show jobs yet to review',
             'ico' => '<path d="M5 22h14"/><path d="M5 2h14"/><path d="M17 22v-4.172a2 2 0 0 0-.586-1.414L12 12l-4.414 4.414A2 2 0 0 0 7 17.828V22"/><path d="M7 2v4.172a2 2 0 0 0 .586 1.414L12 12l4.414-4.414A2 2 0 0 0 17 6.172V2"/>'],
            ['key' => 'hold', 'status' => 'hold', 'label' => 'Hold', 'tone' => 'is-hold', 'testid' => 'sj-card-hold', 'title' => 'Show jobs on hold',
             'ico' => '<circle cx="12" cy="12" r="10"/><line x1="10" x2="10" y1="15" y2="9"/><line x1="14" x2="14" y1="15" y2="9"/>'],
            ['key' => 'resubmitted', 'status' => 'resubmitted', 'label' => 'Resubmitted', 'tone' => 'is-violet', 'testid' => 'sj-card-resubmitted', 'title' => 'Show resubmitted jobs',
             'ico' => '<path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><path d="M12 12v6"/><path d="m15 15-3-3-3 3"/>'],
            // Rework: jobs sent back to the Designer for correction (operations_status correction_required), until resubmitted.
            ['key' => 'correction_required', 'status' => 'correction_required', 'label' => 'Rework', 'tone' => 'is-rework', 'testid' => 'sj-card-rework', 'title' => 'Show jobs sent for rework',
             'ico' => '<path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/>'],
        ];
    @endphp
    <section class="sjx-stats" aria-label="Job counts">
        @foreach($statCards as $c)
            @php
                $n = $cards[$c['key']];
                $on = $c['status'] === null ? ($status ?? '') === '' && $group === '' : ($status ?? '') === $c['status'];
                $share = $cards['total'] > 0 ? (int) round($n / $cards['total'] * 100) : 0;
            @endphp
            <button type="button" class="sjx-stat {{ $c['tone'] }} {{ $on ? 'is-active' : '' }}" aria-pressed="{{ $on ? 'true' : 'false' }}" title="{{ $c['title'] }}"
                    @if($c['status'] === null) wire:click="clearFilters" @else wire:click="showStatus('{{ $c['status'] }}')" @endif>
                <span class="sjx-stat-ico"><svg viewBox="0 0 24 24" aria-hidden="true">{!! $c['ico'] !!}</svg></span>
                <span class="sjx-stat-body">
                    <b data-count="{{ $n }}" data-testid="{{ $c['testid'] }}">{{ $n }}</b><small>{{ $c['label'] }}</small>
                    @if($c['status'] !== null)
                        <span class="sjx-stat-bar" aria-hidden="true"><i style="--x-share: {{ $share }}%"></i></span>
                    @endif
                </span>
            </button>
        @endforeach
    </section>

    {{-- Printing and collection cards (approved jobs): each lists its jobs in the table below. --}}
    @php
        $groupCards = [
            'in_house' => ['tone' => 'is-blue', 'testid' => 'sj-card-in-house',
                'ico' => '<path d="M15 21v-8a1 1 0 0 0-1-1h-4a1 1 0 0 0-1 1v8"/><path d="M3 10a2 2 0 0 1 .709-1.528l7-5.999a2 2 0 0 1 2.582 0l7 5.999A2 2 0 0 1 21 10v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/>'],
            'outsource' => ['tone' => 'is-cyan', 'testid' => 'sj-card-outsource',
                'ico' => '<path d="M14 18V6a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2v11a1 1 0 0 0 1 1h2"/><path d="M15 18H9"/><path d="M19 18h2a1 1 0 0 0 1-1v-3.65a1 1 0 0 0-.22-.624l-3.48-4.35A1 1 0 0 0 17.52 8H14"/><circle cx="17" cy="18" r="2"/><circle cx="7" cy="18" r="2"/>'],
            'yet_to_collect' => ['tone' => 'is-grey', 'testid' => 'sj-card-yet-to-collect',
                'ico' => '<path d="M11 21.73a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73z"/><path d="M12 22V12"/><path d="m3.3 7 8.7 5 8.7-5"/>'],
            'partial' => ['tone' => 'is-orange', 'testid' => 'sj-card-partial',
                'ico' => '<path d="M21 10V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l2-1.14"/><path d="m7.5 4.27 9 5.15"/><path d="M3.29 7 12 12l8.71-5"/><path d="M12 22V12"/><path d="M16 17h6"/>'],
            'full' => ['tone' => 'is-green', 'testid' => 'sj-card-full',
                'ico' => '<path d="m16 16 2 2 4-4"/><path d="M21 10V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l2-1.14"/><path d="m7.5 4.27 9 5.15"/><path d="M3.29 7 12 12l8.71-5"/><path d="M12 22V12"/>'],
        ];
    @endphp
    <section class="sjx-stats sjx-stats-print" aria-label="Printing and collection" data-testid="sj-group-cards">
        @foreach($groupCards as $key => $c)
            @php $on = $group === $key; @endphp
            <button type="button" class="sjx-stat {{ $c['tone'] }} {{ $on ? 'is-active' : '' }}" aria-pressed="{{ $on ? 'true' : 'false' }}" title="Show {{ strtolower($groups[$key]) }} jobs"
                    wire:click="showGroup('{{ $key }}')">
                <span class="sjx-stat-ico"><svg viewBox="0 0 24 24" aria-hidden="true">{!! $c['ico'] !!}</svg></span>
                <span class="sjx-stat-body">
                    <b data-count="{{ $cards[$key] }}" data-testid="{{ $c['testid'] }}">{{ $cards[$key] }}</b><small>{{ $groups[$key] }}</small>
                </span>
            </button>
        @endforeach
    </section>

    {{-- Filters --}}
    <section class="sj-card sjx-filter-card" aria-label="Filters">
        <div class="sjx-card-head">
            <button type="button" class="sjx-filters-title" @click="filtersOpen = !filtersOpen" :aria-expanded="filtersOpen" aria-controls="sjFilterGrid">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10 20a1 1 0 0 0 .553.895l2 1A1 1 0 0 0 14 21v-7a2 2 0 0 1 .517-1.341L21.74 4.67A1 1 0 0 0 21 3H3a1 1 0 0 0-.742 1.67l7.225 7.989A2 2 0 0 1 10 14z"/></svg>
                <span>Filters</span>
                @if($activeFilters)<span class="sj-filter-count">{{ $activeFilters }}</span>@endif
            </button>
            <button type="button" class="sj-clear" wire:click="clearFilters" wire:loading.attr="disabled" wire:target="clearFilters" @disabled(! $hasFilters)><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/></svg>Clear Filters</button>
        </div>
        <div class="sjx-filters" id="sjFilterGrid" role="group" aria-label="Filters" :class="filtersOpen && 'is-open'">
            <div class="sj-field">
                <label for="sjStatus">Status</label>
                <div class="sj-select">
                    <select id="sjStatus" wire:model.live="status">
                        <option value="">All statuses</option>
                        @foreach($options['statuses'] as $key => $label)
                            <option value="{{ $key }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
            </div>

            <div class="sj-field">
                <label for="sjZoho">Zoho Project Number</label>
                <div class="sj-input">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>
                    <input id="sjZoho" type="search" wire:model.live.debounce.350ms="zoho" placeholder="Search Zoho Project Number" maxlength="100" autocomplete="off">
                </div>
            </div>

            <div class="sj-field">
                <label for="sjVertical">Vertical</label>
                <div class="sj-select og-has-ico {{ $vertical !== '' ? 'is-picked' : '' }}">
                    @include('operations.partials.vertical-icon', ['v' => $vertical])
                    <select id="sjVertical" wire:model.live="vertical">
                        <option value="">All verticals</option>
                        @foreach($options['verticals'] as $key => $label)
                            <option value="{{ $key }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
            </div>

            <div class="sj-field">
                <label id="sjDesignerLabel">Designer</label>
                <div class="sj-combo og-ico-user" wire:ignore x-data="opsCombo({ value: $wire.$entangle('designer', true), options: @js(collect($options['designers'])->map(fn ($d) => [(string) $d['id'], $d['name']])->values()), allLabel: 'All designers', labelledby: 'sjDesignerLabel' })" x-bind="root">
                    @include('livewire.operations.partials.combo')
                </div>
            </div>

            <div class="sj-field">
                <label for="sjMedia">Media Type</label>
                <div class="sj-select og-ico-layers">
                    <select id="sjMedia" wire:model.live="mediaType">
                        <option value="">All media types</option>
                        @foreach($options['media_types'] as $key => $label)
                            <option value="{{ $key }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
        </div>
    </section>

    @if($filterError)
        <div class="sj-alert" role="alert">{{ $filterError }} The filter was cleared.</div>
    @endif

    <section class="sj-card sj-jobs sjx-panel" wire:loading.class="is-loading" wire:target="status,zoho,vertical,mediaType,designer,search,setSearch,clearFilters,perPage,gotoPage,nextPage,previousPage">
        <div class="sjx-bar">
            <h2>{{ $group !== '' ? $groups[$group] : 'Incoming Jobs' }}</h2>
            <div class="sj-input sj-search">
                <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>
                <input type="search" wire:model.live.debounce.400ms="search" placeholder="Search Task ID, Print ID or client" aria-label="Search by Task ID, Print ID, Zoho Project Number or client" maxlength="100" autocomplete="off">
            </div>
        </div>

        <div class="sj-table-wrap">
            <table class="sj-table">
                <thead>
                    <tr>
                        <th>Task ID</th>
                        <th>Print ID</th>
                        <th>Zoho Project Number</th>
                        <th>Client</th>
                        <th>Vertical</th>
                        <th>Designer Name</th>
                        <th>Media Type</th>
                        <th>Campaign Date</th>
                        <th>Action</th>
                        <th>Current Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($rows as $row)
                        <tr wire:key="sub-{{ $row['id'] }}">
                            <td class="sj-strong" data-label="Task ID">{{ $row['print_job_id'] }}</td>
                            <td class="sj-mono" data-label="Print ID">{{ $row['print_id'] }}</td>
                            <td class="sj-mono" data-label="Zoho Project Number">{{ $row['zoho_project_number'] ?: $dash }}</td>
                            <td data-label="Client">{{ $row['client'] ?: $dash }}</td>
                            <td data-label="Vertical"><span class="sj-vertical og-vpill og-v-{{ $row['vertical'] }}">@include('operations.partials.vertical-icon', ['v' => $row['vertical']]){{ $row['vertical_label'] }}</span></td>
                            <td data-label="Designer Name">{{ $row['designer']['name'] ?? $dash }}</td>
                            <td data-label="Media Type">{{ $row['media_type_label'] ?? $dash }}</td>
                            <td data-label="Campaign Date">@if($row['requested_delivery_at'])<span class="sj-date"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M8 2v4"/><path d="M16 2v4"/><rect width="18" height="18" x="3" y="4" rx="2"/><path d="M3 10h18"/></svg>{{ \Illuminate\Support\Carbon::parse($row['requested_delivery_at'])->format('d M Y') }}</span>@else{{ $dash }}@endif</td>
                            <td data-label="Action">@if($row['inhouse_project'] ?? false)<span class="sj-proj" title="In-house Project: BD sends it straight to Printing, so there is no Operations review" data-testid="sj-inhouse-project">In-house Project</span>@else<a class="sj-view" href="{{ route('operations.submissions.show', $row['print_job_id']) }}" aria-label="View {{ $row['print_job_id'] }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2.062 12.348a1 1 0 0 1 0-.696 10.75 10.75 0 0 1 19.876 0 1 1 0 0 1 0 .696 10.75 10.75 0 0 1-19.876 0"/><circle cx="12" cy="12" r="3"/></svg>View</a>@endif</td>
                            <td data-label="Current Status"><span class="sj-status {{ $statusClass[($row['rereview'] ?? false) ? 'resubmitted' : $row['status']] ?? 'sj-st-new' }}">{{ $row['status_label'] }}</span></td>
                        </tr>
                    @empty
                        <tr class="sj-empty-row">
                            <td colspan="10">
                                <div class="sj-empty">
                                    <svg viewBox="0 0 24 24" aria-hidden="true"><polyline points="22 12 16 12 14 15 10 15 8 12 2 12"/><path d="M5.45 5.11 2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.45-6.89A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11z"/></svg>
                                    @if($hasFilters)
                                        <strong>No jobs match these filters.</strong>
                                        <span>Try another status, vertical, designer or media type, or <button type="button" wire:click="clearFilters">clear all filters</button>.</span>
                                    @elseif($options['verticals'] === [])
                                        <strong>No verticals are assigned to your account yet.</strong>
                                        <span>Ask an Admin to add your verticals in Operation Onboarding. Jobs appear here automatically after that.</span>
                                    @else
                                        <strong>No incoming jobs yet.</strong>
                                        <span>Jobs that Designers move to Operations in {{ implode(', ', $options['verticals']) }} will appear here.</span>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{-- Skeleton shown while a filter, search or page change is loading. --}}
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
