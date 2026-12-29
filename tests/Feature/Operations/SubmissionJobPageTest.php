<?php

namespace Tests\Feature\Operations;

use App\Livewire\Operations\IncomingSubmissions;
use App\Models\DesignTask;
use App\Models\User;
use App\Services\Operations\IncomingSubmissionService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Operational Team shell (sidebar + header) and the Submission Job page: layout, incoming count,
 * rows per page, Status dropdown, Approved Job > Outsource, breadcrumbs, other roles untouched,
 * and hostile input (escaping, LIKE wildcards, tampered URL values).
 */
class SubmissionJobPageTest extends TestCase
{
    use DatabaseTransactions;

    private string $tag;

    private User $bd;

    private User $designer;

    protected function setUp(): void
    {
        parent::setUp();

        $db = (string) config('database.connections.'.config('database.default').'.database');
        $this->assertTrue(str_contains($db, 'test') || str_contains($db, 'scratch'), "Refusing to run against '{$db}'.");

        $this->tag = strtoupper(Str::random(6));
        $this->bd = $this->user('bd');
        $this->designer = $this->user('designer', ['name' => 'Designer '.$this->tag]);
    }

    private function user(string $role, array $attributes = []): User
    {
        static $n = 0;
        $n++;
        $local = strtolower("{$role}{$n}.sj{$this->tag}");

        return User::create($attributes + [
            'name' => ucfirst($role).' '.$n, 'username' => $local, 'email' => "{$local}@adinn-test.com",
            'password' => 'Password@123', 'role' => $role, 'is_active' => true,
        ]);
    }

    private function ops(array $verticals = ['signage', 'outdoor'], array $attributes = []): User
    {
        return $this->user('operations', $attributes + ['name' => 'Arjun Sekar', 'operation_verticals' => $verticals]);
    }

    private function job(string $vertical = 'signage', array $attributes = []): DesignTask
    {
        static $n = 0;
        $n++;

        $task = DesignTask::create($attributes + [
            'task_id' => "SJ{$this->tag}-{$n}", 'assigned_at' => now()->subDays(5), 'assigned_by' => $this->bd->id,
            'task_name' => "Board {$n}", 'vertical' => $vertical, 'task_nature' => 'creative_adaptation_requirements',
            'party_type' => 'client', 'party_name' => "Client {$this->tag} {$n}", 'contact_person' => 'Jo', 'mobile_number' => '9898989898',
            'priority' => 'medium', 'due_at' => now()->addDays(3), 'designer_id' => $this->designer->id,
            'total_creatives' => 1, 'status' => 'completed', 'requirements' => [],
            'zoho_project_number' => "ZP{$this->tag}{$n}", 'operations_status' => 'received', 'operations_team' => $vertical,
            'operations_handed_over_at' => now()->subHours($n), 'operations_handed_over_by' => $this->designer->id,
            'print_type' => 'solvent_backlit', 'print_material' => 'Backlit Flex', 'print_sq_ft' => 120,
            'requested_delivery_at' => '2026-12-23 11:00:00',
        ]);
        $task->update(['print_id' => IncomingSubmissionService::printId($task->task_id)]);

        return $task->fresh();
    }

    // ---- Shell ---------------------------------------------------------------------------------

    public function test_operations_shell_has_the_reference_sidebar_and_header(): void
    {
        $user = $this->ops();
        $this->job();

        $html = $this->actingAs($user)->get(route('operations.submissions.index'))->assertOk()
            ->assertSee('workspace-shell ops-shell', false)
            ->assertSee('images/adinn-logo.png', false)->assertSee('Printing ERP')
            ->assertSeeInOrder(['Operations', 'Dashboard', 'Submission Job', 'Approved Job', 'Profile'])
            ->assertSee('Operational Team')->assertSee('ADINN workspace')
            // Header: breadcrumb, the existing notification bell and the user chip (initials, name, role).
            ->assertSeeInOrder(['ops-crumbs', 'Operations', 'Submission Job'], false)
            ->assertSee('wire:name="notification-bell"', false)
            ->assertSee('<span class="ops-user-avatar">AS</span>', false)->assertSee('Arjun Sekar')
            ->assertDontSee('topbar-role-pill', false)
            // The profile menu keeps Profile and Logout.
            ->assertSee('role="menuitem">Profile</a>', false)->assertSee('Logout')
            ->getContent();

        $this->assertMatchesRegularExpression('#<a href="'.preg_quote(route('operations.submissions.index'), '#').'" class="active">#', $html, 'Submission Job is the active menu item.');
    }

    public function test_other_modules_keep_their_own_shell(): void
    {
        foreach (['bd' => 'bd.dashboard', 'designer' => 'designer.dashboard', 'designer_head' => 'designer-head.dashboard'] as $role => $route) {
            $this->actingAs($this->user($role))->get(route($route))->assertOk()
                ->assertDontSee('ops-shell', false)->assertDontSee('operations-shell.css', false)
                ->assertSee('Design Task Manager')->assertSee('topbar-role-pill', false);
        }
    }

    // ---- Submission Job page ---------------------------------------------------------------------

