<?php

namespace Tests\Feature\Operations;

use App\Livewire\Operations\IncomingSubmissions;
use App\Models\DesignTask;
use App\Models\User;
use App\Services\Operations\IncomingSubmissionService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Operational Team -> Screen 02, Incoming Submissions (web Livewire + mobile API).
 * Runs inside a transaction on a scratch/test DB that already has the schema (CLAUDE.md -> Testing).
 * Every row created here carries a random tag, and list assertions search for it, so rows that
 * already exist in the scratch copy never change the counts.
 */
class IncomingSubmissionsTest extends TestCase
{
    use DatabaseTransactions;

    private string $tag;

    private User $bd;

    private User $designerA;

    private User $designerB;

    protected function setUp(): void
    {
        parent::setUp();

        $db = (string) config('database.connections.'.config('database.default').'.database');
        $this->assertTrue(str_contains($db, 'test') || str_contains($db, 'scratch'), "Refusing to run against '{$db}'.");

        $this->tag = strtoupper(Str::random(6));
        $this->bd = $this->user('bd');
        $this->designerA = $this->user('designer', ['name' => 'Designer A '.$this->tag]);
        $this->designerB = $this->user('designer', ['name' => 'Designer B '.$this->tag]);
    }

    private function user(string $role, array $attributes = []): User
    {
        static $n = 0;
        $n++;
        $local = strtolower("{$role}{$n}.{$this->tag}");

        return User::create($attributes + [
            'name' => ucfirst($role).' '.$n,
            'username' => $local,
            'email' => "{$local}@adinn-test.com",
            'password' => 'Password@123',
            'role' => $role,
            'is_active' => true,
        ]);
    }

    private function ops(array $verticals, array $attributes = []): User
    {
        return $this->user('operations', $attributes + ['role_name' => 'Operation', 'operation_verticals' => $verticals]);
    }

    /** A ticket handed over to Operations (status completed + operations_status), tagged for searching. */
    private function submission(string $vertical, array $attributes = []): DesignTask
    {
        static $n = 0;
        $n++;

        return DesignTask::create($attributes + [
            'task_id' => "OPS{$this->tag}-{$n}",
            'assigned_at' => now()->subDays(5), 'assigned_by' => $this->bd->id,
            'task_name' => "Hoarding {$n}", 'vertical' => $vertical, 'task_nature' => 'creative_adaptation_requirements',
            'party_type' => 'client', 'party_name' => "Client {$this->tag} {$n}", 'contact_person' => 'Jo', 'mobile_number' => '9898989898',
            'priority' => 'medium', 'due_at' => now()->addDays(3), 'designer_id' => $this->designerA->id,
            'total_creatives' => 2, 'status' => 'completed', 'requirements' => [],
            'zoho_project_number' => "Z{$this->tag}{$n}",
            'operations_status' => 'received', 'operations_team' => 'outdoor',
            'operations_handed_over_at' => now()->subHours($n), 'operations_handed_over_by' => $this->designerA->id,
            'print_type' => 'solvent_backlit', 'print_material' => 'Backlit Flex', 'print_sq_ft' => 240,
            'requested_delivery_at' => '2027-01-20 11:00:00',
        ]);
    }

    private function list(User $user, array $query = [])
    {
        return $this->actingAs($user)->getJson('/api/v1/operations/submissions?'.http_build_query($query + ['search' => $this->tag, 'per_page' => 50]));
    }

    private function ids($response): array
    {
        return collect($response->json('data'))->pluck('print_job_id')->sort()->values()->all();
    }

    // ---- Vertical visibility ------------------------------------------------------------------

    public function test_users_see_only_submissions_in_their_own_verticals(): void
    {
        $signage = $this->submission('signage');
        $outdoor = $this->submission('outdoor');
        $fixtures = $this->submission('fixtures');

        $this->assertSame([$signage->task_id], $this->ids($this->list($this->ops(['signage']))->assertOk()));
        $this->assertSame([$outdoor->task_id], $this->ids($this->list($this->ops(['outdoor']))->assertOk()));
        $this->assertSame(
            collect([$signage->task_id, $fixtures->task_id])->sort()->values()->all(),
            $this->ids($this->list($this->ops(['signage', 'fixtures']))->assertOk())
        );
    }

