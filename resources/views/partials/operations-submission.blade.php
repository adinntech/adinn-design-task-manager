{{--
    What the Designer submitted with "Move to Operations": read-only, from saved data only (DesignerSubmissionRecord).
    Expects $task, or $sub: a record kept from an earlier handover. A value an older task never had is shown as not recorded.
--}}
@php
    $sub ??= app(\App\Services\Operations\DesignerSubmissionRecord::class)->for($task);
    $checkLabels = ['matched' => 'Matched', 'mismatch' => 'Mismatch', 'missing' => 'Missing Preview', 'review' => 'Needs Review'];
    $decisions = ['confirmed' => 'Confirmed as the same artwork', 'acknowledged' => 'Accepted without a matching preview'];
@endphp
<style>
    .ops-sub{display:grid;gap:14px;margin:0 0 16px;font-size:12px;color:#344054}
    .ops-sub section{border:1px solid #e4e7ec;border-radius:12px;background:#fff;min-width:0}
    .ops-sub-head{display:flex;align-items:center;justify-content:space-between;gap:6px 12px;flex-wrap:wrap;padding:10px 14px;border-bottom:1px solid #eef0f3;background:#f9fafb;border-radius:12px 12px 0 0}
    .ops-sub-head h3{margin:0;font-size:13px;font-weight:850;color:#101828}.ops-sub-head span{font-size:11px;font-weight:700;color:#475467}
    .ops-sub-body{padding:12px 14px}
    .ops-sub dl{display:grid;grid-template-columns:repeat(auto-fill,minmax(210px,1fr));gap:12px 18px;margin:0}
    .ops-sub dl>div{min-width:0}.ops-sub dl>.is-wide{grid-column:1/-1}
    .ops-sub dt{font-size:11px;font-weight:700;color:#667085}.ops-sub dd{margin:2px 0 0;font-weight:700;color:#101828;overflow-wrap:anywhere;white-space:pre-line}
    .ops-sub dd.is-none,.ops-sub-none{font-weight:500;color:#667085}
    .ops-sub-none{margin:0;font-size:12px}
    .ops-sub-stages{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,330px),1fr));gap:16px 24px}
    .ops-sub-stage h4{margin:0;font-size:12px;font-weight:800;color:#101828}.ops-sub-stage>p{margin:2px 0 6px;font-size:11px;color:#667085}
    .ops-sub ul{list-style:none;margin:0;padding:0}
    .ops-sub-opt{display:flex;align-items:flex-start;gap:9px;padding:5px 0;line-height:1.45;overflow-wrap:anywhere}
    .ops-sub-box{flex:0 0 17px;width:17px;height:17px;border:1.5px solid #98a2b3;border-radius:5px;background:#fff}
    .ops-sub-opt.is-on .ops-sub-box{border-color:#067647;background:#067647}.ops-sub-box svg{display:block;width:100%;height:100%;fill:none;stroke:#fff;stroke-width:3;stroke-linecap:round;stroke-linejoin:round}
    .ops-sub-opt.is-on{color:#101828;font-weight:600}.ops-sub-opt:not(.is-on){color:#667085}.ops-sub-opt em{font-style:normal;font-size:11px;font-weight:700;color:#b42318;white-space:nowrap}
    .ops-sub-table{overflow-x:auto;margin-top:12px}
    .ops-sub table{width:100%;min-width:620px;border-collapse:collapse;font-size:12px}
    .ops-sub th{padding:7px 8px;text-align:left;font-size:11px;font-weight:700;color:#475467;border-bottom:1px solid #e4e7ec}.ops-sub td{padding:8px;border-bottom:1px solid #f0f1f4;vertical-align:top;overflow-wrap:anywhere}
    .ops-sub .is-num{text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap}.ops-sub td small{display:block;color:#667085}
    .ops-sub-file td{font-weight:800;color:#344054;background:#f9fafb}.ops-sub-total td{font-weight:850;color:#101828;border-bottom:0}
    .ops-sub-list>li{padding:10px 0;border-top:1px solid #f0f1f4;overflow-wrap:anywhere}.ops-sub-list>li:first-child{padding-top:0;border-top:0}.ops-sub-list>li:last-child{padding-bottom:0}
    .ops-sub-list b{color:#101828}.ops-sub-list p{margin:3px 0 0;white-space:pre-line}
    .ops-sub-tag{display:inline-block;margin-left:6px;padding:2px 8px;border-radius:999px;font-size:10px;font-weight:800;background:#d1e9ff;color:#1849a9}
    .ops-sub-tag.is-matched{background:#d1fadf;color:#05603a}.ops-sub-tag.is-mismatch{background:#fef0c7;color:#93370d}.ops-sub-tag.is-missing{background:#fee4e2;color:#912018}
</style>
<div class="ops-sub" data-testid="ops-submission">
    <section>
        <div class="ops-sub-head"><h3>Submission details</h3></div>
        <div class="ops-sub-body">
            <dl>
                @foreach($sub['details'] as $label => $value)
                    <div @class(['is-wide' => $label === 'Handover Note'])><dt>{{ $label }}</dt><dd @class(['is-none' => blank($value)])>{{ filled($value) ? $value : 'Not recorded' }}</dd></div>
                @endforeach
            </dl>
        </div>
    </section>

    <section data-testid="ops-submission-checklist">
        <div class="ops-sub-head"><h3>Verification checklist</h3>@if($sub['boxes'])<span>{{ $sub['ticked'] }} of {{ $sub['boxes'] }} selected</span>@endif</div>
        <div class="ops-sub-body">
            @if($sub['stages'] === [])
                <p class="ops-sub-none">No checklist answers are saved for this task. It was moved without the checklist.</p>
            @else
                <div class="ops-sub-stages">
                    @foreach($sub['stages'] as $stage)
                        <div class="ops-sub-stage">
                            <h4>{{ $loop->iteration }}. {{ $stage['label'] }}</h4>
                            <p>{{ $stage['saved_at'] ? 'Saved '.$stage['saved_at'].($stage['saved_by'] ? ' by '.$stage['saved_by'] : '') : 'Not saved' }}</p>
                            <ul>
                                @foreach($stage['options'] as $option)
                                    @php($on = $option['answer'] === 'verified')
                                    <li @class(['ops-sub-opt', 'is-on' => $on]) data-option="{{ $option['key'] }}" data-answer="{{ $option['answer'] ?? 'none' }}">
                                        <span class="ops-sub-box" role="img" aria-label="{{ $on ? 'Selected' : 'Not selected' }}">@if($on)<svg viewBox="0 0 24 24" aria-hidden="true"><path d="m5.5 12.5 4 4L18.5 8"/></svg>@endif</span>
                                        <span>{{ $option['label'] }} @unless($on)<em>{{ $option['answer'] === null ? 'Not answered' : 'Not selected' }}</em>@endunless</span>
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>
    </section>

    <section data-testid="ops-submission-print">
        <div class="ops-sub-head"><h3>Print Details</h3>@if($sub['rows'])<span>{{ ($n = array_sum(array_map('count', $sub['rows']))).' '.($n === 1 ? 'artwork' : 'artworks') }} · {{ $sub['total'] }} sq.ft</span>@endif</div>
        <div class="ops-sub-body">
            @if($sub['print'])
                <dl>
                    @foreach($sub['print'] as $label => $value)<div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>@endforeach
                </dl>
            @elseif(! $sub['rows'])
                <p class="ops-sub-none">No print details are saved for this task.</p>
            @endif
            @if($sub['rows'])
                <div class="ops-sub-table" tabindex="0" role="region" aria-label="Print Details table">
                    <table>
                        <thead><tr><th>S.No</th><th>File Name</th><th>Print Type</th><th class="is-num">Width (in)</th><th class="is-num">Height (in)</th><th class="is-num">Sq.Ft</th></tr></thead>
                        <tbody>
                            @foreach($sub['rows'] as $file => $rows)
                                <tr class="ops-sub-file"><td colspan="6">{{ $file }}</td></tr>
                                @foreach($rows as $row)
                                    <tr data-testid="ops-submission-row"><td>{{ $row['sno'] }}</td><td>{{ $row['file_name'] }}@if($row['note'] !== '')<small>{{ $row['note'] }}</small>@endif</td><td>{{ $row['print_type'] }}</td><td class="is-num">{{ $row['width'] }}</td><td class="is-num">{{ $row['height'] }}</td><td class="is-num">{{ $row['sq_ft'] }}</td></tr>
                                @endforeach
                            @endforeach
                            <tr class="ops-sub-total"><td colspan="5">Total</td><td class="is-num">{{ $sub['total'] }}</td></tr>
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </section>

    @if($sub['previews'])
        <section data-testid="ops-submission-previews">
            <div class="ops-sub-head"><h3>Preview check</h3><span>{{ ($n = count($sub['previews'])).' '.($n === 1 ? 'artwork' : 'artworks') }}</span></div>
            <div class="ops-sub-body">
                <ul class="ops-sub-list">
                    @foreach($sub['previews'] as $check)
                        {{-- A replaced file has no name any more: the preview names the artwork instead. --}}
                        @php($replaced = $check['candidate'] && $check['label'] === \App\Services\Printing\PreviewMatchService::REPLACED)
                        <li>
                            <b>{{ $replaced ? $check['candidate'] : $check['label'] }}</b><span class="ops-sub-tag is-{{ $check['status'] }}">{{ $checkLabels[$check['status']] ?? $check['status'] }}</span>
                            @if($replaced)<p>Checked against a printing file that was replaced later.</p>@elseif($check['candidate'])<p>Preview: {{ $check['candidate'] }}</p>@endif
                            @if($check['decision'])
                                <p><b>{{ $decisions[$check['decision']] ?? $check['decision'] }}</b>{{ $check['decided_by'] ? ' by '.$check['decided_by'] : '' }}{{ $check['decided_at'] ? ' on '.$check['decided_at'] : '' }}</p>
                                @if(filled($check['decision_reason']))<p>Reason: {{ $check['decision_reason'] }}</p>@endif
                            @elseif($check['status'] !== 'matched')
                                <p>{{ $check['reason'] }}</p>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </div>
        </section>
    @endif

    @if($sub['resubmissions'])
        <section data-testid="ops-submission-rework">
            <div class="ops-sub-head"><h3>Resubmissions after rework</h3></div>
            <div class="ops-sub-body">
                <ul class="ops-sub-list">
                    @foreach($sub['resubmissions'] as $r)
                        <li><b>{{ $r['label'] }}</b> · {{ $r['at'] }}{{ $r['by'] ? ' by '.$r['by'] : '' }}<p>{{ filled($r['note']) ? $r['note'] : 'No note was added.' }}</p></li>
                    @endforeach
                </ul>
            </div>
        </section>
    @endif
</div>
