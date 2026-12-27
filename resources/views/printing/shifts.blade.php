@extends('layouts.app')
@section('title', 'Printing Team - Shift Timings')
@section('workspace-title', 'Shift Timings')
@section('workspace-subtitle', 'Printing Team')
@section('ops-crumbs')
    <span aria-current="page">Shift Timings</span>
@endsection
@include('printing.partials.head')

@section('content')
@php
    $form = fn (array $s) => ['closed' => $s['closed'], 'start' => $s['start'] ?? '', 'end' => $s['end'] ?? '', 'overnight' => $s['overnight']];
    $weekData = collect($week)->map(fn ($d) => [1 => $form($d[1]), 2 => $form($d[2])]);
    $specialData = $special->map(fn ($d) => [1 => $form($d[1]), 2 => $form($d[2]), 'note' => $d[1]['note'] ?? $d[2]['note'] ?? '']);
    // A refused save opens the same popup again with what was typed.
    $retry = null;
    if ($errors->any() && old('_edit') !== null) {
        $typed = fn (int $p) => ['closed' => (bool) old("printers.{$p}.closed"), 'start' => (string) old("printers.{$p}.start"), 'end' => (string) old("printers.{$p}.end"), 'overnight' => (bool) old("printers.{$p}.overnight")];
        $retry = ['key' => (string) old('_edit'), 'date' => (string) old('date'), 'note' => (string) old('note'), 'p' => [1 => $typed(1), 2 => $typed(2)]];
    }
