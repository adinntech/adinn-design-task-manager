<?php

namespace Tests\Feature;

use App\Models\DesignTask;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Read-only smoke test: every role can load its main pages, and the role
 * boundaries still hold. Needs a scratch/test DB that already has the app
 * schema and some seeded users/tasks (e.g. the seeded demo data).
 */
class RoleSmokeTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        $db = (string) config('database.connections.'.config('database.default').'.database');
        $this->assertTrue(str_contains($db, 'test') || str_contains($db, 'scratch'), "Refusing to run against '{$db}'.");
    }

    private function userWithRole(string $role): User
    {
        $user = User::where('role', $role)->where('is_active', true)->first();
        $this->assertNotNull($user, "No active {$role} user in the database.");

        return $user;
    }

    public function test_login_page_loads_for_guests(): void
    {
        $this->get('/login')->assertOk();
    }

    public function test_sign_in_answers_with_role_and_workspace_and_a_refused_one_with_neither(): void
    {
        $pages = [
            'admin' => 'admin.dashboard', 'bd' => 'bd.dashboard', 'designer' => 'designer.dashboard',
            'designer_head' => 'designer-head.dashboard', 'operations' => 'operations.submissions.index',
            'operations_head' => 'ops-head.calendar', 'printing_manager' => 'printing.dashboard',
            'printer' => 'printing.dashboard', 'store_manager' => 'profile.show',
        ];

        foreach ($pages as $role => $page) {
            $user = User::create([
                'name' => "Sign In {$role}", 'username' => "signin_{$role}", 'employee_code' => "SIGNIN-{$role}",
                'email' => "signin_{$role}@example.test", 'password' => 'Right-Password-1', 'role' => $role, 'is_active' => true,
            ]);

            $wrong = $this->postJson('/login', ['login' => $user->username, 'password' => 'wrong']);
            $wrong->assertStatus(422)->assertJsonValidationErrors('login');
            $this->assertStringNotContainsString($role === 'bd' ? '"bd"' : $role, $wrong->getContent());
            $this->assertGuest();

            $this->postJson('/login', ['login' => $user->username, 'password' => 'Right-Password-1'])
                ->assertOk()
                ->assertExactJson(['name' => $user->name, 'role' => $role, 'to' => route($page)]);
            $this->assertAuthenticatedAs($user);
            $this->post('/logout');

            // without the script the form still goes straight to the workspace
            $this->post('/login', ['login' => $user->username, 'password' => 'Right-Password-1'])->assertRedirect(route($page));
            $this->post('/logout');
        }
    }

    public function test_the_role_of_a_typed_account_is_shown_until_it_is_switched_off(): void
    {
        $make = fn (string $key, bool $active) => User::create([
            'name' => "Typed {$key}", 'username' => "typed_{$key}", 'employee_code' => "TYPED-{$key}",
            'email' => "typed_{$key}@example.test", 'password' => 'Right-Password-1', 'role' => 'operations_head', 'is_active' => $active,
        ]);
        $user = $make('on', true);
        $off = $make('off', false);

        foreach ([$user->username, $user->email, $user->employee_code, " {$user->username} "] as $login) {
            $this->postJson('/login/role', ['login' => $login])->assertOk()->assertExactJson(['role' => 'operations_head']);
        }

        // nothing for part of a name, an unknown one or an inactive account
        foreach (['typed_o', 'typed_nobody', $off->username] as $login) {
            $this->postJson('/login/role', ['login' => $login])->assertOk()->assertExactJson(['role' => null]);
        }
        $this->postJson('/login/role', ['login' => 'ty'])->assertStatus(422);
        $this->assertGuest();

        // these questions do not use up the attempts of the password page
        $this->post('/forgot-password', ['login' => 'typed_nobody'])->assertRedirect();

        for ($i = 0; $i < 40; $i++) {
            $last = $this->postJson('/login/role', ['login' => 'typed_nobody']);
        }
        $last->assertStatus(429);

        config(['auth.sign_in_role_preview' => false]);
        $this->travel(2)->minutes();
        $this->postJson('/login/role', ['login' => $user->username])->assertNotFound();
        $this->get('/login')->assertOk()->assertDontSee('login\/role', false);
    }

    public function test_guests_are_redirected_from_protected_pages(): void
    {
        foreach (['/bd/tasks', '/admin', '/designer/dashboard', '/designer-head'] as $url) {
            $this->get($url)->assertRedirect();
        }
    }

    public function test_bd_pages_load(): void
    {
        $bd = $this->userWithRole('bd');
        $task = DesignTask::where('assigned_by', $bd->id)->where('status', '!=', 'draft')->where('status', '!=', 'completed')->first();

        foreach (['/bd/dashboard', '/bd/tasks', '/bd/tasks/create', '/profile'] as $url) {
            $this->actingAs($bd)->get($url)->assertOk();
        }

        if ($task) {
            $this->actingAs($bd)->get("/bd/tasks/{$task->id}")->assertOk();
            $this->actingAs($bd)->get("/bd/tasks/{$task->id}/edit")->assertOk();
        }
    }

    public function test_every_bd_editable_task_renders_its_edit_page(): void
    {
        $bd = $this->userWithRole('bd');

        DesignTask::where('assigned_by', $bd->id)
            ->where('status', '!=', 'draft')
            ->where('status', '!=', 'completed')
            ->get()
            ->each(function (DesignTask $task) use ($bd) {
                $this->actingAs($bd)->get("/bd/tasks/{$task->id}/edit")->assertOk();
            });
    }

    public function test_admin_pages_load(): void
    {
        $admin = User::where('role', 'admin')->first() ?? $this->userWithRole('designer_head');
        if ($admin->role !== 'admin') {
            $this->markTestSkipped('No admin user in this database.');
        }

        foreach (['/admin', '/admin/tasks', '/admin/users', '/admin/reports', '/admin/activity'] as $url) {
            $this->actingAs($admin)->get($url)->assertOk();
        }
    }

    public function test_designer_pages_load(): void
    {
        $designer = $this->userWithRole('designer');

        foreach (['/designer/dashboard', '/designer/tasks'] as $url) {
            $this->actingAs($designer)->get($url)->assertOk();
        }
    }

    public function test_designer_head_pages_load(): void
    {
        $head = $this->userWithRole('designer_head');

        foreach (['/designer-head', '/designer-head/assigned-tasks'] as $url) {
            $this->actingAs($head)->get($url)->assertOk();
        }
    }

    public function test_role_boundaries_hold(): void
    {
        $bd = $this->userWithRole('bd');
        $designer = $this->userWithRole('designer');

        $this->actingAs($bd)->get('/admin')->assertForbidden();
        $this->actingAs($bd)->get('/designer/dashboard')->assertForbidden();
        $this->actingAs($designer)->get('/bd/tasks')->assertForbidden();
        $this->actingAs($designer)->get('/admin/tasks')->assertForbidden();
    }
}
