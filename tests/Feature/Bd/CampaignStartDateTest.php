<?php

namespace Tests\Feature\Bd;

use App\Http\Controllers\Bd\TaskController;
use App\Models\DesignTask;
use App\Models\User;
use App\Services\Operations\SubmissionOverview;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Campaign Start Date: mandatory for every vertical when a BD creates a task, editable, shown to Operations. Scratch DB only. */
class CampaignStartDateTest extends TestCase
{
    use DatabaseTransactions;

    private User $bd;

    private User $designer;

    protected function setUp(): void
    {
        parent::setUp();
        $db = (string) config('database.connections.'.config('database.default').'.database');
        $this->assertTrue(str_contains($db, 'test') || str_contains($db, 'scratch'), "Refusing to run against '{$db}'.");
        Notification::fake();
        Storage::fake('spaces');
        [$this->bd, $this->designer] = array_map(fn ($role) => User::create(['name' => $role, 'username' => $n = strtolower($role.Str::random(8)), 'email' => "{$n}@adinn-test.com", 'password' => 'Password@123', 'role' => $role, 'is_active' => true]), ['bd', 'designer']);
    }

    private function payload(array $o = []): array
    {
        return $o + [
            'task_name' => 'Hoarding', 'vertical' => 'outdoor', 'task_nature' => 'creative_adaptation', 'party_type' => 'client', 'party_name' => 'Acme', 'contact_person' => 'Jo', 'mobile_number' => '9876543210',
            'priority' => 'high', 'due_at' => now()->addHours(5)->format('Y-m-d H:i:s'), 'designer_id' => $this->designer->id, 'total_creatives' => 2, 'description' => 'Adapt', 'outdoor_type' => 'Unipole', 'board_type' => 'Static',
            'campaign_start_date' => now()->addDays(9)->format('Y-m-d'), 'dimension_rows' => [['name' => 'A', 'width' => '20', 'height' => '10', 'unit' => 'feet']],
        ];
    }

    public function test_every_vertical_needs_a_future_date(): void
    {
        $this->actingAs($this->bd)->get(route('bd.tasks.create'))->assertOk()->assertSee('name="campaign_start_date"', false)->assertSee('Campaign Start Date *');
        foreach (array_keys(TaskController::VERTICALS) as $vertical) {
            $this->post(route('bd.tasks.store'), $this->payload(['vertical' => $vertical, 'campaign_start_date' => '']))->assertSessionHasErrors('campaign_start_date');
        }
        $this->post(route('bd.tasks.store'), $this->payload(['campaign_start_date' => now()->subDay()->format('Y-m-d')]))->assertSessionHasErrors('campaign_start_date');
    }

    public function test_it_is_saved_edited_with_history_and_shown_to_operations(): void
    {
        $this->actingAs($this->bd)->post(route('bd.tasks.store'), $this->payload())->assertSessionHasNoErrors();
        $task = DesignTask::where('assigned_by', $this->bd->id)->latest('id')->firstOrFail();
        $this->assertSame(now()->addDays(9)->format('Y-m-d'), $task->campaign_start_date->format('Y-m-d'));
        $this->assertArrayNotHasKey('campaign_start_date', $task->requirements);
        $this->assertSame(now()->addDays(9)->format('d M Y'), app(SubmissionOverview::class)->campaignDelivery($task)['Campaign Date']);
        $this->get(route('bd.tasks.show', $task))->assertOk()->assertSee('Campaign Start Date');

        $edit = ['priority' => 'high', 'due_at' => now()->addHours(5)->format('Y-m-d\TH:i'), 'total_creatives' => 2];
        $this->get(route('bd.tasks.edit', $task))->assertOk()->assertSee('name="campaign_start_date"', false);
        $this->put(route('bd.tasks.update', $task), $edit)->assertSessionHasErrors('campaign_start_date');
        $this->put(route('bd.tasks.update', $task), $edit + ['campaign_start_date' => $new = now()->addDays(12)->format('Y-m-d')])->assertSessionHasNoErrors();
        $this->assertSame($new, $task->fresh()->campaign_start_date->format('Y-m-d'));
        $this->assertDatabaseHas('design_task_edit_histories', ['design_task_id' => $task->id, 'field_name' => 'Campaign Start Date', 'new_value' => now()->addDays(12)->format('d M Y')]);

        // Already started: the other fields can still be edited. Older tasks may stay without a date.
        $task->fresh()->forceFill(['campaign_start_date' => now()->subDays(2)])->save();
        $this->put(route('bd.tasks.update', $task), $edit + ['campaign_start_date' => now()->subDays(2)->format('Y-m-d')])->assertSessionHasNoErrors();
        $task->fresh()->forceFill(['campaign_start_date' => null])->save();
        $this->put(route('bd.tasks.update', $task), $edit)->assertSessionHasNoErrors();
    }

    public function test_a_draft_keeps_it_and_an_app_without_the_field_still_creates_tasks(): void
    {
        $date = now()->addDays(9)->format('Y-m-d');
        $this->actingAs($this->bd)->post(route('bd.drafts.store'), $this->payload())->assertSessionHasNoErrors();
        $draft = DesignTask::where('assigned_by', $this->bd->id)->where('status', 'draft')->firstOrFail();
        $this->assertSame($date, $draft->campaign_start_date->format('Y-m-d'));

        $old = $this->payload();
        unset($old['campaign_start_date']);
        $this->actingAs($this->bd, 'sanctum')->postJson('/api/v1/bd/tasks', $old)->assertCreated();
        $id = $this->postJson('/api/v1/bd/tasks', $this->payload())->assertCreated()->json('id');
        $this->assertSame($date, DesignTask::findOrFail($id)->campaign_start_date->format('Y-m-d'));
    }
}
