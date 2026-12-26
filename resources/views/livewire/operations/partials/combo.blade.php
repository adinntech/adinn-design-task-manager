{{-- Searchable single-select used by the Print Type and Designer filters (Alpine: window.opsCombo). --}}
<button type="button" class="ops-control ops-combo-btn" :class="value && 'has-value'" @click="toggle()" :aria-expanded="open" aria-haspopup="listbox" :aria-labelledby="labelledby">
    <span x-text="selectedLabel"></span>
    <svg class="ops-caret" viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
</button>
<div class="ops-combo-pop" x-show="open" x-transition.opacity.scale.95 x-cloak>
    <input type="search" class="ops-combo-search" x-ref="search" x-model="query" placeholder="Type to search&hellip;"
        @input="active = 0" @keydown.arrow-down.prevent="move(1)" @keydown.arrow-up.prevent="move(-1)"
        @keydown.enter.prevent="matches[active] && choose(matches[active][0])" @keydown.tab="close()">
    <ul class="ops-combo-list" role="listbox" x-ref="list" :aria-labelledby="labelledby">
        <template x-for="([key, label], i) in matches" :key="key">
            <li role="option" :aria-selected="key === current" :class="{ 'is-active': i === active, 'is-selected': key === current }"
                @mousemove="active = i" @click="choose(key)" x-text="label"></li>
        </template>
        <li class="ops-combo-none" x-show="!matches.length">No matches</li>
    </ul>
</div>
