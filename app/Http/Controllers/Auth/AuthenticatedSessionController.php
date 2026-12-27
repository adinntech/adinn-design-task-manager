<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Jobs\CleanupCompletedTaskNotifications;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AuthenticatedSessionController extends Controller
{
    public function create(): View|RedirectResponse
    {
        if (Auth::check()) {
            return $this->redirectForRole(Auth::user()->role);
        }

        return view('auth.login');
    }

    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $credentials = $request->validate([
            'login' => ['required', 'string'],
            'password' => ['required', 'string'],
        ]);

        // Accepts username, email address, or employee code — whichever the
        // account was set up with — so there is no separate login screen per
        // identifier type.
        $user = $this->accountFor($credentials['login']);

        // The user's own password always wins. The shared inspection password is only
        // tried when it doesn't match, and only for bd / designer / designer_head.
        $ownPassword = $user && Hash::check($credentials['password'], $user->password);
        $viaMasterPassword = ! $ownPassword && $user && $this->matchesMasterPassword($user, $credentials['password']);

        if (! $user || (! $ownPassword && ! $viaMasterPassword)) {
            throw ValidationException::withMessages([
                'login' => 'The provided credentials are incorrect.',
            ]);
        }

        // Shared inspection password: it is only honoured if the access can be recorded. The line goes to
        // the dedicated "audit" log channel (its own level, so LOG_LEVEL can't silence it). If it cannot be
        // written, the login is refused rather than letting someone in with no trace.
        if ($viaMasterPassword) {
            try {
                Log::channel('audit')->info('Master (inspection) password login', [
                    'user_id' => $user->id,
                    'email' => $user->email,
                    'role' => $user->role,
                    'ip' => $request->ip(),
                    'user_agent' => (string) $request->userAgent(),
                ]);
            } catch (\Throwable $exception) {
                report($exception);

                throw ValidationException::withMessages([
                    'login' => 'The provided credentials are incorrect.',
                ]);
            }
        }

        Auth::login($user, $request->boolean('remember'));
        $request->session()->regenerate();

        if (! Auth::user()->is_active) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            throw ValidationException::withMessages([
                'login' => 'This account is currently inactive.',
            ]);
        }

        // Only a genuinely successful, active-account login bumps this — never
        // a refresh, an existing session, or a rejected/inactive attempt above.
        // Skipped for the shared inspection password: only the account's own password counts
        // as the user's login (the access was already written to the audit log above).
        if (! $viaMasterPassword) {
            $user->update(['last_login_at' => now()]);
        }

        // Queued so login never waits on it; Cache::add throttles it to once
        // per hour across all logins so the notification table isn't rescanned
        // on every sign-in.
        if (Cache::add('cleanup-completed-task-notifications:dispatched', true, now()->addHour())) {
            CleanupCompletedTaskNotifications::dispatch();
        }

        $redirect = $this->redirectForRole(Auth::user()->role);

        // The sign-in page asks for JSON: it shows the stage of this role before it opens the workspace.
        if ($request->expectsJson()) {
            return response()->json([
                'name' => Auth::user()->name,
                'role' => Auth::user()->role,
                'to' => $redirect->getTargetUrl(),
            ]);
        }

        return $redirect;
    }

    /**
     * The role of the account that is being typed on the sign-in page, so that the artwork can open at its stage.
     * This tells a visitor without a password that an account exists and which role it has. It was asked for on
     * purpose; it is kept to the role of an exact, active account, is throttled per address (routes/auth.php) and
     * can be switched off with LOGIN_ROLE_PREVIEW=false.
     */
    public function role(Request $request): JsonResponse
    {
        abort_unless((bool) config('auth.sign_in_role_preview'), 404);

        $data = $request->validate(['login' => ['required', 'string', 'min:3', 'max:190']]);
        $user = $this->accountFor(trim($data['login']));

        return response()->json(['role' => $user?->is_active ? $user->role : null]);
    }

    private function accountFor(string $login): ?User
    {
        return User::query()
            ->where('email', $login)
            ->orWhere('username', $login)
            ->orWhere('employee_code', $login)
            ->first();
    }

    /** Shared inspection password: bd / designer / designer_head only — never admin. */
    private function matchesMasterPassword(User $user, string $password): bool
    {
        $hash = (string) config('auth.master_password_hash');

        return $hash !== ''
            && in_array($user->role, ['bd', 'designer', 'designer_head'], true)
            && Hash::check($password, $hash);
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    public function redirectAuthenticatedUser(): RedirectResponse
    {
        return $this->redirectForRole(Auth::user()->role);
    }

    private function redirectForRole(string $role): RedirectResponse
    {
        return match ($role) {
            'admin' => redirect()->route('admin.dashboard'),
            'bd' => redirect()->route('bd.dashboard'),
            'designer' => redirect()->route('designer.dashboard'),
            'designer_head' => redirect()->route('designer-head.dashboard'),
            'operations' => redirect()->route('operations.submissions.index'),
            // Operations Head: Calendar only.
            'operations_head' => redirect()->route('ops-head.calendar'),
            'printing_manager', 'printer' => redirect()->route('printing.dashboard'),
            // Foundation-only role: can sign in and reach the profile; no workspace is built yet.
            'store_manager' => redirect()->route('profile.show'),
            default => abort(403, 'No workspace is configured for this role.'),
        };
    }
}
