<?php

namespace Tests\Feature\Operations;

use App\Livewire\Operations\SubmissionReview;
use App\Models\DesignTask;
use App\Models\PrintingMachine;
use App\Models\User;
use App\Services\Operations\SubmissionReviewService;
use App\Services\Printing\DeadlinePlanner;
use App\Support\Operations\ReviewChecklist;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/** Flex Ready Deadline: only the dates the machines can keep. Now is Monday 10 Mar 2031, 7:00 AM; 13 printing hours a day. Scratch DB only. */
class DeadlinePlannerTest extends TestCase
{
    use DatabaseTransactions;

    private User $ops;

    private User $designer;

    protected function setUp(): void
    {
        parent::setUp();
        $db = (string) config('database.connections.'.config('database.default').'.database');
        $this->assertTrue(str_contains($db, 'test') || str_contains($db, 'scratch'), "Refusing to run against '{$db}'.");
        Storage::fake('spaces');
        Storage::fake('local');
        Notification::fake();
        config(['printing.planning.enabled' => true]);
        $this->travelTo('2031-03-10 07:00:00');

        DB::table('design_tasks')->where('operations_status', 'approved')->update(['operations_status' => 'received']); // no other waiting jobs
        DB::table('printing_shifts')->delete();
        foreach (['grando_solvent' => [10, 100, ['Frontlit Flex', 'Backlit Flex']], 'xenons_eco_solvent' => [6, 50, ['Vinyl', 'Frontlit Flex', 'Backlit Flex']], 'hp_latex_570' => [5.33, null, ['Vinyl']]] as $key => [$width, $speed, $media]) {
            PrintingMachine::query()->where('machine_key', $key)->firstOrFail()->update(['max_width_ft' => $width, 'sq_ft_per_hour' => $speed, 'media_types' => $media]);
        }
        $this->ops = $this->user('operations', ['operation_verticals' => ['signage']]);
        $this->designer = $this->user('designer');
    }

    private function user(string $role, array $attributes = []): User
    {
        $name = strtolower($role.Str::random(8));

        return User::create($attributes + ['name' => $name, 'username' => $name, 'email' => "{$name}@adinn-test.com", 'password' => 'Password@123', 'role' => $role, 'is_active' => true]);
    }

    /** 10 x 8 ft, so only the Grando is wide enough. */
    private function job(float $sqFt, array $attributes = [], string $width = '10', string $height = '8'): DesignTask
    {
        $tag = Str::random(8);
        Storage::disk('spaces')->put("print/{$tag}.pdf", 'x');

        return DesignTask::create($attributes + [
            'task_id' => "DT-DP-{$tag}", 'print_id' => "PF-DP-{$tag}", 'assigned_at' => now(), 'assigned_by' => $this->ops->id, 'task_name' => 'Board', 'vertical' => 'signage',
            'task_nature' => 'creative_adaptation_requirements', 'party_type' => 'client', 'party_name' => 'Client', 'contact_person' => 'Jo', 'mobile_number' => '9898989898', 'priority' => 'medium',
            'due_at' => now()->addDays(3), 'designer_id' => $this->designer->id, 'total_creatives' => 1, 'status' => 'completed', 'zoho_project_number' => 'Z1',
            'requirements' => ['location' => 'Chennai', 'creative_width' => $width, 'creative_height' => $height],
            'operations_status' => 'received', 'operations_team' => 'signage', 'operations_handed_over_at' => now()->subHour(), 'operations_handed_over_by' => $this->designer->id,
            'print_material' => 'Backlit Flex', 'print_sq_ft' => $sqFt, 'printing_attachments' => [['disk' => 'spaces', 'path' => "print/{$tag}.pdf", 'name' => 'a.pdf', 'size' => 1, 'version' => 1]],
        ]);
    }

    private function waiting(float $sqFt, string $deadline): DesignTask
    {
        return $this->job($sqFt, ['operations_status' => 'approved', 'printing_method' => 'in_house', 'flex_ready_deadline_at' => $deadline]);
    }

    private function plan(DesignTask $task): array
    {
        return app(DeadlinePlanner::class)->plan($task);
    }

