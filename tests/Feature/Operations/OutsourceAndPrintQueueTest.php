<?php

namespace Tests\Feature\Operations;

use App\Livewire\Operations\OutsourceDetails;
use App\Models\DesignTask;
use App\Models\OperationsActivityLog;
use App\Models\OperationsOutsourceJob;
use App\Models\OperationsReviewCycle;
use App\Models\User;
use App\Services\Operations\OutsourceDetailsService;
use App\Services\Operations\SubmissionReviewService;
use App\Support\Operations\ReviewChecklist;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Operational Team -> Outsource Details, Correction Queue - Print (In-house / Outsource Print),
 * Outsource Tasks and the Dashboard. Scratch/test DB only (CLAUDE.md -> Testing).
 */
class OutsourceAndPrintQueueTest extends TestCase
{
    use DatabaseTransactions;

    private string $tag;

    private User $bd;

    private User $designer;

    private User $ops;

    private SubmissionReviewService $review;

    protected function setUp(): void
    {
        parent::setUp();

        $db = (string) config('database.connections.'.config('database.default').'.database');
        $this->assertTrue(str_contains($db, 'test') || str_contains($db, 'scratch'), "Refusing to run against '{$db}'.");

        $this->tag = strtoupper(Str::random(6));
        $this->bd = $this->user('bd');
        $this->designer = $this->user('designer', ['name' => 'Designer '.$this->tag]);
        $this->ops = $this->user('operations', ['name' => 'Ops '.$this->tag, 'operation_verticals' => ['signage']]);
        $this->review = app(SubmissionReviewService::class);
        Storage::fake('spaces');
        Storage::fake('local');
    }

    private function user(string $role, array $attributes = []): User
    {
        static $n = 0;
        $n++;
        $local = strtolower("{$role}{$n}.{$this->tag}");

        return User::create($attributes + [
            'name' => ucfirst($role).' '.$n, 'username' => $local, 'email' => "{$local}@adinn-test.com",
            'password' => 'Password@123', 'role' => $role, 'is_active' => true,
        ]);
    }

    private function submission(string $vertical = 'signage'): DesignTask
    {
        static $n = 0;
        $n++;

        return DesignTask::create([
            'task_id' => "OQ{$this->tag}-{$n}",
            'assigned_at' => now()->subDays(5), 'assigned_by' => $this->bd->id,
            'task_name' => "Board {$n}", 'vertical' => $vertical, 'task_nature' => 'creative_adaptation_requirements',
            'party_type' => 'client', 'party_name' => "Client {$this->tag}", 'contact_person' => 'Jo', 'mobile_number' => '9898989898',
            'priority' => 'medium', 'due_at' => now()->addDays(3), 'designer_id' => $this->designer->id,
            'total_creatives' => 1, 'status' => 'completed', 'requirements' => [],
            'zoho_project_number' => "Z{$this->tag}{$n}",
            'operations_status' => 'received', 'operations_team' => 'signage',
            'operations_handed_over_at' => now()->subHour(), 'operations_handed_over_by' => $this->designer->id,
            'print_type' => 'solvent_backlit', 'print_material' => 'Backlit Flex', 'print_sq_ft' => 120.5,
            'printing_attachments' => [
                ['disk' => 'spaces', 'path' => 'p/board-v1.pdf', 'name' => 'board-v1.pdf', 'size' => 2048],
            ],
        ]);
    }

    /**
     * An Outsource job verified under the earlier flow (outsource details were asked after verification):
     * operations_status outsource_details_pending with a verified review cycle. The current flow asks the
     * details at Start Review (covered by JobReviewWorkflowTest); these jobs keep the Outsource Details page.
     */
    private function verifiedOutsource(): DesignTask
    {
        $task = $this->submission();
        $task->update(['printing_method' => 'outsource', 'printing_method_set_by' => $this->ops->id, 'printing_method_set_at' => now(), 'operations_status' => 'outsource_details_pending']);
        OperationsReviewCycle::create([
            'design_task_id' => $task->id, 'cycle_no' => 1, 'rework_no' => 0, 'status' => OperationsReviewCycle::STATUS_VERIFIED,
            'outcome' => 'verified', 'printing_method' => 'outsource', 'started_by' => $this->ops->id, 'started_at' => now()->subHour(),
            'completed_at' => now(), 'verified_by' => $this->ops->id, 'verified_at' => now(), 'approved_version' => 1,
        ]);

        return $task->fresh();
    }

