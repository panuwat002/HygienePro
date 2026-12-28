<?php

namespace App\Support;

use App\Models\Checkpoint;
use App\Models\Department;
use App\Models\InspectionLog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * How often one checkpoint has failed in one department.
 *
 * Nobody had ever acted on a repeating defect because nobody could see that it
 * repeated: a failure became a corrective action, the corrective action was
 * closed, and the next identical failure arrived as a fresh problem. This
 * class is the one place that counts, so the badge on a corrective action and
 * the ปัญหาซ้ำซาก report cannot disagree about what "ซ้ำครั้งที่ 4" means.
 *
 * Three decisions are worth knowing before reading the SQL:
 *
 * 1. The department is the one that OWNS the problem, matching
 *    InspectionLog::owningDepartmentId() - the employee's for a personnel
 *    finding, the room's for a machine or area finding, the round's only as a
 *    fallback. Not the round's department: an area round takes that from
 *    whoever walked it, which is QA, so grouping by it would file Production's
 *    recurring room defects under QA and contradict the department the
 *    corrective action page had already routed the finding to.
 *
 * 2. A re-clean recheck is not a new occurrence. A failed target re-inspected
 *    in a later round writes a new row with parent_id set; if it fails again
 *    there are two fail rows for one unresolved problem. Counting both would
 *    turn one stubborn defect into "ซ้ำครั้งที่ 3".
 *
 * 3. One "ครั้ง" is one round, not one row. An area round writes a row per
 *    location and machine, so one checkpoint failing at twelve machines in one
 *    morning is twelve rows and one event. The headline counts distinct
 *    sessions; the failed points ride alongside as their own figure.
 */
class RepeatDefects
{
    public const DEFAULT_WINDOW_DAYS = 90;

    /**
     * The owning department, as SQL. Mirrors InspectionLog::owningDepartmentId().
     *
     * The personnel branch deliberately does not consult a location. A
     * personnel log can carry location_id, and letting it fall through to the
     * room would make this expression disagree with the PHP for exactly those
     * rows. Built entirely from literals - no caller input reaches it.
     */
    private const DEPARTMENT_EXPR = "CASE WHEN inspection_logs.employee_id IS NOT NULL
            THEN COALESCE(emp.department_id, s.department_id)
            ELSE COALESCE(direct_loc.department_id, machine_loc.department_id, s.department_id)
        END";

    /**
     * Counts for a page's worth of findings, keyed by inspection_logs.id.
     *
     * Two queries, whatever the number of findings on the page: the corrective
     * action list is unpaginated, and three N+1 loops have already had to be
     * taken off the verification page.
     *
     * @param  Collection<int, InspectionLog>  $logs
     * @return array<int, array{occurrence:int, occasions:int, points:int, checkpoint_id:int, department_id:?int}>
     */
    public static function forLogs(Collection $logs, int $windowDays = self::DEFAULT_WINDOW_DAYS): array
    {
        $logIds = $logs->pluck('id')->filter()->all();
        $checkpointIds = $logs->pluck('checkpoint_id')->filter()->unique()->all();

        if (empty($logIds) || empty($checkpointIds)) {
            return [];
        }

        // Which group each of these findings belongs to. Asked of the database
        // rather than of each model, because $log->owningDepartmentId() walks
        // up to three relations and there is one model per card.
        $own = self::base($windowDays)
            ->whereIn('inspection_logs.id', $logIds)
            ->selectRaw('inspection_logs.id as id, inspection_logs.checkpoint_id as checkpoint_id, inspection_logs.session_id as session_id, ('.self::DEPARTMENT_EXPR.') as department_id')
            ->get()
            ->keyBy('id');

        // Every round in which those checkpoints failed, and how much failed in
        // each. Grouping by session as well as by group is what turns rows into
        // occasions.
        $rounds = self::base($windowDays)
            ->whereIn('inspection_logs.checkpoint_id', $checkpointIds)
            ->selectRaw('inspection_logs.checkpoint_id as checkpoint_id, ('.self::DEPARTMENT_EXPR.') as department_id, inspection_logs.session_id as session_id, COUNT(*) as points, MIN(inspection_logs.inspected_at) as first_at')
            ->groupBy('inspection_logs.checkpoint_id', 'inspection_logs.session_id')
            ->groupByRaw(self::DEPARTMENT_EXPR)
            ->get()
            ->groupBy(fn ($row) => self::key($row->checkpoint_id, $row->department_id));

        $map = [];

        foreach ($own as $id => $row) {
            $group = $rounds->get(self::key($row->checkpoint_id, $row->department_id));

            if (! $group) {
                continue;
            }

            // Oldest round first, so the newest failure carries the highest
            // number and "ซ้ำครั้งที่ 4" means the fourth time, not the fourth
            // row. Two findings from one round share a number.
            $ordered = $group->sortBy('first_at')->values();
            $position = $ordered->search(fn ($round) => (int) $round->session_id === (int) $row->session_id);

            $map[(int) $id] = [
                'occurrence' => $position === false ? 1 : $position + 1,
                'occasions' => $ordered->count(),
                'points' => (int) $ordered->sum('points'),
                'checkpoint_id' => (int) $row->checkpoint_id,
                'department_id' => $row->department_id === null ? null : (int) $row->department_id,
            ];
        }

        return $map;
    }

