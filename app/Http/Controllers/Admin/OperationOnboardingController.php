<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AllUsersMail;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Admin → Operation Onboarding: create several `operations` accounts in one go,
 * each with one or more verticals and one common password. The page does the
 * form → preview → confirm steps in the browser; preview() re-validates on the
 * server without creating anything, store() validates again and creates every
 * account inside one transaction (all or nothing).
 */
class OperationOnboardingController extends Controller
{
    public const ROLE = 'operations';

    public const ROLE_NAME = 'Operation';

    public const MAX_USERS = 50;

    public const SUCCESS_MESSAGE = 'Operation users added successfully!';

    private const RESULT_KEY = 'operation_onboarding_result_';

    public function create(Request $request): View
    {
        $done = (string) $request->query('done', '');
        $onboarded = Str::isUuid($done) ? $request->session()->pull(self::RESULT_KEY.$done) : null;

        return view('admin.operation-onboarding.create', [
            'verticals' => User::OPERATION_VERTICALS,
            'maxUsers' => self::MAX_USERS,
            'initialGroups' => $this->groupsFromOldInput(),
            'onboarded' => is_array($onboarded) ? $onboarded : null,
            'successMessage' => self::SUCCESS_MESSAGE,
        ]);
    }

    /**
     * After a failed Confirm & Add, put the entries back on the page (passwords are never
     * sent back). Consecutive entries with the same verticals return as one email group.
     *
     * @return array<int, array{emails: array<int, string>, verticals: array<int, string>}>
     */
    private function groupsFromOldInput(): array
    {
        $groups = [];

        foreach ((array) old('users', []) as $row) {
            if (! is_array($row)) {
                continue;
            }

            $email = (string) ($row['email'] ?? '');
            $verticals = self::normaliseVerticals($row['verticals'] ?? []);
            $last = array_key_last($groups);

            if ($last !== null && $groups[$last]['verticals'] === $verticals) {
                $groups[$last]['emails'][] = $email;
            } else {
                $groups[] = ['emails' => [$email], 'verticals' => $verticals];
            }
        }

        return $groups;
    }

    /** Email auto-suggestions from the Manage Email directory, flagged when an account already uses the address. */
    public function suggestions(Request $request): JsonResponse
    {
        $term = trim((string) $request->query('q', ''));

        if (mb_strlen($term) < 2) {
            return response()->json(['data' => []]);
        }

        $like = '%'.addcslashes($term, '%_\\').'%';

        $rows = AllUsersMail::query()
            ->where(fn ($q) => $q->where('mail', 'like', $like)->orWhere('name', 'like', $like))
            ->orderBy('name')
            ->limit(8)
            ->get(['name', 'mail']);

        $taken = $this->existingEmails($rows->pluck('mail')->all());

        return response()->json([
            'data' => $rows->map(fn ($row) => [
                'name' => $row->name,
                'email' => Str::lower(trim($row->mail)),
                'exists' => in_array(Str::lower(trim($row->mail)), $taken, true),
            ])->unique('email')->values(),
        ]);
    }

    /** Whether one email already belongs to an account — used as soon as the Admin adds it. */
    public function emailStatus(Request $request): JsonResponse
    {
        $email = Str::lower(trim((string) $request->query('email', '')));

        return response()->json([
            'valid' => filter_var($email, FILTER_VALIDATE_EMAIL) !== false,
            'exists' => $email !== '' && User::query()->where('email', $email)->exists(),
        ]);
    }