    private function form(DesignTask $task)
    {
        return Livewire::actingAs($this->ops)->test(OutsourceDetails::class, ['taskId' => $task->id]);
    }

    public function test_outsource_details_validate_every_mandatory_field_and_need_zoho_url_or_po(): void
    {
        $task = $this->verifiedOutsource();
        $this->assertSame('outsource_details_pending', $task->operations_status);

        $this->actingAs($this->ops)->get(route('operations.outsource.edit', $task->task_id))->assertOk()
            ->assertSee('Outsource Details')->assertSee('The flex size is huge')->assertSee('The deadline was short')
            ->assertSee('Backlit')->assertSee('Vinyl')->assertSee('board-v1.pdf')->assertSee('Confirm Outsource Details');

        // Media type and square feet are prefilled from the job; the only approved file is preselected.
        $form = $this->form($task)->assertSet('mediaType', 'backlit_flex')->assertSet('squareFeet', '120.5')->assertSet('designFile', 'creative:0')
            ->set('mediaType', '')->set('squareFeet', 'abc')
            ->call('confirm')
            ->assertHasErrors(['outsourceReason', 'mediaType', 'squareFeet', 'vendorCode', 'vendorName', 'zohoUrl', 'zohoPo']);

        $form->set('outsourceReason', 'not_a_reason')->set('mediaType', 'paper')->set('squareFeet', '-2')
            ->set('outsourceDeadline', now()->addDays(3)->format('Y-m-d\TH:i'))->set('vendorName', 'Vendor '.$this->tag)->set('zohoUrl', 'not a url')
            ->call('confirm')->assertHasErrors(['outsourceReason', 'mediaType', 'squareFeet', 'zohoUrl']);

        $this->assertSame(0, OperationsOutsourceJob::where('design_task_id', $task->id)->count());
        $this->assertSame('outsource_details_pending', $task->fresh()->operations_status);
    }

