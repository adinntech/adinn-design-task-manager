<?php

namespace App\Services\Printing;

use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Employees for the Printing Operator's Handover form, read from the existing Admin user records: an active user's
 * Employee Code (users.employee_code) is the Employee ID, their name the Employee Name. Read only; no separate list.
 */
class EmployeeDirectory
{
    /** Suggestions for what was typed in either field. @return Collection<int, array{id: string, name: string}> */
    public function search(string $term, int $limit = 8): Collection
    {
        $term = trim($term);
        if ($term === '') {
            return collect();
        }
        $like = addcslashes($term, '%_\\');

        return $this->employees()
            ->where(fn ($q) => $q->where('employee_code', 'like', $like.'%')->orWhere('name', 'like', '%'.$like.'%'))
            ->orderByRaw('CASE WHEN employee_code = ? THEN 0 WHEN employee_code LIKE ? THEN 1 ELSE 2 END', [$term, $like.'%'])
            ->orderBy('name')
            ->limit($limit)
            ->get(['employee_code', 'name'])
            ->map(fn (User $u) => ['id' => (string) $u->employee_code, 'name' => (string) $u->name])
            ->values();
    }

    /** The employee with this Employee ID (exact, letter case ignored), or null. */
    public function byId(string $id): ?User
    {
        $id = trim($id);

        return $id === '' ? null : $this->employees()->whereRaw('LOWER(TRIM(employee_code)) = ?', [mb_strtolower($id)])->first(['id', 'employee_code', 'name']);
    }

    public static function sameName(string $a, string $b): bool
    {
        $norm = fn (string $s) => mb_strtolower(preg_replace('/\s+/u', ' ', trim($s)));

        return $norm($a) === $norm($b);
    }

    private function employees()
    {
        return User::query()->where('is_active', true)->whereNotNull('employee_code')->where('employee_code', '!=', '');
    }
}
