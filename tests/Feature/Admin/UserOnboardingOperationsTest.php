<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Admin -> User Management -> Add User: Operations users are created here with their single Vertical. */
class UserOnboardingOperationsTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    private string $tag;

    protected function setUp(): void
    {
        parent::setUp();
        $db = (string) config('database.connections.'.config('database.default').'.database');
        $this->assertTrue(str_contains($db, 'test') || str_contains($db, 'scratch'), "Refusing to run against '{$db}'.");

        $this->tag = Str::lower(Str::random(6));
        $this->admin = User::create(['name' => 'Admin '.$this->tag, 'email' => "admin.{$this->tag}@adinn-test.com", 'password' => 'Password@123', 'role' => 'admin', 'is_active' => true]);
    }

    private function form(array $overrides = []): array
    {
        static $n = 0;
        $n++;

        return $overrides + [
            'name' => 'Kavya Ops', 'username' => "kavya{$this->tag}{$n}", 'employee_code' => "EMP{$this->tag}{$n}",
            'email' => "kavya{$n}.{$this->tag}@adinn-test.com", 'role_name' => 'Operation Executive', 'phone_number' => '9'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'role' => 'operations', 'is_active' => '1', 'password' => 'Secret@123', 'password_confirmation' => 'Secret@123',
        ];
    }

    public function test_the_sidebar_has_no_operation_onboarding_and_add_user_opens_user_onboarding(): void
    {
        $this->actingAs($this->admin)->get(route('admin.users.index'))->assertOk()
            ->assertDontSee('Operation Onboarding')->assertSee(route('admin.users.create'), false)->assertSee('Add User');
        $this->get(route('admin.users.create'))->assertOk()->assertSee('User Onboarding')
            ->assertSee('data-testid="ops-vertical"', false)->assertSee('Select vertical')->assertSee('Road Show')->assertDontSee('data-testid="ops-verticals"', false);
        // The old address only leads to User Onboarding; nothing can be created there any more.
        $this->get('/admin/operation-onboarding')->assertRedirect('/admin/users/create');
        $this->post('/admin/operation-onboarding', ['users' => [['email' => "old.{$this->tag}@adinn-test.com", 'verticals' => ['signage']]]])->assertRedirect('/admin/users/create');
        $this->assertFalse(User::where('email', "old.{$this->tag}@adinn-test.com")->exists());
    }

    public function test_an_operations_user_needs_exactly_one_vertical_and_gets_the_chosen_one(): void
    {
        $this->actingAs($this->admin)->from(route('admin.users.create'))->post(route('admin.users.store'), $this->form(['email' => "none.{$this->tag}@adinn-test.com"]))
            ->assertRedirect(route('admin.users.create'))->assertSessionHasErrors(['operation_vertical' => 'Select a Vertical for an Operations user.']);
        $this->post(route('admin.users.store'), $this->form(['operation_vertical' => 'made_up']))->assertSessionHasErrors('operation_vertical');
        // Backend enforces one vertical even if a crafted request sends several.
        $this->post(route('admin.users.store'), $this->form(['operation_vertical' => ['signage', 'outdoor']]))->assertSessionHasErrors('operation_vertical');
        $this->assertFalse(User::where('email', "none.{$this->tag}@adinn-test.com")->exists());

        $form = $this->form(['operation_vertical' => 'signage']);
        $this->post(route('admin.users.store'), $form)->assertRedirect(route('admin.users.index'))->assertSessionHasNoErrors();
        $user = User::where('email', $form['email'])->sole();
        $this->assertSame(['operations', ['signage'], true], [$user->role, $user->assignedOperationVerticals(), $user->is_active]);

        // The user logs in and sees the jobs of those verticals.
        $this->post(route('logout'));
        $this->post(route('login'), ['login' => $form['email'], 'password' => 'Secret@123'])->assertRedirect();
        $this->assertAuthenticatedAs($user);

        // Editing shows and changes them; another role clears them.
        $this->actingAs($this->admin)->get(route('admin.users.edit', $user))->assertOk()->assertSee('data-testid="ops-vertical"', false)->assertSeeInOrder(['value="signage" selected', 'Signage'], false);
        $this->put(route('admin.users.update', $user), ['operation_vertical' => 'roadshow'] + $form)->assertSessionHasNoErrors();
        $this->assertSame(['roadshow'], $user->fresh()->assignedOperationVerticals());
        $this->put(route('admin.users.update', $user), ['operation_vertical' => ''] + $form)->assertSessionHasErrors('operation_vertical');
        $this->put(route('admin.users.update', $user), ['role' => 'bd', 'operation_vertical' => 'roadshow'] + $form)->assertSessionHasNoErrors();
        $this->assertNull($user->fresh()->operation_verticals);
    }

    public function test_other_roles_never_store_operation_verticals(): void
    {
        $form = $this->form(['role' => 'operations_head', 'operation_vertical' => 'signage']);
        $this->actingAs($this->admin)->post(route('admin.users.store'), $form)->assertSessionHasNoErrors();
        $this->assertNull(User::where('email', $form['email'])->sole()->operation_verticals);
    }
}
