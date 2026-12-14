<?php

namespace App\Support;

use App\Models\Department;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Who should hear about a set of random audits, and which of them.
 *
 * The 07:30 email and the 15:00 reminder go to the same people with the same
 * per-recipient filtering, so the rule lives here once. Eligibility is the
 * rule RandomAuditLoop applies to whoever may satisfy an audit (level >=
 * MIN_LEVEL, or admin) narrowed to those the audits.start route lets through
 * (can:inspect - QA, or admin; design 6.7); scope is the one RandomAuditController::index() uses
 * (admin / global visibility see every department, anyone else sees their own
 * department plus its sub-departments).
 *
 * Channel preferences (email opt-out, having an address) are the caller's
 * business - this only answers "who, and about what".
 */
class RandomAuditRecipients
{
    /**
     * @param  Collection<int, \App\Models\RandomAudit>  $audits
     * @return array<int, array{user: User, audits: Collection}> one entry per
     *         eligible user left with at least one audit in their own scope;
     *         users with nothing in scope get no entry at all.
     */
    public static function resolve(Collection $audits): array
    {
        if ($audits->isEmpty()) {
            return [];
        }

        $users = User::with('department')
            ->where(fn ($q) => $q->where('level', '>=', RandomAuditLoop::MIN_LEVEL)->orWhere('role', 'admin'))
            ->get();

        $result = [];

        foreach ($users as $user) {
            // Both mails tell the reader to go and inspect, and audits.start is
            // guarded by can:inspect (QA, or admin). Anybody else would be told
            // to act and then refused with a 403. Checked here in PHP, with the
            // very ability the route uses: isQA() reads the department relation,
            // which SQL cannot express.
            if (! $user->can('inspect')) {
                continue;
            }

            if ($user->isAdmin() || $user->hasGlobalVisibility()) {
                $visible = $audits;
            } else {
                // scopedDepartmentId() is 0 for a user with no department: a
                // null binding would compile to "parent_department_id IS NULL"
                // and match every top-level department.
                $own = $user->scopedDepartmentId();
                $ids = Department::where('id', $own)
                    ->orWhere('parent_department_id', $own)
                    ->pluck('id');
                $visible = $audits->whereIn('department_id', $ids);
            }

            if ($visible->isNotEmpty()) {
                $result[] = ['user' => $user, 'audits' => $visible->values()];
            }
        }

        return $result;
    }
}