    public function test_users_without_verticals_or_inactive_users_see_nothing(): void
    {
        $this->submission('signage');

        foreach ([$this->ops([]), $this->ops(['unknown_vertical']), $this->ops(['signage'], ['is_active' => false])] as $user) {
            $this->assertSame([], app(IncomingSubmissionService::class)->scopeFor($user)->where('task_id', 'like', "OPS{$this->tag}%")->pluck('id')->all());
        }

        $this->list($this->ops([]))->assertOk()->assertJsonPath('meta.total', 0);
        $this->actingAs($this->ops([]))->getJson('/api/v1/operations/submissions/filters')->assertOk()->assertJsonPath('verticals', []);
        $this->actingAs($this->ops([]))->get(route('operations.submissions.index'))->assertOk()->assertSee('No verticals are assigned to your account yet');
    }

    public function test_tickets_not_handed_over_are_never_listed(): void
    {
        $user = $this->ops(['outdoor']);
        $this->submission('outdoor', ['status' => 'prepare_printing_file', 'operations_status' => null]);
        $this->submission('outdoor', ['status' => 'in_progress', 'operations_status' => null]);
        $visible = $this->submission('outdoor');

        $this->assertSame([$visible->task_id], $this->ids($this->list($user)));
    }

    public function test_detail_page_and_api_return_404_outside_the_users_verticals(): void
    {
        $user = $this->ops(['signage']);
        $mine = $this->submission('signage');
        $other = $this->submission('outdoor');
        $notHanded = $this->submission('signage', ['status' => 'prepare_printing_file', 'operations_status' => null]);

        $this->actingAs($user)->get(route('operations.submissions.show', $mine->task_id))->assertOk()
            ->assertSee($mine->task_id)->assertSee('Backlit Flex')->assertDontSee('SOLVENT - BACKLIT') // Overview: Media Type, not the Print Type
           ->assertSee('20 Jan 2027, 11:00 AM');

        foreach ([$other->task_id, (string) $other->id, $notHanded->task_id, 'DT-NOPE-1'] as $id) {
            $this->actingAs($user)->get(route('operations.submissions.show', $id))->assertNotFound();
            $this->actingAs($user)->getJson('/api/v1/operations/submissions/'.$id)->assertNotFound();
        }

        $this->actingAs($user)->getJson('/api/v1/operations/submissions/'.$mine->task_id)->assertOk()
            ->assertJsonPath('data.print_job_id', $mine->task_id)
            ->assertJsonPath('data.print_type_label', 'SOLVENT - BACKLIT')
            ->assertJsonPath('data.material_and_area', 'Backlit Flex / 240 Sq. Ft.')
            // The web page above was opened by an Operations reviewer of this vertical: New -> Yet to Review.
            ->assertJsonPath('data.status_label', 'Yet to Review');
    }

    public function test_printing_files_and_links_are_limited_to_the_users_verticals(): void
    {
        Storage::fake('spaces');
        Storage::disk('spaces')->put('printing/art.pdf', '%PDF-1.4 test');
        $file = [['name' => 'art.pdf', 'path' => 'printing/art.pdf', 'disk' => 'spaces', 'size' => 13]];

        $user = $this->ops(['signage']);
        $mine = $this->submission('signage', ['printing_attachments' => $file]);
        $other = $this->submission('outdoor', ['printing_attachments' => $file]);

        // Web download (existing route): own vertical only.
        $this->actingAs($user)->get(route('tasks.printing-attachments.download', [$mine, 0]))->assertOk();
        $this->actingAs($user)->get(route('tasks.printing-attachments.download', [$other, 0]))->assertForbidden();

        // WeTransfer links: another vertical's ticket cannot be changed.
        $this->actingAs($user)->post(route('tasks.wetransfer-links.store', $other), ['link' => 'https://we.tl/t-x'])->assertForbidden();

        // API: a signed short-lived link, issued only after the vertical check.
        $url = $this->actingAs($user)->getJson('/api/v1/operations/submissions/'.$mine->task_id)->assertOk()->json('data.files.0.url');
        $this->assertStringContainsString('signature=', $url);
        auth()->forgetGuards();
        $this->get($url)->assertOk();
        $this->get(preg_replace('/signature=[^&]+/', 'signature=forged', $url))->assertForbidden();
        $this->get(str_replace('/files/'.$mine->id.'/', '/files/'.$other->id.'/', $url))->assertForbidden();

        $this->travel(11)->minutes();
        $this->get($url)->assertForbidden();
    }