    public function test_incoming_count_counts_new_yet_to_review_and_resubmitted_in_my_verticals(): void
    {
        $user = $this->ops(['signage']);
        $before = app(IncomingSubmissionService::class)->incomingCount($user);

        $this->job('signage');
        $this->job('signage', ['operations_status' => 'under_review']);
        $this->job('signage', ['operations_status' => 'resubmitted']);
        $this->job('signage', ['operations_status' => 'hold']);
        $this->job('signage', ['operations_status' => 'approved']);
        $this->job('signage', ['operations_status' => 'correction_required', 'status' => 'rework']);
        $this->job('outdoor'); // another vertical

        $count = app(IncomingSubmissionService::class)->incomingCount($user);
        $this->assertSame($before + 3, $count);

        Livewire::actingAs($user)->test(IncomingSubmissions::class)
            ->assertSeeHtml('data-testid="sj-incoming">'.$count.' incoming</span>')
            ->assertSee('Manage and review incoming printing jobs submitted by the Designer Team.');
    }

    public function test_rows_show_the_reference_columns_and_formats(): void
    {
        $user = $this->ops(['signage']);
        $job = $this->job('signage', ['operations_status' => 'under_review']);

        Livewire::actingAs($user)->test(IncomingSubmissions::class)->set('search', $job->task_id)
            ->assertSee($job->task_id)->assertSee($job->print_id)->assertSee($job->zoho_project_number)->assertSee($job->party_name)
            ->assertSee('Signage')->assertSee('Designer '.$this->tag)->assertSee('Backlit Flex')->assertSee('23 Dec 2026')
            ->assertSeeHtml('sj-status sj-st-review">Yet to Review</span>')
            ->assertSeeHtml('href="'.route('operations.submissions.show', $job->task_id).'"');
    }

    public function test_status_dropdown_leaves_out_the_verified_statuses(): void
    {
        $this->assertSame(['received', 'under_review', 'hold', 'resubmitted'], array_keys(IncomingSubmissionService::filterStatuses()));

        $user = $this->ops(['signage']);
        $out = $this->job('signage', ['operations_status' => 'outsource_pending', 'printing_method' => 'outsource']);

        // A verified job leaves Submission Job (it is on Approved Jobs); the dropdown leaves the status out.
        Livewire::actingAs($user)->test(IncomingSubmissions::class)->set('search', $out->task_id)
            ->assertDontSee($out->task_id)->assertDontSeeHtml('sj-st-ok">Outsource Pending</span>')
            ->assertDontSeeHtml('<option value="outsource_pending">')->assertDontSeeHtml('<option value="outsource_details_pending">');

        Livewire::withQueryParams(['status' => 'outsource_details_pending'])->actingAs($user)->test(IncomingSubmissions::class)
            ->assertSet('status', '')->assertSee('The filter was cleared.');
    }

    public function test_rows_per_page_from_the_url_is_limited_to_the_offered_values(): void
    {
        $user = $this->ops(['signage']);
        foreach (range(1, 12) as $i) {
            $this->job('signage');
        }

        Livewire::withQueryParams(['per_page' => 1000, 'search' => $this->tag])->actingAs($user)->test(IncomingSubmissions::class)
            ->assertSet('perPage', 10)->assertSeeHtml('Showing 1&ndash;10 of 12 records');
        Livewire::withQueryParams(['per_page' => 50, 'search' => $this->tag])->actingAs($user)->test(IncomingSubmissions::class)
            ->assertSet('perPage', 50)->assertSeeHtml('Showing 1&ndash;12 of 12 records');
    }

    // ---- Approved Job and breadcrumbs -------------------------------------------------------------

    public function test_approved_job_outsource_tab_lists_jobs_waiting_for_details(): void
    {
        $user = $this->ops(['signage']);
        $waiting = $this->job('signage', ['operations_status' => 'outsource_details_pending', 'printing_method' => 'outsource']);

        $this->actingAs($user)->get(route('operations.queue', ['tab' => 'outsource']))->assertOk()
            ->assertSee('<h1>Approved Jobs</h1>', false)->assertDontSee('Correction Queue')
            ->assertSee($waiting->task_id)->assertSee('Outsource Details Pending')->assertSee('Fill Details')
            ->assertSee('href="'.route('operations.outsource.edit', $waiting->task_id).'"', false);

        // The Dashboard has no Outsource cards: these jobs are found in Approved Jobs > Outsource Printing.
        $this->actingAs($user)->get(route('operations.dashboard'))->assertOk()
            ->assertDontSee('data-status="outsource_details_pending"', false)->assertDontSee('data-status="outsource_pending"', false)->assertSee('data-status="approved"', false);
    }

    public function test_breadcrumbs_live_in_the_header(): void
    {
        $user = $this->ops(['signage']);
        $job = $this->job('signage');

        $this->actingAs($user)->get(route('operations.submissions.show', $job->task_id))->assertOk()
            ->assertSeeInOrder(['class="ops-crumbs"', '>Operations</a>', '>Submission Jobs</a>', '<span aria-current="page">Review</span>'], false)
            ->assertDontSee('class="opsr-crumbs"', false);

        $this->actingAs($user)->get(route('operations.outsource.index'))->assertOk()
            ->assertSeeInOrder(['class="ops-crumbs"', '>Approved Jobs</a>', 'Outsource Tasks'], false);
    }

