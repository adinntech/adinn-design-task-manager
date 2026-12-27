<?php

namespace App\Services\Printing;

use App\Models\PrintingEvent;
use App\Models\PrintingShift;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Working time of Printing Operator 1 and Printing Operator 2. The timing of a date is its special-day row if there is
 * one, otherwise the weekday's newest row that was in force on that date, otherwise the default in
 * config/printing.php. Weekly changes apply from today, so earlier dates keep the timing they had.
 */
class ShiftScheduleService
{
    public const DAYS = ['mon' => 'Monday', 'tue' => 'Tuesday', 'wed' => 'Wednesday', 'thu' => 'Thursday', 'fri' => 'Friday', 'sat' => 'Saturday', 'sun' => 'Sunday'];

    private ?Collection $rows = null;

    public function __construct(private readonly PrintingNotifier $notifier) {}

    /** The regular week in force on a date (today by default). @return array<string, array<int, array>> */
    public function week(?CarbonImmutable $on = null): array
    {
        $on ??= CarbonImmutable::today();

        return collect(self::DAYS)->map(fn ($label, $day) => [1 => $this->weekly($day, 1, $on), 2 => $this->weekly($day, 2, $on)])->all();
    }

    /** Timing of one printer on one date. @return array{closed: bool, start: ?string, end: ?string, overnight: bool, special: bool, note: ?string, label: string} */
    public function forDate(CarbonImmutable $date, int $printer): array
    {
        $special = $this->rows()->first(fn ($r) => $r->day === $date->format('Y-m-d') && $r->printer_no === $printer);

        return $special ? $this->shift($special) + ['special' => true] : $this->weekly(strtolower($date->format('D')), $printer, $date);
    }

    /**
     * Shift timings row of a Printing Operator: the active operators in the order they were created are
     * Printing Operator 1 and Printing Operator 2 of the Shift Timings page. Null for any other operator.
     */
    public function printerNumberOf(User $printer): ?int
    {
        if ($printer->role !== 'printer') {
            return null;
        }
        $position = User::query()->where('role', 'printer')->where('is_active', true)->orderBy('id')->pluck('id')->search($printer->id);

        return $position !== false && $position < 2 ? $position + 1 : null;
    }

    /**
     * Whether "Shift time over" may be given as a pause reason now: only once the operator's latest
     * shift that has started is over, from the minute after its end (shift 7:30 AM – 3:00 PM: from 3:01 PM).
     * Overnight shifts end the next day. An operator without a Shift Timings row is not restricted.
     *
     * @return array{available: bool, from: ?CarbonImmutable, shift: ?string}
     */
    public function shiftOver(User $printer, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $number = $this->printerNumberOf($printer);
        if ($number === null) {
            return ['available' => true, 'from' => null, 'shift' => null];
        }
        $latest = null;
        foreach ([$now->subDay()->startOfDay(), $now->startOfDay()] as $day) {
            $s = $this->forDate($day, $number);
            if ($s['closed'] || ! $s['start'] || ! $s['end']) {
                continue;
            }
            $start = $day->setTimeFromTimeString($s['start']);
            $end = $day->setTimeFromTimeString($s['end'])->addDays($s['overnight'] ? 1 : 0);
            if ($start->lte($now)) {
                $latest = ['from' => $end->addMinute(), 'shift' => $s['label']];
            }
        }
        if ($latest && $now->lt($latest['from'])) {
            return ['available' => false, 'from' => $latest['from'], 'shift' => $latest['shift']];
        }

        return ['available' => true, 'from' => $latest['from'] ?? null, 'shift' => $latest['shift'] ?? null];
    }

    /** Special days from today on (or in a range), oldest first. @return Collection<string, array<int, array>> */
    public function specialDays(?CarbonImmutable $from = null): Collection
    {
        $from ??= CarbonImmutable::today();

        return $this->rows()->filter(fn ($r) => strlen($r->day) === 10 && $r->day >= $from->format('Y-m-d'))->sortBy('day')->groupBy('day')
            ->map(fn ($rows) => $rows->mapWithKeys(fn ($r) => [$r->printer_no => $this->shift($r) + ['special' => true]])->all());
    }