    // ---- Filters, search, pagination -----------------------------------------------------------

    public function test_each_filter_and_combinations(): void
    {
        $user = $this->ops(['signage', 'outdoor']);
        $a = $this->submission('signage', ['print_type' => 'uv', 'operations_status' => 'under_review', 'designer_id' => $this->designerB->id, 'operations_handed_over_at' => Carbon::parse('2026-12-01 10:00')]);
        $b = $this->submission('outdoor', ['print_type' => 'uv', 'operations_handed_over_at' => Carbon::parse('2026-12-10 10:00')]);
        $c = $this->submission('signage', ['operations_status' => 'submitted', 'operations_handed_over_at' => Carbon::parse('2026-12-15 10:00')]);

        $this->assertSame([$a->task_id], $this->ids($this->list($user, ['status' => 'under_review'])));
        // "New" also covers tickets finished under the older flow ('submitted').
        $this->assertSame(collect([$b->task_id, $c->task_id])->sort()->values()->all(), $this->ids($this->list($user, ['status' => 'received'])));
        $this->assertSame([$b->task_id], $this->ids($this->list($user, ['zoho' => $b->zoho_project_number])));
        $this->assertSame(collect([$a->task_id, $c->task_id])->sort()->values()->all(), $this->ids($this->list($user, ['vertical' => 'signage'])));
        $this->assertSame(collect([$a->task_id, $b->task_id])->sort()->values()->all(), $this->ids($this->list($user, ['print_type' => 'uv'])));
        $this->assertSame([$a->task_id], $this->ids($this->list($user, ['designer' => $this->designerB->id])));
        $this->assertSame(collect([$b->task_id, $c->task_id])->sort()->values()->all(), $this->ids($this->list($user, ['date_from' => '2026-12-05'])));
        $this->assertSame([$b->task_id], $this->ids($this->list($user, ['date_from' => '2026-12-05', 'date_to' => '2026-12-12'])));
        $this->assertSame([$a->task_id], $this->ids($this->list($user, ['date_to' => '2026-12-01'])));

        // Combined filters are AND-ed.
        $this->assertSame([$a->task_id], $this->ids($this->list($user, ['print_type' => 'uv', 'vertical' => 'signage'])));
        $this->assertSame([], $this->ids($this->list($user, ['print_type' => 'uv', 'status' => 'received', 'vertical' => 'signage'])));

        // Search: Print Job ID, Zoho number or client.
        $this->assertSame([$c->task_id], $this->ids($this->list($user, ['search' => $c->task_id])));
        $this->assertSame([$b->task_id], $this->ids($this->list($user, ['search' => $b->zoho_project_number])));
        $this->assertSame([$a->task_id], $this->ids($this->list($user, ['search' => $a->party_name])));
        $this->assertSame([], $this->ids($this->list($user, ['search' => $this->tag.'%_'])), 'LIKE wildcards are literal.');
    }

    public function test_invalid_or_foreign_filters_are_rejected(): void
    {
        $user = $this->ops(['signage']);

        $this->list($user, ['vertical' => 'outdoor'])->assertStatus(422)->assertJsonValidationErrors(['vertical' => 'only filter by your own verticals']);
        $this->list($user, ['status' => 'teleported'])->assertStatus(422)->assertJsonValidationErrors('status');
        $this->list($user, ['print_type' => 'laser'])->assertStatus(422)->assertJsonValidationErrors('print_type');
        $this->list($user, ['designer' => $this->bd->id])->assertStatus(422)->assertJsonValidationErrors('designer');
        $this->list($user, ['date_from' => '2026-12-10', 'date_to' => '2026-12-01'])->assertStatus(422)->assertJsonValidationErrors('date_to');
        $this->list($user, ['date_from' => '10/12/2026'])->assertStatus(422)->assertJsonValidationErrors('date_from');
        $this->list($user, ['per_page' => 500])->assertStatus(422)->assertJsonValidationErrors('per_page');
    }

