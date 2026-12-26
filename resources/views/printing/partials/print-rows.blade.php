{{--
    Print Details rows extracted by the Designer (design_tasks.print_detail_rows), on the Printing job page.
    $rows: PrintingWorkflowService::printRows() (keyed by row number). $pick: true in the Printing complete
    dialog: every row has a tick box (all ticked by default) and the totals follow the ticks; the server
    works out the quantity and Sq. Ft. again from the ticked rows.
--}}
@php
    $pick = $pick ?? false;
    $fmt = fn ($n) => rtrim(rtrim(number_format((float) $n, 2, '.', ','), '0'), '.');
    $groups = collect($rows)->groupBy(fn ($r) => $r['section'] !== '' ? $r['section'] : ($r['print_type'] !== '' ? $r['print_type'] : '—'));
    $total = round(collect($rows)->sum('sq_ft'), 2);
@endphp
<div class="pt-rows{{ $pick ? ' is-pick' : '' }}" data-testid="{{ $pick ? 'pt-rows-pick' : 'pt-rows' }}">
    @unless($pick)
        <h3 class="pt-rows-head">Print Details <span class="bda-count">{{ count($rows) }}</span></h3>
    @endunless
    <div class="pt-rows-wrap">
        <table class="pt-rows-table">
            <thead>
                <tr>
                    @if($pick)<th class="pt-rows-tick"><input type="checkbox" aria-label="Tick every artwork" :checked="picked.length === prows.length" @change="picked = $event.target.checked ? prows.map(r => String(r.k)) : []" data-testid="pt-rows-all"></th>@endif
                    <th>S.No</th><th>File Name</th><th>Print Type</th><th class="is-num">Width (in)</th><th class="is-num">Height (in)</th><th class="is-num">Sq. Ft.</th>
                </tr>
            </thead>
            <tbody>
                @foreach($rows as $k => $r)
                    <tr @if($pick) :class="! picked.includes('{{ $k }}') && 'is-off'" @endif data-testid="pt-row">
                        @if($pick)<td class="pt-rows-tick"><input type="checkbox" name="printed_rows[]" value="{{ $k }}" x-model="picked" aria-label="Printed: {{ $r['file_name'] ?: 'artwork '.($k + 1) }}" data-testid="pt-row-tick"></td>@endif
                        <td>{{ $r['sno'] !== '' ? $r['sno'] : $k + 1 }}</td>
                        <td class="pt-rows-name" title="{{ $r['file_name'] }}">{{ $r['file_name'] ?: '—' }}</td>
                        <td>{{ $r['print_type'] ?: '—' }}</td>
                        <td class="is-num">{{ $r['width'] !== null ? $fmt($r['width']) : '—' }}</td>
                        <td class="is-num">{{ $r['height'] !== null ? $fmt($r['height']) : '—' }}</td>
                        <td class="is-num"><b>{{ number_format($r['sq_ft'], 2) }}</b></td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot>
                @unless($pick)
                    @if($groups->count() > 1)
                        @foreach($groups as $name => $g)
                            <tr class="pt-rows-sub"><td colspan="5">{{ $name }} &middot; {{ $g->count() }} artwork(s)</td><td class="is-num">{{ number_format($g->sum('sq_ft'), 2) }}</td></tr>
                        @endforeach
                    @endif
                    <tr class="pt-rows-total"><td colspan="5">Grand total ({{ count($rows) }} artwork(s))</td><td class="is-num" data-testid="pt-rows-total">{{ number_format($total, 2) }}</td></tr>
                @else
                    <tr class="pt-rows-total"><td colspan="6">Printed: <span x-text="picked.length">{{ count($rows) }}</span> of {{ count($rows) }} artwork(s)</td><td class="is-num" data-testid="pt-rows-picked-sqft" x-text="pickedSq()">{{ number_format($total, 2) }}</td></tr>
                @endunless
            </tfoot>
        </table>
    </div>
</div>