    public function test_shift_time_less_the_breaks_decides_the_first_date(): void
    {
        $this->assertSame('2031-03-10T15:00', $this->plan($this->job(650))['earliest'], '6.5 h: a full shift less 1.5 h.');
        $this->assertSame('2031-03-10T23:00', $this->plan($this->job(1300))['earliest'], '13 h: both shifts.');
        $plan = $this->plan($this->job(1400));
        $this->assertFalse($plan['days']['2031-03-10']['open']);
        $this->assertSame('Printing is full', $plan['days']['2031-03-10']['reason']);
        $this->assertSame('2031-03-11', substr($plan['earliest'], 0, 10));
        foreach (['2031-03-15', '2031-03-16'] as $weekend) {
            $this->assertSame(['open' => false, 'reason' => 'Printing is closed'], $plan['days'][$weekend]);
        }
        $this->assertCount(60, $plan['days']);
    }

    public function test_unfinished_jobs_of_earlier_days_take_the_first_hours_and_later_deadlines_are_kept(): void
    {
        $old = $this->waiting(1300, '2031-03-07 15:00'); // last Friday, not printed
        $this->assertSame('2031-03-11T15:00', $this->plan($this->job(650))['earliest']);
        $old->forceFill(['head_control' => 'hold'])->save();
        $this->assertSame('2031-03-10T15:00', $this->plan($this->job(650))['earliest'], 'A job On Hold does not take time.');

        $this->waiting(2300, '2031-03-11 23:00'); // 23 of the 26 hours until then
        $days = $this->plan($this->job(650))['days'];
        $this->assertFalse($days['2031-03-10']['open'], 'It would make the job due on Tuesday late.');
        $this->assertFalse($days['2031-03-11']['open']);
        $this->assertTrue($days['2031-03-12']['open']);
    }

    public function test_media_width_and_vertical_choose_the_machine(): void
    {
        $machines = fn (DesignTask $t) => implode(', ', app(DeadlinePlanner::class)->machinesFor($t));
        $this->assertSame('Grando Solvent, Xenons Eco-Solvent', $machines($this->job(24, [], '8', '3')), 'Turned: 3 ft across a 6 ft machine.');
        $this->assertSame('Grando Solvent', $machines($this->job(56, [], '8', '7')));
        $this->assertSame('Grando Solvent', $machines($this->job(24, ['vertical' => 'roadshow'], '8', '3')), 'Roadshow: Grando first.');
        $this->assertSame('Xenons Eco-Solvent, HP Latex 570', $machines($this->job(24, ['vertical' => 'roadshow', 'print_material' => 'Vinyl'], '8', '3')), 'Grando does not print vinyl.');
        $this->assertStringContainsString('joined panels', implode(' ', $this->plan($this->job(240, [], '20', '12'))['notes']));
        $none = $this->plan($this->job(24, ['print_material' => 'One Way Vision'], '8', '3'));
        $this->assertNull($none['earliest']);
        $this->assertDoesNotMatchRegularExpression('/machine|Grando|Xenons|Latex/i', json_encode([$none, $this->plan($this->job(24, [], '8', '3')), $this->plan($this->job(240, [], '20', '12'))]), 'Operations see no machine.');
        $this->assertStringContainsString('not available for One Way Vision', implode(' ', $none['notes']));
    }