    public function test_api_pagination_meta(): void
    {
        $user = $this->ops(['outdoor']);
        foreach (range(1, 6) as $i) {
            $this->submission('outdoor');
        }

        $first = $this->actingAs($user)->getJson('/api/v1/operations/submissions?search='.$this->tag)->assertOk();
        $first->assertJsonCount(4, 'data')->assertJsonPath('meta.total', 6)->assertJsonPath('meta.from', 1)->assertJsonPath('meta.to', 4)->assertJsonPath('meta.last_page', 2);

        $second = $this->actingAs($user)->getJson('/api/v1/operations/submissions?page=2&search='.$this->tag)->assertOk();
        $second->assertJsonCount(2, 'data')->assertJsonPath('meta.from', 5)->assertJsonPath('meta.to', 6);
        $this->assertSame([], array_intersect($this->ids($first), $this->ids($second)), 'Pages never overlap.');
    }

    public function test_filter_options_contain_only_the_users_verticals(): void
    {
        $this->actingAs($this->ops(['fixtures', 'signage']))->getJson('/api/v1/operations/submissions/filters')->assertOk()
            ->assertJsonPath('verticals', [['key' => 'fixtures', 'label' => 'Fixtures'], ['key' => 'signage', 'label' => 'Signage']])
            // New, Yet to Review, Hold, Resubmitted: verified jobs are on Approved Jobs, Rework jobs on Rework.
            ->assertJsonCount(4, 'statuses')
            ->assertJsonMissing(['key' => 'approved'])->assertJsonMissing(['key' => 'correction_required'])->assertJsonMissing(['key' => 'outsource_details_pending'])->assertJsonMissing(['key' => 'outsource_pending'])
            ->assertJsonCount(count(DesignTask::PRINT_TYPES), 'print_types')
            ->assertJsonPath('print_types.'.(count(DesignTask::PRINT_TYPES) - 1), ['key' => 'other', 'label' => 'OTHER']);
    }

    // ---- Web (Livewire) ----------------------------------------------------------------------

    public function test_livewire_table_filters_paginates_and_clears(): void
    {
        $user = $this->ops(['signage', 'outdoor']);
        foreach (range(1, 11) as $i) {
            $this->submission('signage');
        }
        $outdoor = $this->submission('outdoor', ['print_type' => 'fabric', 'print_material' => 'Reflective vinyl sheet']);

        // Submission Job: 10 rows per page by default.
        $component = Livewire::actingAs($user)->test(IncomingSubmissions::class)->set('search', $this->tag)
            ->assertSeeHtml('Showing 1&ndash;10 of 12 records')
            ->assertSee('Task ID')->assertSee('Print ID')->assertSee('Campaign Date')->assertSee('PF-')->assertDontSee('Requested Delivery Date')
            ->assertDontSee('Flex Ready Deadline');

        $component->call('nextPage')->assertSeeHtml('Showing 11&ndash;12 of 12 records');

        // Rows per page: 10, 25 or 50; changing it goes back to page 1; any other value falls back to 10.
        $component->set('perPage', 25)->assertSet('paginators.page', 1)->assertSeeHtml('Showing 1&ndash;12 of 12 records');
        $component->set('perPage', 7)->assertSet('perPage', 10)->assertSeeHtml('Showing 1&ndash;10 of 12 records');

        $component->set('mediaType', 'reflective_vinyl')->assertSeeHtml('of 1 record</span>')->assertSee($outdoor->task_id)->assertSet('paginators.page', 1);

        $component->call('clearFilters')->assertSet('mediaType', '')->assertSet('search', '')->assertDispatched('ops-filters-cleared');
    }

