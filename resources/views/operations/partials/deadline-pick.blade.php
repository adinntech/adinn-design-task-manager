{{-- Calendar opened to choose a deadline: the time of the chosen day and the button that sets it, in the day panel. js/calendar-pick.js --}}
@php $plan = $pick['plan']; @endphp
<div class="at-foot dp" x-data="deadlinePick(@js(['days' => $plan['days'] ?? null, 'before' => $pick['before']?->format('Y-m-d'), 'at' => $pick['at'], 'now' => now()->format('Y-m-d\TH:i')]))" x-effect="turn(day)" data-testid="cal-pick">
    @if($plan && ! $plan['earliest'])<p class="dp-note">No date is available in the next {{ config('printing.planning.days') }} days. Choose Outsource.</p>@endif
    @foreach($plan['notes'] ?? [] as $note)<p class="dp-note">{{ $note }}</p>@endforeach
    <p class="dp-why" x-show="! slot" x-text="why"></p>
    <div class="dp-time" x-show="slot" role="group" aria-label="Ready by" data-testid="cal-pick-time">
        <div class="dp-now"><span>Ready by</span><b x-text="clock(time)"></b></div>
        <template x-for="g in hours()" :key="g.name">
            <div class="dp-hours"><small x-text="g.name"></small>
                <div><template x-for="h in g.list" :key="h.h"><button type="button" :class="time.slice(0, 2) === h.h && 'is-on'" :disabled="! h.open" @click="hour(h.h)" :aria-label="h.text + ' ' + g.half" :aria-pressed="(time.slice(0, 2) === h.h).toString()" x-text="h.text"></button></template></div>
            </div>
        </template>
        <div class="dp-mins"><template x-for="m in minutes()" :key="m"><button type="button" :class="time.slice(3) === m && 'is-on'" @click="time = time.slice(0, 3) + m" :aria-pressed="(time.slice(3) === m).toString()" x-text="clock(time.slice(0, 3) + m)"></button></template></div>
    </div>
    <button type="button" class="dp-set" :disabled="! slot || ! time" @click="send(day + 'T' + time)" data-testid="cal-pick-set">Set deadline</button>
</div>