    public function test_approval_takes_an_open_date_only(): void
    {
        $review = app(SubmissionReviewService::class);
        $ready = function (DesignTask $task) use ($review) {
            $review->startReview($task, $this->ops, 'in_house', '2031-03-20T15:00');
            foreach (ReviewChecklist::STAGES as $stage => $def) {
                $review->completeStage($task->fresh(), $this->ops, $stage, array_map(fn () => 'passed', $def['items']), [], null);
            }

            return $task->fresh();
        };
        $task = $ready($this->job(1400));
        Livewire::actingAs($this->ops)->test(SubmissionReview::class, ['taskId' => $task->id])->assertSee('opsr-select-deadline', false);

        // The Operations calendar, opened to choose the deadline: greyed dates, no machine, only for a job the user may review.
        $this->waiting(50, '2031-03-12 15:00');
        $calendar = fn (string $method, ?User $user = null) => $this->actingAs($user ?? $this->ops)->get(route('operations.calendar', ['deadline' => $task->task_id, 'method' => $method]));
        $html = $calendar('in_house')->assertOk()->assertSee('cal-pick-set', false)->assertDontSee('cal-filter-btn', false)->assertDontSee('cal-view-week', false)->getContent();
        $cell = fn (string $html, string $day) => preg_match('/class="gcal-cell[^"]*(is-free|is-shut)[^>]*data-date="'.$day.'"/', $html, $m) ? $m[1] : null;
        $this->assertSame(['is-shut', 'is-free', 'is-shut'], [$cell($html, '2031-03-10'), $cell($html, '2031-03-11'), $cell($html, '2031-03-15')]);
        $this->assertDoesNotMatchRegularExpression('/Grando|Xenons|Latex|Machine Not Assigned/', $html);
        $html = $calendar('outsource')->assertOk()->getContent();
        $this->assertSame(['is-shut', 'is-free', 'is-free'], [$cell($html, '2031-03-09'), $cell($html, '2031-03-10'), $cell($html, '2031-03-15')]);
        $calendar('in_house', $this->user('operations', ['operation_verticals' => ['outdoor']]))->assertNotFound();

        foreach (['2031-03-10T22:00' => 'printing is full', '2031-03-15T10:00' => 'closed', '2031-03-11T07:00' => 'at the earliest', '2031-06-10T10:00' => '60 days'] as $at => $why) {
            try {
                $review->completeVerification($task->fresh(), $this->ops, $at);
                $this->fail("{$at} was accepted.");
            } catch (ValidationException $e) {
                $this->assertStringContainsString($why, $e->errors()['flexDeadline'][0]);
                $this->assertStringContainsString('Earliest available: 11 Mar 2031', $e->errors()['flexDeadline'][0]);
            }
        }
        $this->assertNotSame('approved', $task->fresh()->operations_status);

        Livewire::actingAs($this->ops)->test(SubmissionReview::class, ['taskId' => $task->id])->set('confirmAt', '2031-03-12T10:00')->call('completeVerification')->assertHasNoErrors()->assertRedirect();
        $this->assertSame('2031-03-12 10:00', $task->fresh()->flex_ready_deadline_at->format('Y-m-d H:i'));
        // The approved job now takes its hours before the next one.
        $this->assertSame('2031-03-12', substr($this->plan($this->job(1500))['earliest'], 0, 10));
    }

    public function test_the_deadline_stays_before_the_campaign_start(): void
    {
        $task = $this->job(650, ['campaign_start_date' => '2031-03-13']);
        $days = $this->plan($task)['days'];
        $this->assertSame([true, true, false, false], [$days['2031-03-10']['open'], $days['2031-03-12']['open'], $days['2031-03-13']['open'], $days['2031-03-14']['open']]);
        $planner = app(DeadlinePlanner::class);
        $planner->ensureOpen($task, now()->parse('2031-03-12 15:00'));
        foreach ([fn () => $planner->ensureOpen($task, now()->parse('2031-03-14 15:00')), fn () => DeadlinePlanner::ensureBeforeCampaign($task, now()->parse('2031-03-13 09:00'))] as $late) {
            try {
                $late();
                $this->fail('A date after the campaign start was accepted.');
            } catch (ValidationException $e) {
                $this->assertStringContainsString('before the campaign starts on 13 Mar 2031', $e->errors()['flexDeadline'][0]);
            }
        }

        // No open day before the campaign: the job can still get a later deadline, with a note.
        $tight = $this->job(1400, ['campaign_start_date' => '2031-03-11']);
        $plan = $this->plan($tight);
        $this->assertTrue($plan['days']['2031-03-11']['open']);
        $this->assertStringContainsString('No date is available before the campaign starts', implode(' ', $plan['notes']));
        $planner->ensureOpen($tight, now()->parse('2031-03-12 15:00'));
    }
}
