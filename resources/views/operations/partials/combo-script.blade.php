{{-- Searchable single-select (opsCombo) for the Designer filter: Submission Job and Rework. --}}
    <script>
        // Searchable single-select for the Designer filter.
        window.opsCombo = function ({ value, options, allLabel, labelledby }) {
            return {
                value, options, allLabel, labelledby,
                query: '', open: false, active: 0,
                root: {
                    ['@click.outside']() { this.close(); },
                    ['@keydown.escape']() { this.close(); },
                },
                get current() { return this.value === null || this.value === undefined ? '' : String(this.value); },
                get selectedLabel() {
                    const hit = this.options.find(([k]) => k === this.current);
                    return hit ? hit[1] : this.allLabel;
                },
                get matches() {
                    const all = [['', this.allLabel], ...this.options];
                    const q = this.query.trim().toLowerCase();
                    return q ? all.filter(([, label]) => label.toLowerCase().includes(q)) : all;
                },
                toggle() { this.open ? this.close() : this.show(); },
                show() {
                    this.query = '';
                    this.open = true;
                    this.active = Math.max(0, this.matches.findIndex(([k]) => k === this.current));
                    this.$nextTick(() => { this.$refs.search.focus(); this.reveal(); });
                },
                close() { this.open = false; },
                choose(key) { this.value = key; this.close(); },
                move(step) {
                    const n = this.matches.length;
                    if (!n) return;
                    this.active = (this.active + step + n) % n;
                    this.reveal();
                },
                reveal() {
                    const el = this.$refs.list?.querySelectorAll('li[role=option]')[this.active];
                    if (el && el.scrollIntoView) el.scrollIntoView({ block: 'nearest' });
                },
            };
        };
    </script>