    /**
     * $printers: [1 => [closed, start, end, overnight], 2 => [...]]. Only the given day is changed.
     */
    public function saveWeekday(User $user, string $day, array $printers): void
    {
        $this->authorize($user);
        if (! isset(self::DAYS[$day])) {
            throw ValidationException::withMessages(['day' => 'Select a day of the week.']);
        }
        $shifts = $this->validated($printers);
        $today = CarbonImmutable::today();
        $week = $this->week($today);
        $keys = array_keys(self::DAYS);
        $at = array_search($day, $keys, true);
        foreach ([1, 2] as $printer) {
            $this->refuseOverlap($printer, $week[$keys[($at + 6) % 7]][$printer], $shifts[$printer], $week[$keys[($at + 1) % 7]][$printer]);
        }

        $this->store($user, $day, $today, $shifts, $week[$day], 'schedule_updated', self::DAYS[$day], null);
    }

    /** Timing of one calendar date only. The regular week is not touched. */
    public function saveSpecialDay(User $user, ?string $date, array $printers, ?string $note): void
    {
        $this->authorize($user);
        $day = $this->futureDate($date);
        $shifts = $this->validated($printers);
        $before = [];
        foreach ([1, 2] as $printer) {
            $before[$printer] = $this->forDate($day, $printer);
            $this->refuseOverlap($printer, $this->forDate($day->subDay(), $printer), $shifts[$printer], $this->forDate($day->addDay(), $printer));
        }

        $this->store($user, $day->format('Y-m-d'), $day, $shifts, $before, 'special_schedule_saved', $day->format('d M Y'), mb_substr(trim((string) $note), 0, 191) ?: null);
    }

    /** The date goes back to its regular weekday timing. */
    public function removeSpecialDay(User $user, string $date): void
    {
        $this->authorize($user);
        $day = $this->futureDate($date);
        $before = $this->specialDays()->get($date) ?? throw ValidationException::withMessages(['date' => 'There is no special timing on this date.']);

        DB::transaction(function () use ($user, $date, $day, $before) {
            PrintingShift::query()->where('day', $date)->delete();
            $this->rows = null;
            $this->log($user, 'special_schedule_removed', $day->format('d M Y'), $before, [1 => $this->forDate($day, 1), 2 => $this->forDate($day, 2)], null);
        });
        $this->notifier->schedule($user, $day->format('l, d M Y').' is back to the regular weekly timing.');
    }

    /** @return Collection<int, PrintingEvent> newest first */
    public function history(int $limit = 30): Collection
    {
        return PrintingEvent::query()->whereIn('action', PrintingEvent::SCHEDULE)->orderByDesc('id')->limit($limit)->get();
    }

    // ------------------------------------------------------------------ helpers

    private function store(User $user, string $day, CarbonImmutable $from, array $shifts, array $before, string $action, string $name, ?string $note): void
    {
        $same = $note === null && collect([1, 2])->every(fn ($p) => $before[$p]['label'] === $shifts[$p]['label'] && $before[$p]['special'] === (strlen($day) === 10));
        if ($same) {
            return; // nothing changed: no new row, history record or alert
        }

        DB::transaction(function () use ($user, $day, $from, $shifts, $before, $action, $name, $note) {
            foreach ($shifts as $printer => $s) {
                PrintingShift::query()->updateOrCreate(
                    ['day' => $day, 'printer_no' => $printer, 'effective_from' => $from->format('Y-m-d')],
                    ['is_closed' => $s['closed'], 'start_time' => $s['start'], 'end_time' => $s['end'], 'note' => $note, 'updated_by' => $user->id],
                );
            }
            $this->log($user, $action, $name, $before, $shifts, $note);
        });
        $this->rows = null;
        $this->notifier->schedule($user, $name.': Printing Operator 1 '.$shifts[1]['label'].', Printing Operator 2 '.$shifts[2]['label'].'.');
    }

    private function log(User $user, string $action, string $name, array $before, array $after, ?string $note): void
    {
        $line = fn (array $s) => $name.': Printing Operator 1 '.$s[1]['label'].'; Printing Operator 2 '.$s[2]['label'];
        PrintingEvent::query()->create([
            'action' => $action, 'previous_value' => $line($before), 'new_value' => $line($after), 'reason' => $note,
            'user_id' => $user->id, 'user_name' => $user->name, 'user_role' => $user->role, 'created_at' => now(),
        ]);
    }

