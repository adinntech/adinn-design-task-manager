@php
    $dash = html_entity_decode('&mdash;', ENT_QUOTES, 'UTF-8');
    $activeFilters = collect([$status, $zoho, $vertical, $mediaType, $designer])->filter(fn ($v) => $v !== '')->count();
    // Status pill per Operations status (Submission Job reference colours).
    $statusClass = [
        'received' => 'sj-st-new', 'submitted' => 'sj-st-new', 'under_review' => 'sj-st-review', 'resubmitted' => 'sj-st-resub',
        'correction_required' => 'sj-st-rework', 'hold' => 'sj-st-hold', 'approved' => 'sj-st-ok',
        'outsource_details_pending' => 'sj-st-out', 'outsource_pending' => 'sj-st-ok',
    ];
    $verticalIcon = [
        'fixtures' => '🛠️', 'outdoor' => '🌳', 'roadshow' => '🚌', 'signage' => '🪧',
        'pop_offsets' => '🖨️', 'media' => '📺', 'events_activations' => '🎉',
    ];
@endphp
<div class="ops sj" x-data="{ filtersOpen: false }">
    <header class="sj-head">
        <div class="sj-title">
            <h1>Submission Job</h1>
            <span class="sj-pill" data-testid="sj-incoming">{{ $incomingCount }} incoming</span>
        </div>
        <p>Manage and review incoming printing jobs submitted by the Designer Team.</p>
    </header>

    <section class="sj-card sj-filters" aria-label="Filters">
        <div class="sj-filters-head">
            <button type="button" class="sj-filters-title" @click="filtersOpen = !filtersOpen" :aria-expanded="filtersOpen" aria-controls="sjFilterGrid">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 6h10M18 6h2M4 12h4M12 12h8M4 18h12M20 18h0"/><circle cx="16" cy="6" r="2"/><circle cx="10" cy="12" r="2"/><circle cx="18" cy="18" r="2"/></svg>
                <span>Filters</span>
                @if($activeFilters)<span class="sj-filter-count">{{ $activeFilters }}</span>@endif
            </button>
            <button type="button" class="sj-clear" wire:click="clearFilters" wire:loading.attr="disabled" wire:target="clearFilters" @disabled(! $hasFilters)>Clear filters</button>
        </div>

        <div class="sj-filter-grid" id="sjFilterGrid" :class="filtersOpen && 'is-open'">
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
                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
                    <input id="sjZoho" type="search" wire:model.live.debounce.350ms="zoho" placeholder="Search Zoho Project Number" maxlength="100" autocomplete="off">
                </div>
            </div>

            <div class="sj-field">
                <label for="sjVertical">Vertical</label>
                <div class="sj-select">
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
                <div class="sj-combo" wire:ignore x-data="opsCombo({ value: $wire.$entangle('designer', true), options: @js(collect($options['designers'])->map(fn ($d) => [(string) $d['id'], $d['name']])->values()), allLabel: 'All designers', labelledby: 'sjDesignerLabel' })" x-bind="root">
                    @include('livewire.operations.partials.combo')
                </div>
            </div>

            <div class="sj-field">
                <label for="sjMedia">Media Type</label>
                <div class="sj-select">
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

    <section class="sj-card sj-jobs" wire:loading.class="is-loading" wire:target="status,zoho,vertical,mediaType,designer,search,setSearch,clearFilters,perPage,gotoPage,nextPage,previousPage">
        <div class="sj-jobs-head">
            <h2>Incoming Jobs</h2>
            <div class="sj-input sj-search">
                <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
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
                            <td data-label="Vertical"><span class="sj-vertical"><span aria-hidden="true">{{ $verticalIcon[$row['vertical']] ?? '▫️' }}</span>{{ $row['vertical_label'] }}</span></td>
                            <td data-label="Designer Name">{{ $row['designer']['name'] ?? $dash }}</td>
                            <td data-label="Media Type">{{ $row['media_type_label'] ?? $dash }}</td>
                            <td data-label="Campaign Date">{{ $row['requested_delivery_at'] ? \Illuminate\Support\Carbon::parse($row['requested_delivery_at'])->format('d M Y') : $dash }}</td>
                            <td data-label="Action"><a class="sj-view" href="{{ route('operations.submissions.show', $row['print_job_id']) }}" aria-label="View {{ $row['print_job_id'] }}">View</a></td>
                            <td data-label="Current Status"><span class="sj-status {{ $statusClass[$row['status']] ?? 'sj-st-new' }}">{{ $row['status_label'] }}</span></td>
                        </tr>
                    @empty
                        <tr class="sj-empty-row">
                            <td colspan="10">
                                <div class="sj-empty">
                                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M22 12h-6l-2 3h-4l-2-3H2"/><path d="M5.45 5.11 2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.45-6.89A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11z"/></svg>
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
