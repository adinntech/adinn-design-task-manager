<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Bd\TaskController as BdTaskController;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\DesignerProfileService;
use App\Services\TaskNotificationService;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class UserController extends Controller
{
    /** Indian mobile number: exactly 10 digits, starting 6-9. Reused by ProfileController for Designer self-edit. */
    public const PHONE_REGEX = '/^[6-9]\d{9}$/';

    public function index(Request $request): View
    {
        $users = User::query()
            ->when($request->filled('search'), function ($query) use ($request) {
                $term = '%'.trim((string) $request->input('search')).'%';

                $query->where(
                    fn ($q) => $q
                        ->where('name', 'like', $term)
                        ->orWhere('email', 'like', $term)
                );
            })
            ->when($request->filled('role'), fn ($query) => $query->where('role', $request->input('role')))
            ->when($request->filled('status'), function ($query) use ($request) {
                $query->where('is_active', $request->input('status') === 'active');
            })
            ->latest()
            ->paginate(15)
            ->withQueryString();

        return view('admin.users.index', compact('users'));
    }

    public function create(): View
    {
        return view('admin.users.create');
    }

    public function store(Request $request): RedirectResponse
    {
        $request->merge(['designer_head_id' => $request->input('designer_head_id') ?: null]);

        $data = $request->validate($this->designerProfileRules([
            'name' => ['required', 'string', 'max:255'],
            'username' => ['required', 'string', 'max:255', 'unique:users,username'],
            'employee_code' => ['required', 'string', 'max:100', 'unique:users,employee_code'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'role' => ['required', Rule::in(\App\Models\User::ROLES)],
            'role_name' => ['required', 'string', 'max:255'],
            'phone_number' => ['required', 'regex:'.self::PHONE_REGEX, 'unique:users,phone_number'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'is_active' => ['nullable', 'boolean'],
            'designer_head_id' => [
                'nullable',
                'required_if:role,designer',
                Rule::exists('users', 'id')->where(fn ($q) => $q->where('role', 'designer_head')),
            ],
        ]), $this->duplicateMessages());

        try {
            $created = User::create(array_merge([
                'name' => $data['name'],
                'username' => $data['username'],
                'employee_code' => $data['employee_code'],
                'email' => $data['email'],
                'role' => $data['role'],
                'role_name' => $data['role_name'],
                'phone_number' => $data['phone_number'],
                'password' => Hash::make($data['password']),
                'is_active' => $request->boolean('is_active'),
            ], $this->designerProfileData($data)));
        } catch (QueryException $e) {
            return back()->withInput()->withErrors([
                'username' => 'That username, email or employee code is already taken.',
            ]);
        }

        if ($created->isRequestApprover()) {
            app(TaskNotificationService::class)->approvalAccessGranted($created, $request->user());
        }

        return redirect()
            ->route('admin.users.index')
            ->with('success', 'User created successfully.');
    }

    /**
     * Custom uniqueness wording matching the exact phrasing requested for the
     * User Management form ("Username already exists", etc.), reused by both
     * store() and update().
     */
    /**
     * Adds the Designer-only profile fields (nullable regardless of role —
     * designerProfileData() below is what actually restricts them to
     * role=designer) to a base rule set shared by store()/update().
     */
    private function designerProfileRules(array $baseRules): array
    {
        return array_merge($baseRules, [
            'experienced_verticals' => ['nullable', 'array'],
            'experienced_verticals.*' => [Rule::in(array_keys(BdTaskController::VERTICALS))],
            'can_approve_requests' => ['nullable', 'boolean'],
            'skills' => ['nullable', 'array'],
            'skills.*' => ['string', 'max:100'],
            // BD's "Working Verticals" checkbox block uses its own field name
            // (rather than reusing experienced_verticals[]) so that switching
            // the role dropdown between Designer/BD in the same form submit
            // never lets one role's hidden, unchanged checkboxes leak into
            // the other's stored value.
            'bd_experienced_verticals' => ['nullable', 'array'],
            'bd_experienced_verticals.*' => [Rule::in(array_keys(BdTaskController::VERTICALS))],
            // Operations: exactly one vertical whose jobs the user reviews (required for Operations).
            // A scalar rule, so an array (multiple verticals) fails validation on the backend too.
            'operation_vertical' => ['nullable', 'required_if:role,operations', 'string', Rule::in(array_keys(User::OPERATION_VERTICALS))],
        ]);
    }

    /**
     * Experienced Verticals / Skills are Designer-only profile data; Working
     * Verticals (same underlying column, no skills) are BD-only — both stored
     * only for their matching role so switching a user's role clears any
     * stale profile values rather than leaving them orphaned.
     */
    private function designerProfileData(array $data): array
    {
        // The Operation Vertical is kept only for the Operations role. It is stored in the existing
        // JSON column as a one-element list, which the vertical-visibility code already reads.
        $operations = ['operation_verticals' => ($data['role'] ?? null) === 'operations' && ! empty($data['operation_vertical'])
            ? [$data['operation_vertical']]
            : null];

        return $this->roleProfileData($data) + $operations;
    }

    private function roleProfileData(array $data): array
    {
        $normalizer = app(DesignerProfileService::class);
        $role = $data['role'] ?? null;

        if ($role === 'designer') {
            return [
                'experienced_verticals' => $normalizer->normalizeVerticals($data['experienced_verticals'] ?? []),
                'skills' => $normalizer->normalizeSkills($data['skills'] ?? []),
                'designer_head_id' => $data['designer_head_id'] ?? null,
                'can_approve_requests' => (bool) ($data['can_approve_requests'] ?? false),
            ];
        }

        if ($role === 'bd') {
            return [
                'experienced_verticals' => $normalizer->normalizeVerticals($data['bd_experienced_verticals'] ?? []),
                'skills' => null,
                'designer_head_id' => null,
                'can_approve_requests' => false,
            ];
        }

        return ['experienced_verticals' => null, 'skills' => null, 'designer_head_id' => null, 'can_approve_requests' => false];
    }

    private function duplicateMessages(): array
    {
        return [
            'operation_vertical.required_if' => 'Select a Vertical for an Operations user.',
            'username.unique' => 'Username already exists.',
            'email.unique' => 'Email already exists.',
            'employee_code.unique' => 'Employee Code already exists.',
            'phone_number.unique' => 'Phone Number already exists.',
            'phone_number.regex' => 'Enter a valid 10-digit phone number.',
        ];
    }

    public function edit(User $user): View
    {
        return view('admin.users.edit', compact('user'));
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        $request->merge(['designer_head_id' => $request->input('designer_head_id') ?: null]);

        $data = $request->validate($this->designerProfileRules([
            'name' => ['required', 'string', 'max:255'],
            'username' => [
                'required', 'string', 'max:255',
                Rule::unique('users', 'username')->ignore($user->id),
            ],
            'employee_code' => [
                'required', 'string', 'max:100',
                Rule::unique('users', 'employee_code')->ignore($user->id),
            ],
            'email' => [
                'required',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($user->id),
            ],
            'role' => ['required', Rule::in(\App\Models\User::ROLES)],
            'role_name' => ['required', 'string', 'max:255'],
            'phone_number' => [
                'required', 'regex:'.self::PHONE_REGEX,
                Rule::unique('users', 'phone_number')->ignore($user->id),
            ],
            'password' => ['nullable', 'string', 'min:8', 'confirmed'],
            'is_active' => ['nullable', 'boolean'],
            'designer_head_id' => [
                'nullable',
                Rule::exists('users', 'id')->where(fn ($q) => $q->where('role', 'designer_head')),
            ],
        ]), $this->duplicateMessages());

        if ($user->is(auth()->user()) && ! $request->boolean('is_active')) {
            return back()
                ->withErrors(['is_active' => 'You cannot deactivate your own Admin account.'])
                ->withInput();
        }

        $update = array_merge([
            'name' => $data['name'],
            'username' => $data['username'],
            'employee_code' => $data['employee_code'],
            'email' => $data['email'],
            'role' => $data['role'],
            'role_name' => $data['role_name'],
            'phone_number' => $data['phone_number'],
            'is_active' => $request->boolean('is_active'),
        ], $this->designerProfileData($data));

        if (! empty($data['password'])) {
            $update['password'] = Hash::make($data['password']);
        }

        $hadApprovalAccess = $user->isRequestApprover();

        try {
            $user->update($update);
        } catch (QueryException $e) {
            return back()->withInput()->withErrors([
                'username' => 'That username, email or employee code is already taken.',
            ]);
        }

        // Only when access was just switched on (not on every later save).
        if (! $hadApprovalAccess && $user->fresh()->isRequestApprover()) {
            app(TaskNotificationService::class)->approvalAccessGranted($user->fresh(), $request->user());
        }

        return redirect()
            ->route('admin.users.index')
            ->with('success', 'User updated successfully.');
    }

    public function toggle(User $user): RedirectResponse
    {
        if ($user->is(auth()->user())) {
            return back()->with('error', 'You cannot deactivate your own Admin account.');
        }

        $user->update(['is_active' => ! $user->is_active]);

        return back()
            ->with('success', $user->is_active ? 'User activated.' : 'User deactivated.');
    }

    public function destroy(User $user): RedirectResponse
    {
        if ($user->is(auth()->user())) {
            return back()->with('error', 'You cannot delete your own Admin account.');
        }

        $dependencies = $this->dependencyCount($user->id);

        if ($dependencies > 0) {
            return back()->with(
                'error',
                'This user already has task/history activity and cannot be permanently deleted. Deactivate the account instead so existing records remain intact.'
            );
        }

        $name = $user->name;
        $user->delete();

        return redirect()
            ->route('admin.users.index')
            ->with('success', "{$name} deleted successfully.");
    }

    private function dependencyCount(int $userId): int
    {
        $count = 0;

        $references = [
            ['design_tasks', 'assigned_by'],
            ['design_tasks', 'designer_id'],
            ['design_task_comments', 'user_id'],
            ['design_task_status_histories', 'changed_by'],
            ['design_task_requests', 'requested_by'],
            ['design_task_requests', 'designer_head_action_by'],
            ['design_task_requests', 'admin_action_by'],
            ['design_task_requests', 'target_designer_id'],
            ['design_task_requests', 'approved_designer_id'],
            ['design_task_eod_records', 'designer_id'],
            ['design_task_edit_histories', 'edited_by'],
            ['users', 'designer_head_id'],
        ];

        foreach ($references as [$table, $column]) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
                continue;
            }

            if (DB::table($table)->where($column, $userId)->exists()) {
                $count++;
            }
        }

        return $count;
    }
}