    /** @return array<int, array> printer => shift */
    private function validated(array $printers): array
    {
        $errors = [];
        $out = [];
        foreach ([1, 2] as $printer) {
            $in = (array) ($printers[$printer] ?? []);
            $start = is_string($in['start'] ?? null) ? $in['start'] : '';
            $end = is_string($in['end'] ?? null) ? $in['end'] : '';
            $overnight = filter_var($in['overnight'] ?? false, FILTER_VALIDATE_BOOL);
            if (filter_var($in['closed'] ?? false, FILTER_VALIDATE_BOOL)) {
                $out[$printer] = $this->describe(true, null, null);

                continue;
            }
            $time = '/^([01]\d|2[0-3]):[0-5]\d$/';
            $error = match (true) {
                ! preg_match($time, $start) || ! preg_match($time, $end) => 'enter the start and end time, or mark it as Closed.',
                $start === $end => 'the start and end time cannot be the same.',
                $end < $start && ! $overnight => 'the end time is before the start time. Tick "Ends next day" for an overnight shift.',
                $end > $start && $overnight => '"Ends next day" is only for a shift that ends after midnight.',
                default => null,
            };
            if ($error) {
                $errors["printers.{$printer}"] = "Printing Operator {$printer}: {$error}";

                continue;
            }
            $out[$printer] = $this->describe(false, $start, $end);
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $out;
    }

    /** The same printer may not have a shift that runs into its next one (an overnight shift can). */
    private function refuseOverlap(int $printer, array $previous, array $shift, array $next): void
    {
        foreach ([[$previous, $shift, 'previous'], [$shift, $next, 'next']] as [$first, $second, $which]) {
            if ($first['overnight'] && ! $second['closed'] && $second['start'] !== null && $first['end'] > $second['start']) {
                throw ValidationException::withMessages(["printers.{$printer}" => "Printing Operator {$printer}: this timing overlaps with its shift on the {$which} day."]);
            }
        }
    }

    private function futureDate(?string $date): CarbonImmutable
    {
        $day = is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))
            ? CarbonImmutable::createFromFormat('!Y-m-d', $date) : null;
        if ($day === null) {
            throw ValidationException::withMessages(['date' => 'Select the date.']);
        }
        if ($day->lt(CarbonImmutable::today())) {
            throw ValidationException::withMessages(['date' => 'Select today or a later date. Past dates are kept as they were.']);
        }

        return $day;
    }

    private function weekly(string $day, int $printer, CarbonImmutable $on): array
    {
        $row = $this->rows()->filter(fn ($r) => $r->day === $day && $r->printer_no === $printer && substr((string) $r->effective_from, 0, 10) <= $on->format('Y-m-d'))
            ->sortByDesc('effective_from')->first();
        if ($row) {
            return $this->shift($row) + ['special' => false];
        }
        $default = config("printing.default_shifts.{$day}")[$printer - 1] ?? null;

        return $this->describe($default === null, $default[0] ?? null, $default[1] ?? null) + ['special' => false];
    }

    private function shift(PrintingShift $row): array
    {
        return ['note' => $row->note] + $this->describe($row->is_closed, $row->start_time ? substr($row->start_time, 0, 5) : null, $row->end_time ? substr($row->end_time, 0, 5) : null);
    }

    private function describe(bool $closed, ?string $start, ?string $end): array
    {
        $time = fn (string $t) => CarbonImmutable::createFromFormat('H:i', $t)->format('g:i A');
        $overnight = ! $closed && $end < $start;

        return [
            'closed' => $closed, 'start' => $closed ? null : $start, 'end' => $closed ? null : $end, 'overnight' => $overnight, 'note' => null,
            'label' => $closed ? 'Closed' : $time($start).' – '.$time($end).($overnight ? ' (next day)' : ''),
        ];
    }

    private function rows(): Collection
    {
        return $this->rows ??= PrintingShift::query()->get();
    }

    private function authorize(User $user): void
    {
        if ($user->role !== 'printing_manager' || ! $user->is_active) {
            throw new AuthorizationException('Only the Printing Manager can change the shift timings.');
        }
    }
}