    public function test_livewire_refuses_a_foreign_vertical_from_the_url(): void
    {
        $user = $this->ops(['signage']);
        $mine = $this->submission('signage');
        $this->submission('outdoor');

        Livewire::withQueryParams(['vertical' => 'outdoor', 'search' => $this->tag])->actingAs($user)->test(IncomingSubmissions::class)
            ->assertSet('vertical', '')
            ->assertSee('You can only filter by your own verticals.')
            ->assertSee($mine->task_id)
            ->assertSeeHtml('of 1 record</span>');
    }

    public function test_header_search_event_updates_the_table(): void
    {
        $user = $this->ops(['outdoor']);
        $a = $this->submission('outdoor');
        $b = $this->submission('outdoor');

        Livewire::actingAs($user)->test(IncomingSubmissions::class)
            ->dispatch('ops-search', term: '  '.$b->task_id.' ')
            ->assertSet('search', $b->task_id)
            ->assertSee($b->task_id)->assertDontSee($a->task_id);
    }

    public function test_page_shell_sidebar_and_login_landing(): void
    {
        $user = $this->ops(['outdoor'], ['password' => 'OpsPass@2026']);
        $this->submission('outdoor');

        $this->post(route('login'), ['login' => $user->email, 'password' => 'OpsPass@2026'])->assertRedirect(route('operations.submissions.index'));

        $html = $this->get(route('operations.submissions.index'))->assertOk()
            ->assertSee('Submission Job')->assertSee('Operational Team')->assertSee('ADINN workspace')->assertSee('Printing ERP')
            ->assertSeeInOrder(['Dashboard', 'Submission Job', 'Rework', 'Approved Jobs', 'Collection Monitoring', 'Profile', 'Logout'])
            ->assertSeeHtml('data-testid="ops-sidebar-logout"')->assertSee(route('operations.collection.index'), false)
            ->assertDontSee('Incoming Submissions')->assertDontSee('Correction Queue')->assertDontSee('Outsource Tasks')
            ->assertDontSee('sidebar-soon', false)->assertDontSee('Job Monitoring')
            ->assertSee('class="ops-crumbs"', false)->assertSee('images/adinn-logo.png', false)
            ->assertSee('Search Task ID, Print ID or client', false)->assertSee('incoming</span>', false)
            ->assertSee('css/operations.css', false)->assertSee('css/operations-shell.css', false)
            ->getContent();

        $this->assertMatchesRegularExpression('/sidebar-count[^>]*>\s*\d+\s*</', $html, 'Submission Job shows its count of New jobs.');
        $this->get(route('operations.home'))->assertRedirect(route('operations.dashboard'));
    }

    // ---- Role boundaries ---------------------------------------------------------------------

    public function test_other_roles_and_guests_cannot_use_the_operations_screens(): void
    {
        $task = $this->submission('outdoor');

        $this->get(route('operations.submissions.index'))->assertRedirect(route('login'));
        $this->getJson('/api/v1/operations/submissions')->assertUnauthorized();

        foreach (['admin', 'bd', 'designer', 'designer_head'] as $role) {
            $other = $this->user($role);
            $this->actingAs($other)->get(route('operations.submissions.index'))->assertForbidden();
            $this->actingAs($other)->get(route('operations.submissions.show', $task->task_id))->assertForbidden();
        }

        // BD and Designer can use the app, but not the Operations endpoints.
        foreach (['bd', 'designer'] as $role) {
            Sanctum::actingAs($this->user($role));
            $this->getJson('/api/v1/operations/submissions')->assertForbidden();
        }

        // Operations users cannot reach Admin pages.
        $this->actingAs($this->ops(['outdoor']))->get(route('admin.operation-onboarding.create'))->assertForbidden();
    }

    public function test_operations_users_can_sign_in_to_the_mobile_app(): void
    {
        $user = $this->ops(['outdoor'], ['password' => 'OpsPass@2026']);

        $token = $this->postJson('/api/v1/login', ['login' => $user->email, 'password' => 'OpsPass@2026', 'device_name' => 'test'])
            ->assertOk()->json('token');
        $this->assertNotEmpty($token);

        $this->withToken($token)->getJson('/api/v1/operations/submissions')->assertOk();
    }
    // ---- Screen 02 refinement: Media Type, five statuses, filters ----------------------------