    public function test_confirming_creates_one_outsource_task_and_moves_it_to_outsource_print(): void
    {
        $task = $this->verifiedOutsource();

        $this->form($task)
            ->set('outsourceReason', 'deadline_was_short')->set('mediaType', 'vinyl')->set('squareFeet', '240.75')
            ->set('outsourceDeadline', now()->addDays(3)->format('Y-m-d\TH:i'))->set('vendorCode', 'PH-1')->set('vendorName', 'PrintHub '.$this->tag)->set('vendorContact', '9000000001')->set('vendorAddress', 'Guindy, Chennai')
            ->set('zohoPo', UploadedFile::fake()->create('PO-123.pdf', 40, 'application/pdf'))
            ->set('vendorFiles', [UploadedFile::fake()->create('quote.xlsx', 20)])
            ->call('confirm')->assertHasNoErrors()->assertRedirect(route('operations.queue', ['tab' => 'outsource']));

        $task->refresh();
        $job = OperationsOutsourceJob::where('design_task_id', $task->id)->firstOrFail();
        $this->assertSame('outsource_pending', $task->operations_status);
        $this->assertSame('Outsource Pending', $task->operationsStageBadge()['label']);
        $this->assertSame(['deadline_was_short', 'vinyl', '240.75', 'PrintHub '.$this->tag], [$job->outsource_reason, $job->media_type, (string) $job->square_feet, $job->vendor_name]);
        $this->assertNull($job->zoho_url);
        $this->assertSame('PO-123.pdf', $job->zoho_po_document['name']);
        Storage::disk('local')->assertExists($job->zoho_po_document['path']);
        $this->assertSame('quote.xlsx', $job->vendor_attachments[0]['name']);
        $this->assertSame(['creative', 'board-v1.pdf', 1], [$job->design_file['source'], $job->design_file['name'], $job->design_file['version']]);
        $this->assertSame((int) $this->ops->id, (int) $job->created_by);
        foreach (['outsource_details_submitted', 'moved_to_outsource'] as $event) {
            $this->assertTrue(OperationsActivityLog::where('design_task_id', $task->id)->where('event', $event)->exists(), $event);
        }

        // Files download; the saved task is read-only; no duplicate task.
        Storage::disk('spaces')->put('p/board-v1.pdf', '%PDF');
        $this->actingAs($this->ops)->get(route('operations.outsource.files', [$task->task_id, 'po', 0]))->assertOk()->assertDownload('PO-123.pdf');
        $this->actingAs($this->ops)->get(route('operations.outsource.files', [$task->task_id, 'vendor', 0]))->assertOk()->assertDownload('quote.xlsx');
        $this->actingAs($this->ops)->get(route('operations.outsource.files', [$task->task_id, 'design', 0]))->assertOk()->assertDownload('board-v1.pdf');
        $this->actingAs($this->ops)->get(route('operations.outsource.files', [$task->task_id, 'vendor', 5]))->assertNotFound();

        $this->actingAs($this->ops)->get(route('operations.outsource.edit', $task->task_id))->assertOk()
            ->assertSee('Outsource Task')->assertSee('The deadline was short')->assertDontSee('Confirm Outsource Details');

        try {
            app(OutsourceDetailsService::class)->confirm($task, $this->ops, [
                'outsource_deadline' => now()->addDays(3)->format('Y-m-d\TH:i'), 'outsource_reason' => 'location_too_far', 'vendor_code' => 'V-101', 'media_type' => 'vinyl', 'square_feet' => 10, 'vendor_name' => 'X',
                'zoho_url' => 'https://books.zoho.in/po/1', 'design_file' => 'creative:0',
            ]);
            $this->fail('A second outsource task was created.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('outsource', $e->errors());
        }
        $this->assertSame(1, OperationsOutsourceJob::where('design_task_id', $task->id)->count());

        // Outsource Print shows it; In-house Print does not.
        $this->actingAs($this->ops)->get(route('operations.queue', ['tab' => 'outsource']))->assertOk()
            ->assertSee($task->task_id)->assertSee('PrintHub '.$this->tag)->assertSee('quote.xlsx')->assertSee('Verified')->assertDontSee('Outsource Pending');
        $this->actingAs($this->ops)->get(route('operations.queue', ['tab' => 'in_house']))->assertOk()->assertDontSee($task->task_id);
        $this->actingAs($this->ops)->get(route('operations.outsource.index'))->assertOk()->assertSee($task->task_id)->assertSee('View Details');
    }

    public function test_zoho_url_alone_is_enough_and_an_outdated_design_version_cannot_be_picked(): void
    {
        $task = $this->verifiedOutsource();
        $task->update(['printing_attachments' => array_merge($task->printing_attachments, [
            ['disk' => 'spaces', 'path' => 'p/board-v2-unreviewed.pdf', 'name' => 'board-v2-unreviewed.pdf', 'size' => 10, 'version' => 2],
        ])]);

        $data = ['outsource_deadline' => now()->addDays(3)->format('Y-m-d\TH:i'), 'outsource_reason' => 'location_too_far', 'vendor_code' => 'V-101', 'media_type' => 'backlit_flex', 'square_feet' => '50', 'vendor_name' => 'V', 'zoho_url' => 'https://books.zoho.in/po/77'];

        try {
            app(OutsourceDetailsService::class)->confirm($task->fresh(), $this->ops, $data + ['design_file' => 'creative:1']);
            $this->fail('A design file that is not the approved version was accepted.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('design_file', $e->errors());
        }

        $job = app(OutsourceDetailsService::class)->confirm($task->fresh(), $this->ops, $data + ['design_file' => 'creative:0']);
        $this->assertSame('https://books.zoho.in/po/77', $job->zoho_url);
        $this->assertNull($job->zoho_po_document);
    }

    public function test_outsource_details_are_refused_before_verification_outside_the_vertical_and_for_the_head(): void
    {
        $task = $this->submission();
        $task->update(['printing_method' => 'outsource', 'operations_status' => 'under_review']);

        $this->actingAs($this->ops)->get(route('operations.outsource.edit', $task->task_id))->assertNotFound();
        $data = ['outsource_deadline' => now()->addDays(3)->format('Y-m-d\TH:i'), 'outsource_reason' => 'location_too_far', 'vendor_code' => 'V-101', 'media_type' => 'backlit_flex', 'square_feet' => '5', 'vendor_name' => 'V', 'zoho_url' => 'https://z.example/po', 'design_file' => 'creative:0'];

        try {
            app(OutsourceDetailsService::class)->confirm($task->fresh(), $this->ops, $data);
            $this->fail('Outsource details were saved before verification.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('outsource', $e->errors());
        }

        $verified = $this->verifiedOutsource();
        $head = $this->user('operations_head');
        $other = $this->user('operations', ['operation_verticals' => ['outdoor']]);

        $this->actingAs($other)->get(route('operations.outsource.edit', $verified->task_id))->assertNotFound();
        $this->actingAs($head)->get(route('operations.outsource.edit', $verified->task_id))->assertForbidden(); // the Operations Head has the Calendar only

        foreach ([$head, $other, $this->designer] as $user) {
            try {
                app(OutsourceDetailsService::class)->confirm($verified, $user, $data);
                $this->fail("{$user->role} saved outsource details.");
            } catch (AuthorizationException) {
            }
        }
        $this->assertSame(0, OperationsOutsourceJob::where('design_task_id', $verified->id)->count());
    }

    public function test_sidebar_pages_and_dashboard_work_for_operations_and_are_closed_to_other_roles(): void
    {
        $this->submission();

        $page = $this->actingAs($this->ops)->get(route('operations.dashboard'))->assertOk()
            ->assertSee('Dashboard')->assertSeeInOrder(['Submission Job', 'Rework', 'Approved Jobs', 'Profile'])->assertDontSee('Correction Queue')
            ->assertSee('Yet to Review')->assertSee('Rework')->assertSee('Hold')->assertSee('Verified')->assertDontSee('data-status="outsource_pending"', false)->assertDontSee('data-status="outsource_details_pending"', false)->assertDontSee('Pending Operational Verification')
            ->assertSee('Client '.$this->tag)->assertDontSee('sidebar-soon', false);

        $this->actingAs($this->ops)->get(route('operations.queue'))->assertOk()->assertSee('Approved Jobs')->assertSee('Total Approved Printing')->assertSee('In-house Printing')->assertSee('Outsource Printing')
            ->assertSeeInOrder(['Task ID', 'Print ID', 'Zoho Project Number', 'Client Name', 'Media Type', 'Sq/Ft', 'Production Method', 'Flex Ready Deadline', 'Approved Date', 'Approved By', 'Current Printing Status', 'Action']);
        $this->actingAs($this->ops)->get(route('operations.queue', ['tab' => 'outsource']))->assertOk()->assertSee('Vendor Details')->assertDontSee('Flex Ready Deadline</th>', false);
        $this->actingAs($this->ops)->get(route('operations.rework.index'))->assertOk()->assertSee('Rework Jobs')->assertSee('Correction Details');
        $this->actingAs($this->ops)->get(route('operations.outsource.index'))->assertOk()->assertSee('Outsource jobs that passed operational verification');
        $this->actingAs($this->user('operations_head'))->get(route('operations.dashboard'))->assertForbidden(); // the Operations Head has the Calendar only

        foreach ([$this->designer, $this->bd] as $user) {
            foreach (['operations.dashboard', 'operations.queue', 'operations.outsource.index'] as $name) {
                $this->actingAs($user)->get(route($name))->assertForbidden();
            }
        }
    }
}