    // ---- Hostile input ----------------------------------------------------------------------------

    public function test_client_names_are_escaped(): void
    {
        $user = $this->ops(['signage']);
        $job = $this->job('signage', ['party_name' => '<script>alert("x")</script> '.$this->tag]);

        Livewire::actingAs($user)->test(IncomingSubmissions::class)->set('search', $job->task_id)
            ->assertDontSeeHtml('<script>alert("x")</script>')
            ->assertSeeHtml('&lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt;');
    }

    public function test_count_cards_show_my_verticals_only(): void
    {
        $user = $this->ops(['signage']);
        $service = app(IncomingSubmissionService::class);
        $before = $service->statusCounts($user);

        $this->job('signage');
        $this->job('signage', ['operations_status' => 'under_review']);
        $this->job('signage', ['operations_status' => 'approved']);
        $this->job('signage', ['operations_status' => 'outsource_pending']);
        $this->job('signage', ['operations_status' => 'correction_required', 'status' => 'rework']);
        $this->job('signage', ['operations_status' => 'hold']);
        $this->job('signage', ['operations_status' => 'resubmitted']);
        $this->job('outdoor', ['operations_status' => 'approved']); // another vertical
        $this->job('outdoor', ['operations_status' => 'hold']);

        $after = $service->statusCounts($user);
        // Total = every listed job (new, yet to review, hold, resubmitted); approved and rework jobs are listed elsewhere.
        $this->assertSame($before['total'] + 4, $after['total']);
        $this->assertSame($before['yet_to_review'] + 1, $after['yet_to_review']);
        $this->assertSame($before['hold'] + 1, $after['hold']);
        $this->assertSame($before['resubmitted'] + 1, $after['resubmitted']);
        $this->assertSame($before['incoming'] + 3, $after['incoming']);
        $this->assertSame($before['approved'] + 2, $after['approved']);
        $this->assertSame($before['under_review'] + 1, $after['under_review']);
        $this->assertSame($before['correction_required'] + 1, $after['correction_required']);
        $this->assertSame($service->incomingCount($user), $after['incoming']);

        Livewire::actingAs($user)->test(IncomingSubmissions::class)
            ->assertSeeInOrder(['Total', 'Yet to Review', 'Hold', 'Resubmitted'])
            ->assertSeeHtml('data-testid="sj-card-total">'.$after['total'].'</b>')
            ->assertSeeHtml('data-testid="sj-card-yet">'.$after['yet_to_review'].'</b>')
            ->assertSeeHtml('data-testid="sj-card-hold">'.$after['hold'].'</b>')
            ->assertSeeHtml('data-testid="sj-card-resubmitted">'.$after['resubmitted'].'</b>')
            ->call('$set', 'status', 'hold')->assertSet('status', 'hold')->assertHasNoErrors()
            ->assertSeeHtml('class="sjx-stat is-hold is-active"')
            ->call('$set', 'status', 'resubmitted')->assertSet('status', 'resubmitted')->assertHasNoErrors()
            ->call('clearFilters')->assertSet('status', '');
    }

    public function test_search_treats_wildcards_and_quotes_as_plain_text(): void
    {
        $user = $this->ops(['signage']);
        $job = $this->job('signage');

        foreach (['%', '_', "' OR 1=1 --", '\\'] as $term) {
            Livewire::actingAs($user)->test(IncomingSubmissions::class)->set('search', $term)
                ->assertOk()->assertDontSee($job->task_id);
            Livewire::actingAs($user)->test(IncomingSubmissions::class)->set('zoho', $term)
                ->assertOk()->assertDontSee($job->task_id);
        }
        // The same job is found by its own Task ID: the search works, it just never matches wildcards.
        Livewire::actingAs($user)->test(IncomingSubmissions::class)->set('search', $job->task_id)->assertSee($job->task_id);

        // Over-long input is refused rather than run.
        Sanctum::actingAs($user);
        $this->getJson('/api/v1/operations/submissions?search='.str_repeat('a', 101))->assertStatus(422)->assertJsonValidationErrors('search');
    }

    public function test_a_job_in_another_vertical_is_never_shown_or_opened(): void
    {
        $user = $this->ops(['signage']);
        $foreign = $this->job('outdoor');

        Livewire::actingAs($user)->test(IncomingSubmissions::class)->set('search', $foreign->task_id)->assertDontSee($foreign->task_id);
        $this->actingAs($user)->get(route('operations.submissions.show', $foreign->task_id))->assertNotFound();
        $this->actingAs($user)->get(route('operations.outsource.edit', $foreign->task_id))->assertNotFound();
        Sanctum::actingAs($user);
        $this->getJson('/api/v1/operations/submissions/'.$foreign->task_id)->assertNotFound();
        $this->getJson('/api/v1/operations/submissions/'.$foreign->task_id.'/review')->assertNotFound();
    }
}