    public function test_media_type_is_read_from_the_project_and_never_entered(): void
    {
        $mk = fn (array $attrs) => new DesignTask($attrs + ['task_name' => 'Job', 'requirements' => []]);

        $this->assertSame('backlit_flex', $mk(['print_material' => 'Backlit Star Flex'])->mediaType());
        $this->assertSame('backlit_flex', $mk(['print_type' => 'solvent_backlit'])->mediaType());
        $this->assertSame('frontlit_flex', $mk(['print_material' => 'Front-lit flex'])->mediaType());
        $this->assertSame('nonlit_blackback_flex', $mk(['requirements' => ['material' => 'Non-lit black back flex', 'board_type' => 'Static']])->mediaType());
        $this->assertSame('nonlit_whiteback_flex', $mk(['task_name' => 'Store whiteback flex standee'])->mediaType());
        $this->assertSame('vinyl', $mk(['requirements' => ['description' => 'Print on vinyl, then laminate']])->mediaType());
        $this->assertSame('one_way_vision', $mk(['print_type' => 'one_way_vision'])->mediaType());
        $this->assertSame('lamination_film', $mk(['print_material' => 'Lamination film roll'])->mediaType());
        $this->assertSame('plotter_vinyl', $mk(['print_material' => 'Plotter cut vinyl letters'])->mediaType());
        // At the same position the longer, more specific name wins.
        $this->assertSame('reflective_vinyl', $mk(['print_material' => 'Reflective vinyl'])->mediaType());
        $this->assertSame('reflective_flex', $mk(['print_material' => 'Reflective flex'])->mediaType());
        $this->assertSame('fabric_frontlit', $mk(['print_material' => 'Fabric frontlit'])->mediaType());
        $this->assertSame('fabric_nonlit', $mk(['print_material' => 'Fabric non-lit'])->mediaType());
        $this->assertSame('matt_finish_vinyl', $mk(['print_material' => 'Matte finish vinyl'])->mediaType());
        $this->assertSame('glossy_finish_vinyl', $mk(['print_material' => 'Glossy vinyl'])->mediaType());
        // Material from the handover wins over the task name; the earliest mention wins within one value.
        $this->assertSame('frontlit_flex', $mk(['print_material' => 'Frontlit board', 'task_name' => 'Backlit series'])->mediaType());
        $this->assertSame('vinyl', $mk(['print_material' => 'Vinyl over backlit'])->mediaType());
        // Nothing mentioned, or only a generic word -> no Media Type.
        $this->assertNull($mk(['print_material' => 'Star Flex', 'task_name' => 'Hoarding'])->mediaType());
        $this->assertNull($mk(['print_type' => 'solvent_nonlit'])->mediaType());
        $this->assertNull($mk(['print_type' => 'eco_solvent_lamination'])->mediaType());
    }