    /** Server-side check for the Preview step. Creates nothing. */
    public function preview(Request $request): JsonResponse
    {
        $data = $this->validated($request);

        return response()->json([
            'users' => collect($data['users'])->map(fn ($row) => [
                'email' => $row['email'],
                'name' => $this->nameFor($row['email']),
                'verticals' => $row['verticals'],
                'vertical_labels' => implode(', ', array_intersect_key(User::OPERATION_VERTICALS, array_flip($row['verticals']))),
                'status' => 'Ready',
            ])->values(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);

        // Hash before opening the transaction (bcrypt is slow); each account still gets its own salt.
        $rows = collect($data['users'])->map(fn ($row) => $row + [
            'name' => $this->nameFor($row['email']),
            'hash' => Hash::make($data['password']),
        ]);

        try {
            $created = DB::transaction(function () use ($rows) {
                return $rows->map(fn ($row) => User::create([
                    'name' => $row['name'],
                    'email' => $row['email'],
                    'password' => $row['hash'],
                    'role' => self::ROLE,
                    'role_name' => self::ROLE_NAME,
                    'operation_verticals' => $row['verticals'],
                    'is_active' => true,
                ]));
            });
        } catch (QueryException $e) {
            report($e);

            // Most likely an email taken between validation and insert; nothing was created.
            return back()
                ->withInput($request->except(['password', 'password_confirmation']))
                ->withErrors(['users' => 'No accounts were created: one of the emails was taken while saving. Check the list and try again.']);
        }

        // Not a flash: the notification bell's background Livewire poll can land between this
        // redirect and the page load and would consume a flash. The result is kept under a
        // one-time token that only this page reads (and removes).
        $token = (string) Str::uuid();
        $request->session()->put(self::RESULT_KEY.$token, $created->map(fn (User $u) => [
            'name' => $u->name,
            'email' => $u->email,
            'verticals' => $u->operationVerticalLabels(),
        ])->all());

        return redirect()->route('admin.operation-onboarding.create', ['done' => $token]);
    }

    private function validated(Request $request): array
    {
        // Normalise before validating so "Ravi@Adinn.com " and "ravi@adinn.com" count as the same address.
        $users = collect($request->input('users', []))
            ->filter(fn ($row) => is_array($row))
            ->map(fn ($row) => [
                'email' => Str::lower(trim((string) ($row['email'] ?? ''))),
                'verticals' => self::normaliseVerticals($row['verticals'] ?? []),
                // Unknown keys are kept aside so validation can reject them instead of silently dropping them.
                'unknown_verticals' => array_values(array_diff(array_map('strval', array_filter((array) ($row['verticals'] ?? []), 'is_scalar')), array_keys(User::OPERATION_VERTICALS))),
            ])
            ->values()
            ->all();

        $request->merge(['users' => $users]);

        $messages = [
            'users.required' => 'Add at least one Operation user.',
            'users.min' => 'Add at least one Operation user.',
            'users.max' => 'You can onboard at most '.self::MAX_USERS.' users at a time.',
            'password.confirmed' => 'Password and Confirm Password do not match.',
        ];

        foreach (array_keys($users) as $i) {
            // Name the email, not a position: the page groups emails, so a flat row number would not match what the Admin sees.
            $email = $users[$i]['email'];
            $for = $email !== '' ? $email : 'entry '.($i + 1);
            $messages["users.$i.email.required"] = 'Enter an email address for entry '.($i + 1).'.';
            $messages["users.$i.email.email"] = "\"{$email}\" is not a valid email address.";
            $messages["users.$i.email.max"] = "\"{$email}\" is too long.";
            $messages["users.$i.email.distinct"] = "{$email} is added more than once.";
            $messages["users.$i.email.unique"] = "{$email} already has an account.";
            $messages["users.$i.verticals.required"] = "Select at least one vertical for {$for}.";
            $messages["users.$i.verticals.min"] = "Select at least one vertical for {$for}.";
            $messages["users.$i.unknown_verticals.max"] = "Select only valid verticals for {$for}.";
        }

        return $request->validate([
            'users' => ['required', 'array', 'min:1', 'max:'.self::MAX_USERS],
            'users.*.email' => ['required', 'email', 'max:255', 'distinct', Rule::unique('users', 'email')],
            'users.*.verticals' => ['required', 'array', 'min:1'],
            'users.*.verticals.*' => [Rule::in(array_keys(User::OPERATION_VERTICALS))],
            'users.*.unknown_verticals' => ['array', 'max:0'],
            // Same password rule as User Onboarding (UserController::store).
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ], $messages);
    }

    /**
     * Known vertical keys only, without duplicates, in the standard order.
     *
     * @return array<int, string>
     */
    public static function normaliseVerticals(mixed $verticals): array
    {
        $given = array_map('strval', array_filter((array) $verticals, 'is_scalar'));

        return array_values(array_intersect(array_keys(User::OPERATION_VERTICALS), $given));
    }

    /** Name from the Manage Email directory when listed, otherwise from the address ("ravi.kumar@…" → "Ravi Kumar"). */
    private function nameFor(string $email): string
    {
        $listed = AllUsersMail::query()->where('mail', $email)->value('name');

        if (filled($listed)) {
            return trim($listed);
        }

        // Str::headline() does not split on dots ("ravi.kumar" → "Ravi.kumar"), so turn them into spaces first.
        $local = trim(str_replace('.', ' ', Str::before($email, '@')));

        return Str::headline($local) ?: $email;
    }

    /** @return array<int, string> lower-cased emails that already belong to an account */
    private function existingEmails(array $emails): array
    {
        $emails = array_values(array_filter(array_map(fn ($e) => Str::lower(trim((string) $e)), $emails)));

        if ($emails === []) {
            return [];
        }

        return User::query()->whereIn('email', $emails)->pluck('email')
            ->map(fn ($e) => Str::lower($e))->all();
    }
}
