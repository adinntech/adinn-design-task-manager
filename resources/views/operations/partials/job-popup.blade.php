{{-- Job overview of the calendar and of Admin > Printing Module. The page's Alpine scope has ev, list, out, back(), close() and the helpers of js/calendar-job.js. --}}
    <div class="gcal-pop-back" x-show="ev && !list" x-cloak @click="close()"></div>
    <div class="gcal-pop" :class="{ 'is-stacked': list, 'is-out': out }" x-show="ev" x-cloak :data-open="!! ev" role="dialog" aria-modal="true" aria-labelledby="gcalPopTitle" data-testid="cal-popup">
        <template x-if="ev">
            <div>
                @if($isAtelier)<aside class="at-pop" :style="{ '--light': new Date(ev.date + 'T00:00').getDay() * 16 + '%' }" aria-hidden="true"
                    x-data="{ cloth: null }"
                    x-init="$nextTick(() => { cloth = window.calendarPopCloth ? window.calendarPopCloth($el, $refs.popNum) : null; })"
                    x-effect="if (ev && cloth) cloth.show(String(Number(ev.date.slice(8))), true, new Date(ev.date + 'T00:00').getDay() * .16, ev.late ? 1 : 0)"><p x-text="new Date(ev.date + 'T00:00').toLocaleDateString('en-GB', { weekday: 'long' })"></p><b x-ref="popNum" x-text="Number(ev.date.slice(8))"></b><span x-text="monthOf(ev.date)"></span><em x-text="ev.late ? dueText(ev) : ev.time"></em>
                    <div class="at-stage" data-glass :class="'gcal-t-' + ev.tone"><strong x-text="ev.status"></strong><small x-text="sizeOf(ev)"></small><i class="at-strip"><template x-for="n in 4" :key="n"><u :class="n <= stageOf(ev) && 'is-done'"></u></template></i></div></aside>@endif
                <header class="gcal-pop-head">
                    <button type="button" class="gcal-pop-x gcal-pop-bk" x-show="list" @click="back()" aria-label="Back to table"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M15 5l-7 7 7 7"/></svg></button>
                    <div style="flex:1"><h2 id="gcalPopTitle" x-text="plain(ev.task_name)" :title="ev.task_name"></h2><p x-text="ev.task_id"></p></div>
                    <button type="button" class="gcal-pop-x" @click="close()" aria-label="Close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
                </header>
                <p class="gcal-pop-status"><span class="gcal-status" :class="'gcal-t-' + ev.tone" x-text="ev.status"></span><span class="gcal-late" x-show="ev.overdue">Overdue</span></p>
                <p class="gcal-hold" x-show="ev.hold_reason" data-testid="cal-hold-reason"><b>On Hold:</b> <span x-text="ev.hold_reason"></span></p>
                <dl class="gcal-pop-dl">
                    <template x-for="[label, value] in details()" :key="label"><div><dt x-text="label"></dt><dd x-text="value || '&mdash;'"></dd></div></template>
                </dl>
                <h3 class="gcal-pop-h" @if($headView ?? false) x-show="ev.timeline && ev.timeline.length" @endif>Timeline @if($isAtelier)<small x-text="journeyText()"></small>@endif</h3>
                @if($isAtelier)
                {{-- The way of the job: what is done (who, when), where it is now, and the stages still to come. --}}
                <ol class="at-flow" :class="journey().length > 6 && 'is-tight'" :style="{ '--n': journey().length, '--at': journey().findIndex((s) => s.state !== 'done') }" data-testid="cal-steps">
                    <template x-for="(s, i) in journey()" :key="s.key"><li :data-state="s.state" :data-to="journey()[i + 1]?.state" :style="{ '--i': i }" :aria-current="s.state === 'next' ? 'step' : null">
                        <i class="at-node" aria-hidden="true"></i><i class="at-seg" aria-hidden="true"></i>
                        <b x-text="s.label"></b><span class="sr-only" x-text="{ done: '(done)', next: '(now)', todo: '(pending)' }[s.state]"></span>
                        <time x-show="s.at" x-text="s.at"></time>
                        <em x-show="s.now" x-text="s.now"></em>
                        <span class="at-who" x-show="s.by"><i x-show="s.state !== 'todo' && s.state !== 'next'" x-text="(s.by || '').split(' ').filter(Boolean).slice(0, 2).map((w) => w[0]).join('').toUpperCase()" aria-hidden="true"></i><span x-text="s.by"></span></span>
                        <small x-show="s.note" x-text="s.note"></small>
                    </li></template>
                </ol>
                @else
                <ol class="gcal-steps" @if($headView ?? false) x-show="ev.timeline && ev.timeline.length" @endif data-testid="cal-steps">
                    @if($headView ?? false)
                        {{-- Operations Head: action, the user who did it, date and time, note. --}}
                        <template x-for="(step, i) in ev.timeline" :key="step.label"><li class="gcal-step" :class="i === ev.timeline.length - 1 && 'is-latest'">
                            <div class="gcal-step-top"><b x-text="step.label"></b><time x-show="step.at" x-text="step.at"></time></div>
                            <div class="gcal-step-by" x-show="step.by"><i x-text="(step.by || '').split(' ').filter(Boolean).slice(0, 2).map(w => w[0]).join('').toUpperCase()" aria-hidden="true"></i><span>by <strong x-text="step.by"></strong></span></div>
                            <p class="gcal-step-note" x-show="step.note" x-text="step.note"></p>
                        </li></template>
                    @else
                    <template x-for="step in ev.timeline" :key="step.label"><li><b x-text="step.label"></b><span x-text="[step.at, step.note].filter(Boolean).join(' · ')"></span></li></template>
                    @endif
                </ol>
                @endif
                <a class="gcal-pop-open" :href="ev.url" x-show="ev.url" data-testid="cal-popup-open">{{ $adminView ? 'Open Task' : ($printingTeam || $routeName === 'ops-head.calendar' ? 'Open Job' : 'Open Job Review') }}</a>
                @if($routeName === 'ops-head.calendar')
                {{-- Operations Head: Hold (reason), Continue, Abort (reason, permanent). Aborted: both buttons are off; the record stays. --}}
                <section class="gcal-ctl" data-testid="cal-ctl">
                    <p class="gcal-ctl-banner is-hold" x-show="ev.held && !ev.aborted" x-cloak><b>On Hold</b><span x-text="ev.hold_reason"></span></p>
                    <p class="gcal-ctl-banner is-abort" x-show="ev.aborted" x-cloak><b>Aborted</b><span x-text="ev.abort_reason"></span></p>
                    <div class="gcal-ctl-btns">
                        <button type="button" class="gcal-ctl-btn is-hold" x-show="!ev.held || ev.aborted" :disabled="!ev.can_control || ctl.busy" @click="ctlOpen('hold')" data-testid="cal-hold"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M8 5v14M16 5v14"/></svg>Hold</button>
                        <button type="button" class="gcal-ctl-btn is-continue" x-show="ev.held && !ev.aborted" x-cloak :disabled="!ev.can_control || ctl.busy" @click="ctlSubmit('resume')" data-testid="cal-continue"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 5l12 7-12 7z"/></svg>Continue</button>
                        <button type="button" class="gcal-ctl-btn is-abort" :disabled="!ev.can_control || ctl.busy" @click="ctlOpen('abort')" data-testid="cal-abort"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="8"/><path d="m8 8 8 8"/></svg>Abort</button>
                    </div>
                    <form class="gcal-ctl-form" x-show="ctl.mode" x-cloak x-transition @submit.prevent="ctlSubmit(ctl.mode)">
                        <label><span x-text="ctl.mode === 'abort' ? 'Reason for aborting' : 'Reason for the hold'"></span> <i>*</i>
                            <textarea rows="2" maxlength="500" x-model="ctl.reason" x-ref="ctlReason" placeholder="Enter the reason (required)" data-testid="cal-ctl-reason"></textarea></label>
                        <p class="gcal-ctl-warn" x-show="ctl.mode === 'abort'">Aborting is permanent: the job never continues and cannot be undone. Its records are kept and the Printing Manager and Printing Operator are told.</p>
                        <p class="gcal-ctl-warn" x-show="ctl.mode === 'hold'">Printing pauses until you press Continue. The Printing Manager and Printing Operator are told.</p>
                        <p class="gcal-ctl-err" x-show="ctl.error" x-text="ctl.error" role="alert"></p>
                        <div class="gcal-ctl-foot">
                            <button type="button" class="gcal-ctl-cancel" @click="ctl.mode = ''">Cancel</button>
                            <button type="submit" class="gcal-ctl-go" :class="ctl.mode === 'abort' && 'is-abort'" :disabled="ctl.busy || !ctl.reason.trim()" x-text="ctl.busy ? 'Please wait…' : (ctl.mode === 'abort' ? 'Abort job' : 'Hold job')" data-testid="cal-ctl-submit"></button>
                        </div>
                    </form>
                </section>
                @endif
            </div>
        </template>
    </div>