    public function test_media_type_filter_lists_all_fourteen_types_and_combines_with_other_filters(): void
    {
        $user = $this->ops(['signage', 'outdoor']);
        $backlit = $this->submission('signage');
        $vinyl = $this->submission('outdoor', ['print_type' => 'uv', 'print_material' => 'Reflective vinyl']);
        $none = $this->submission('outdoor', ['print_type' => 'uv', 'print_material' => 'Star Flex']);
        $heldVinyl = $this->submission('signage', ['print_type' => 'uv', 'print_material' => 'Reflective vinyl', 'operations_status' => 'hold']);

        $this->list($user)->assertOk()->assertJsonPath('data.0.media_type', fn ($v) => in_array($v, ['backlit_flex', 'reflective_vinyl', null], true));
        $this->assertEqualsCanonicalizing([$vinyl->task_id, $heldVinyl->task_id], $this->ids($this->list($user, ['media_type' => 'reflective_vinyl'])));
        $this->assertSame([$backlit->task_id], $this->ids($this->list($user, ['media_type' => 'backlit_flex'])));
        $this->assertSame([], $this->ids($this->list($user, ['media_type' => 'lamination_film'])));
        $this->list($user, ['media_type' => 'flex'])->assertStatus(422)->assertJsonValidationErrors('media_type');
        $this->list($user, ['media_type' => 'acrylic'])->assertStatus(422);
        // Together with the status, vertical and search filters.
        $this->assertSame([$heldVinyl->task_id], $this->ids($this->list($user, ['media_type' => 'reflective_vinyl', 'status' => 'hold'])));
        $this->assertSame([$vinyl->task_id], $this->ids($this->list($user, ['media_type' => 'reflective_vinyl', 'vertical' => 'outdoor'])));
        $this->assertSame([], $this->ids($this->list($user, ['media_type' => 'reflective_vinyl', 'search' => $backlit->task_id])));

        $options = app(IncomingSubmissionService::class)->filterOptions($user)['media_types'];
        $this->assertSame([
            'Frontlit Flex', 'Backlit Flex', 'Nonlit Blackback Flex', 'Nonlit Whiteback Flex', 'Reflective Flex', 'Vinyl', 'One Way Vision',
            'Fabric Nonlit', 'Fabric Frontlit', 'Reflective Vinyl', 'Plotter Vinyl', 'Lamination Film', 'Matt Finish Vinyl', 'Glossy Finish Vinyl',
        ], array_values($options));
        $this->assertSame('Reflective Vinyl', app(IncomingSubmissionService::class)->summary($vinyl)['media_type_label']);
        $this->assertNull(app(IncomingSubmissionService::class)->summary($none)['media_type_label']);

        Livewire::actingAs($user)->test(IncomingSubmissions::class)->set('search', $this->tag)
            ->assertSeeInOrder(['All media types', 'Frontlit Flex', 'Backlit Flex', 'Glossy Finish Vinyl'])
            ->set('mediaType', 'reflective_vinyl')->assertSeeHtml('of 2 records</span>')->assertSee($vinyl->task_id)->assertDontSee($backlit->task_id)
            ->set('status', 'hold')->assertSeeHtml('of 1 record</span>')->assertSee($heldVinyl->task_id)
            ->set('mediaType', '')->set('status', '')->assertSeeHtml('of 4 records</span>');
    }

    public function test_refined_page_has_five_statuses_no_date_filter_and_the_media_type_column(): void
    {
        $user = $this->ops(['roadshow', 'pop_offsets', 'events_activations']);
        $resubmitted = $this->submission('roadshow', ['operations_status' => 'resubmitted']);

        $component = Livewire::actingAs($user)->test(IncomingSubmissions::class)->set('search', $this->tag)
            ->assertSee('Media Type')->assertDontSee('Print Type')
            ->assertDontSee('Submission Date')->assertDontSee('Select Date Range')
            ->assertSeeInOrder(['Task ID', 'Print ID', 'Zoho Project Number', 'Client', 'Vertical', 'Designer Name', 'Media Type', 'Campaign Date', 'Action', 'Current Status'])
            ->assertSeeInOrder(['All statuses', 'Yet to Review', 'Hold', 'Resubmitted'])->assertDontSeeHtml('<option value="received">') // no separate "New" status
            ->assertDontSeeHtml('<option value="approved">')->assertDontSeeHtml('<option value="correction_required">')
            // The two Outsource statuses are not offered in the Status dropdown.
            ->assertDontSee('Outsource Details Pending')->assertDontSee('Outsource Pending')
            ->assertDontSee('Pending Operational Verification')->assertDontSee('Scheduled')
            ->assertSeeInOrder(['All verticals', 'RoadShow', 'POP and Offsets', 'Events and Activations'])
            ->assertSeeHtml('sj-status sj-st-resub')
            ->assertSee($resubmitted->task_id)
            ->assertSeeHtml('of 1 record</span>');

        $component->set('status', 'resubmitted')->assertSee($resubmitted->task_id);
        $component->set('status', 'verified')->assertSet('status', '');
        // An Outsource status typed into the URL is refused (server-side), never used as a filter.
        $component->set('status', 'outsource_pending')->assertSet('status', '')->assertSee('The filter was cleared.');
        $this->list($user, ['status' => 'outsource_details_pending'])->assertStatus(422)->assertJsonValidationErrors('status');
    }
}
