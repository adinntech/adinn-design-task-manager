<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/** The Operations board is removed for this phase: no pages, no navigation; Operations users land on their profile. */
class OperationsAccessTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        $db = (string) config('database.connections.'.config('database.default').'.database');
        $this->assertTrue(str_contains($db, 'test') || str_contains($db, 'scratch'), "Refusing to run against '{$db}'.");
    }

    private function makeUser(string $role): User
    {
        static $n = 0;
        $n++;

        return User::create(['name' => ucfirst($role).' '.$n, 'username' => "acc_{$role}_{$n}", 'email' => "acc{$role}{$n}@example.test", 'password' => 'Password@123', 'role' => $role, 'is_active' => true]);
    }

    public function test_operations_login_lands_on_incoming_submissions(): void
    {
        $user = $this->makeUser('operations');

        $this->actingAs($user)->get('/')->assertRedirect(route('operations.submissions.index'));
        $this->actingAs($user)->get(route('profile.show'))->assertOk()->assertDontSee('/operations/tasks', false);
    }

    public function test_no_role_sees_an_operations_board_link(): void
    {
        $pages = ['admin' => route('admin.dashboard'), 'designer' => route('designer.tasks.index'), 'bd' => route('bd.tasks.index')];

        foreach ($pages as $role => $url) {
            $this->actingAs($this->makeUser($role))->get($url)->assertOk()->assertDontSee('/operations/tasks', false);
        }
    }

    public function test_the_operations_board_routes_no_longer_exist(): void
    {
        foreach (['operations', 'admin'] as $role) {
            $this->actingAs($this->makeUser($role))->get('/operations/tasks')->assertNotFound();
        }
        $this->assertFalse(\Illuminate\Support\Facades\Route::has('operations.tasks.index'));
        $this->assertFalse(\Illuminate\Support\Facades\Route::has('operations.tasks.show'));
    }
}