@endphp
<div class="ops sj aj pt rv" x-data="shiftTimings()" @keydown.escape.window="key = null">
    <header class="sj-head">
        <div class="sj-title"><h1>Shift Timings</h1></div>
        <p>Working hours for each Printing Operator. Changes apply from today.</p>
    </header>
    @include('printing.partials.flash')

    <section class="sj-card sj-jobs">
        <div class="sj-jobs-head aj-head"><strong>Weekly schedule</strong></div>
        <div class="sj-table-wrap">
            <table class="sj-table aj-table pt-shifts" data-testid="pt-week">
                <thead><tr><th>Day</th><th>Printing Operator 1</th><th>Printing Operator 2</th><th>Action</th></tr></thead>
                <tbody>
                    @foreach($days as $day => $label)
                        <tr data-day="{{ $day }}">
                            <td class="sj-strong" data-label="Day">{{ $label }}</td>
                            @foreach([1, 2] as $p)<td data-label="Printing Operator {{ $p }}" class="{{ $week[$day][$p]['closed'] ? 'is-closed' : '' }}">{{ $week[$day][$p]['label'] }}</td>@endforeach
                            <td data-label="Action"><button type="button" class="sj-view" @click="edit('{{ $day }}')" aria-label="Edit {{ $label }}">Edit</button></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    <section class="sj-card sj-jobs">
        <div class="sj-jobs-head aj-head">
            <div><strong>Festival and special days</strong><small class="rw-time">Only the chosen date changes. The regular week applies again the next day.</small></div>
            <button type="button" class="rv-btn rv-btn-red" @click="addSpecial()" data-testid="pt-add-special">Add Special Day</button>
        </div>
        <div class="sj-table-wrap">
            <table class="sj-table aj-table pt-shifts" data-testid="pt-special">
                <thead><tr><th>Date</th><th>Printing Operator 1</th><th>Printing Operator 2</th><th>Note</th><th>Action</th></tr></thead>
                <tbody>
                    @forelse($special as $date => $s)
                        @php $d = \Carbon\CarbonImmutable::parse($date); @endphp
                        <tr data-day="{{ $date }}">
                            <td class="sj-strong" data-label="Date">{{ $d->format('D, d M Y') }}</td>
                            @foreach([1, 2] as $p)<td data-label="Printing Operator {{ $p }}" class="{{ $s[$p]['closed'] ? 'is-closed' : '' }}">{{ $s[$p]['label'] }}</td>@endforeach
                            <td data-label="Note">{{ $s[1]['note'] ?? $s[2]['note'] ?? '' }}</td>
                            <td data-label="Action"><span class="pt-row-actions">
                                <button type="button" class="sj-view" @click="edit('{{ $date }}')" aria-label="Edit {{ $d->format('d M Y') }}">Edit</button>
                                <form method="POST" action="{{ route('printing.shifts.special.remove', $date) }}" onsubmit="return confirm('Use the regular weekly timing on {{ $d->format('d M Y') }}?')">@csrf @method('DELETE')<button type="submit" class="sj-view" aria-label="Remove {{ $d->format('d M Y') }}">Remove</button></form>
                            </span></td>
                        </tr>
                    @empty
                        <tr class="sj-empty-row"><td colspan="5"><div class="sj-empty"><strong>No special days planned.</strong><span>Every date uses the weekly schedule.</span></div></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="sj-card sj-jobs">
        <div class="sj-jobs-head aj-head"><strong>Change history</strong></div>
        <div class="sj-table-wrap">
            <table class="sj-table aj-table pt-shifts" data-testid="pt-shift-history">
                <thead><tr><th>Change</th><th>Previous</th><th>Updated</th><th>Changed By</th></tr></thead>
                <tbody>
                    @forelse($history as $h)
                        <tr>
                            <td data-label="Change"><span>{{ $h->action === 'schedule_updated' ? 'Weekly schedule' : ($h->action === 'special_schedule_removed' ? 'Special day removed' : 'Special day') }}<small class="rw-time">{{ $h->reason }}</small></span></td>
                            <td data-label="Previous">{{ $h->previous_value }}</td>
                            <td data-label="Updated">{{ $h->new_value }}</td>
                            <td data-label="Changed By"><span>{{ $h->user_name }}<small class="rw-time">{{ $h->created_at->format('d M Y, h:i A') }}</small></span></td>
                        </tr>
                    @empty
                        <tr class="sj-empty-row"><td colspan="4"><div class="sj-empty"><strong>No changes yet.</strong></div></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <div class="pt-back" x-show="key" x-cloak :data-open="!! key" @click.self="key = null">
        <form class="rv-modal rv-modal-lg" role="dialog" aria-modal="true" aria-labelledby="ptShiftTitle" method="POST" :action="special ? @js(route('printing.shifts.special')) : @js(route('printing.shifts.day', 'DAY')).replace('DAY', key)" @submit="sending = true" data-testid="pt-shift-dialog">
            @csrf
            <input type="hidden" name="_edit" :value="key">
            <header class="rv-modal-head"><h2 id="ptShiftTitle" x-text="special ? 'Special day' : days[key]"></h2><button type="button" class="rv-x" @click="key = null" aria-label="Close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button></header>
            <div class="rv-modal-body pt-stack">
                @if($errors->any())<div class="pt-flash is-bad" x-show="key === retryKey">@foreach(array_unique($errors->all()) as $message)<p>{{ $message }}</p>@endforeach</div>@endif
                <template x-if="special">
                    <div class="pt-two">
                        <label class="pt-field"><span>Date <i>*</i></span><input type="date" name="date" x-model="date" min="{{ now()->format('Y-m-d') }}" :readonly="key !== 'new'" required></label>
                        <label class="pt-field"><span>Note (optional)</span><input type="text" name="note" x-model="note" maxlength="191" placeholder="For example: Pongal"></label>
                    </div>
                </template>
                <label class="pt-check" x-show="key === 'sun'"><input type="checkbox" :checked="! p[1].closed || ! p[2].closed" @change="p[1].closed = p[2].closed = ! $event.target.checked" data-testid="pt-sunday"> Sunday is a working day</label>
                @foreach([1, 2] as $n)
                    <fieldset class="pt-printer" data-printer="{{ $n }}">
                        <legend>Printing Operator {{ $n }}</legend>
                        <label class="pt-check"><input type="checkbox" name="printers[{{ $n }}][closed]" value="1" x-model="p[{{ $n }}].closed"> Closed</label>
                        <div class="pt-two" x-show="! p[{{ $n }}].closed">
                            <label class="pt-field"><span>Start time</span><input type="time" name="printers[{{ $n }}][start]" x-model="p[{{ $n }}].start" :required="!! key && ! p[{{ $n }}].closed"></label>
                            <label class="pt-field"><span>End time</span><input type="time" name="printers[{{ $n }}][end]" x-model="p[{{ $n }}].end" :required="!! key && ! p[{{ $n }}].closed"></label>
                        </div>
                        <label class="pt-check" x-show="! p[{{ $n }}].closed"><input type="checkbox" name="printers[{{ $n }}][overnight]" value="1" x-model="p[{{ $n }}].overnight"> Ends next day (overnight shift)</label>
                    </fieldset>
                @endforeach
            </div>
            <footer class="rv-modal-foot"><button type="button" class="rv-btn rv-btn-ghost" @click="key = null">Cancel</button><button type="submit" class="rv-btn rv-btn-red" :disabled="sending" data-testid="pt-shift-save">Save</button></footer>
        </form>
    </div>
</div>

<script>
    function shiftTimings() {
        const week = @js($weekData), specials = @js((object) $specialData->all()), retry = @js($retry);
        const copy = (d) => ({ 1: { ...d[1] }, 2: { ...d[2] } });
        const blank = () => ({ 1: { closed: true, start: '', end: '', overnight: false }, 2: { closed: true, start: '', end: '', overnight: false } });
        const isDay = (k) => Object.prototype.hasOwnProperty.call(week, k);
        return {
            days: @js($days), sending: false, retryKey: retry ? retry.key : null,
            key: retry ? retry.key : null, special: retry ? ! isDay(retry.key) : false, date: retry ? retry.date : '', note: retry ? retry.note : '', p: retry ? retry.p : blank(),
            edit(key) {
                this.special = ! isDay(key);
                const d = this.special ? specials[key] : week[key];
                this.p = copy(d); this.date = this.special ? key : ''; this.note = d.note || ''; this.retryKey = null; this.key = key;
            },
            addSpecial() { this.special = true; this.p = blank(); this.date = ''; this.note = ''; this.retryKey = null; this.key = 'new'; },
        };
    }
</script>
@endsection