    /**
     * One row per repeating checkpoint × department, worst first.
     *
     * $unrestricted is a separate argument rather than an empty-list
     * convention on purpose. departmentsAnsweredFor() returns [] for a user
     * with no department, and users.department_id is nullable - an API where
     * [] meant "no filter" would hand that user every row in the plant. Here a
     * list is always a restriction, and an empty one matches nothing.
     *
     * @param  array<int, int>  $departmentIds
     * @return Collection<int, object>
     */
    public static function grouped(bool $unrestricted, array $departmentIds = [], int $windowDays = self::DEFAULT_WINDOW_DAYS): Collection
    {
        $rows = self::scope(self::base($windowDays), $unrestricted, $departmentIds)
            ->selectRaw('inspection_logs.checkpoint_id as checkpoint_id, ('.self::DEPARTMENT_EXPR.') as department_id, COUNT(DISTINCT inspection_logs.session_id) as occasions, COUNT(*) as points, MAX(inspection_logs.inspected_at) as last_seen')
            ->groupBy('inspection_logs.checkpoint_id')
            ->groupByRaw(self::DEPARTMENT_EXPR)
            ->get();

        if ($rows->isEmpty()) {
            return collect();
        }

        $checkpointIds = $rows->pluck('checkpoint_id')->unique()->all();
        $departments = Department::whereIn('id', $rows->pluck('department_id')->filter()->unique()->all())
            ->pluck('dept_name', 'id');
        $checkpoints = Checkpoint::whereIn('id', $checkpointIds)->get()->keyBy('id');

        // The checkpoint as it is worded today. Ordered oldest first so each
        // later row overwrites the one before it and the newest wording wins;
        // titles get edited, and the group is keyed on checkpoint_id precisely
        // so a typo fix does not split one history in two.
        $snapshots = DB::table('inspection_logs')
            ->whereIn('checkpoint_id', $checkpointIds)
            ->whereNotNull('checkpoint_title_snapshot')
            ->orderBy('inspected_at')
            ->pluck('checkpoint_title_snapshot', 'checkpoint_id');

        return $rows
            ->map(fn ($row) => (object) [
                'checkpoint_id' => (int) $row->checkpoint_id,
                'checkpoint_title' => $snapshots[$row->checkpoint_id]
                    ?? $checkpoints[$row->checkpoint_id]->title
                    ?? 'ไม่ทราบจุดตรวจ',
                'checkpoint_type' => $checkpoints[$row->checkpoint_id]->type ?? 'person',
                'department_id' => $row->department_id === null ? null : (int) $row->department_id,
                'department_name' => $departments[$row->department_id] ?? 'ไม่ระบุแผนก',
                'occasions' => (int) $row->occasions,
                'points' => (int) $row->points,
                'last_seen' => $row->last_seen ? Carbon::parse($row->last_seen) : null,
            ])
            ->sortByDesc(fn ($row) => [$row->occasions, optional($row->last_seen)->timestamp])
            ->values();
    }

    /**
     * The individual failures behind one group, newest first.
     *
     * Loads the corrective action with each, because what was tried last time -
     * root cause, action taken, preventive action - is the material somebody
     * analysing a repeat actually needs. A repeat means the previous fix did
     * not hold.
     *
     * @return Collection<int, InspectionLog>
     */
    public static function occurrences(int $checkpointId, ?int $departmentId, int $windowDays = self::DEFAULT_WINDOW_DAYS): Collection
    {
        $query = self::base($windowDays)
            ->where('inspection_logs.checkpoint_id', $checkpointId);

        $query = $departmentId === null
            ? $query->whereRaw('('.self::DEPARTMENT_EXPR.') IS NULL')
            : $query->whereRaw('('.self::DEPARTMENT_EXPR.') = ?', [$departmentId]);

        return $query
            ->select('inspection_logs.*')
            ->with(['employee', 'location', 'machine.location', 'session', 'recorder', 'rechecks', 'correctiveAction'])
            ->orderByDesc('inspection_logs.inspected_at')
            ->get();
    }

    /**
     * Failures inside the window, rechecks excluded, with the joins the
     * department expression needs.
     *
     * The window is measured from the start of its first day. A round exactly
     * windowDays old is inside it, and stays inside it for the whole of that
     * day rather than falling out at a time of day that depends on when the
     * page happened to be opened.
     */
    private static function base(int $windowDays): \Illuminate\Database\Eloquent\Builder
    {
        return InspectionLog::query()
            ->join('inspection_sessions as s', 's.id', '=', 'inspection_logs.session_id')
            ->leftJoin('employees as emp', 'emp.id', '=', 'inspection_logs.employee_id')
            ->leftJoin('locations as direct_loc', 'direct_loc.id', '=', 'inspection_logs.location_id')
            ->leftJoin('machines as mach', 'mach.id', '=', 'inspection_logs.machine_id')
            ->leftJoin('locations as machine_loc', 'machine_loc.id', '=', 'mach.location_id')
            ->where('inspection_logs.result', 'fail')
            ->whereNull('inspection_logs.parent_id')
            ->where('inspection_logs.inspected_at', '>=', now()->subDays($windowDays)->startOfDay());
    }

    /** @param  array<int, int>  $departmentIds */
    private static function scope(\Illuminate\Database\Eloquent\Builder $query, bool $unrestricted, array $departmentIds): \Illuminate\Database\Eloquent\Builder
    {
        if ($unrestricted) {
            return $query;
        }

        $ids = array_values(array_filter(array_map('intval', $departmentIds)));

        if (empty($ids)) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn(DB::raw('('.self::DEPARTMENT_EXPR.')'), $ids);
    }

    private static function key($checkpointId, $departmentId): string
    {
        return ((int) $checkpointId).':'.($departmentId === null ? 'null' : (int) $departmentId);
    }
}
