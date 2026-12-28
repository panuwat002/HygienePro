<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

class CorrectiveActionController extends Controller
{
    public function index()
    {
        $user = auth()->user();

        // Base Query
        $query = \App\Models\CorrectiveAction::with([
            'log.checkpoint', 
            'log.location', 
            'log.machine', 
            'log.employee.department',
            'log.location.department',
            'log.machine.location.department',
            'log.session',
            'escalator',
            'assignee',
            // The history column names all four people on every row, so all
            // four load with the page rather than one query per row.
            'resolver',
            'verifier',
        ])
        // Sort Priority: Pending Action ('open', 'assigned') -> Resolved -> Closed
        ->orderByRaw("CASE WHEN status IN ('open', 'assigned') THEN 0 ELSE 1 END ASC")
        ->orderBy('created_at', 'desc');

        // --- NAME FIX PATCH: Removed (Moved to fix_escalated_by.php) ---
        // ---------------------------------------------------------------

        // Filter Logic
        $isQA = $user->isQA();

        if (!$user->isAdmin() && !$isQA) {
            $query->where(function($q) use ($user) {
                $q->where('assigned_to', $user->id)
                  ->orWhere('escalated_by', $user->id);

                // Manager/Supervisor Visibility: See all items in their department
                // ONLY if user is Supervisor/Manager (Level >= 4)
                if ($user->department_id && $user->level >= 4) {
                    // ...and of any department under theirs. ห้องแคะ was split
                    // out of Production and kept Production's head, and
                    // canAcknowledge() was taught that; this page was not, so
                    // that head could not see a single finding raised against
                    // the area they are answerable for.
                    $mine = $this->departmentsAnsweredFor($user->department_id);

                    // Anything connected to their departments: their people,
                    // the areas they run, the machines standing in those areas,
                    // and rounds walked under their name.
                    //
                    // The last of those is what an area finding used to match
                    // on alone - and an area round is stamped with whoever
                    // walked it, so a Production room inspected by QA was
                    // Production's problem that only QA could see.
                    $q->orWhereHas('log.employee', fn ($sq) => $sq->whereIn('department_id', $mine))
                      ->orWhereHas('log.location', fn ($sq) => $sq->whereIn('department_id', $mine))
                      ->orWhereHas('log.machine.location', fn ($sq) => $sq->whereIn('department_id', $mine))
                      ->orWhereHas('log.session', fn ($sq) => $sq->whereIn('department_id', $mine));
                }
            });
        }

        $actions = $query->get();

        $openActions = $actions->whereIn('status', ['open', 'assigned', 'resolved']);
        $completedActions = $actions->whereIn('status', ['closed', 'verified']);
        
        // Who a finding can be handed to.
        //
        // This used to be "anyone in a department whose NAME contains
        // Production or ผลิต", so a finding raised in Quality Assurance could
        // only ever be assigned to somebody in Production - the department that
        // owns the problem could not be given it. Matching on the name also
        // meant renaming a department broke assignment with nothing to show
        // for it.
        //
        // It is now everyone senior enough to take responsibility for work,
        // wherever they are; which of them a given finding may go to is decided
        // per finding below, from the department that finding belongs to.
        $assignableUsers = \App\Models\User::with('department')
            ->where(function($q) {
                $q->whereIn('role', ['supervisor', 'manager'])
                  ->orWhere('level', '>=', 4);
            })
            ->orderBy('department_id')
            ->orderBy('name')
            ->get();

        // Per finding: the department it was raised against, that department's
        // parent, and any department under it. A head answers for their own
        // area and for anything split out of it - the same reach
        // User::canAcknowledge() allows.
        $routableDepartments = $openActions
            ->mapWithKeys(fn ($action) => [
                $action->id => $this->departmentsAnsweredFor($action->log?->owningDepartmentId()),
            ]);

        // How often this has happened before. Two queries for the whole page,
        // whatever its length - this list is unpaginated, and three N+1 loops
        // have already had to be taken off the verification page.
        //
        // Only for a viewer who already sees every finding in their area. An
        // operator looking at the one task assigned to them would otherwise be
        // shown a number counted from failures they cannot open, which is both
        // other departments' business and impossible for them to check.
        $seesDepartmentWide = $user->isAdmin() || $isQA || ($user->department_id && $user->level >= 4);

        $repeats = $seesDepartmentWide
            ? \App\Support\RepeatDefects::forLogs($actions->pluck('log')->filter())
            : [];

        // Calculate Stats
        $stats = [
            'total' => $actions->count(),
            'open' => $openActions->whereIn('status', ['open', 'assigned'])->count(),
            'resolved' => $openActions->where('status', 'resolved')->count(),
            'closed' => $completedActions->count(),
            // Only work nobody has done yet. A finding that was fixed and is
            // waiting on QA has its own card ("แก้ไขแล้ว (รอตรวจ)") and counting
            // it here too made this number disagree with the morning notice,
            // which is how one screen ends up arguing with another.
            'overdue' => $actions->where('due_date', '<', now())->whereIn('status', ['open', 'assigned'])->count(),
        ];

        // QA stepping in for another department is deliberate - it gets the
        // floor cleaned sooner than waiting for the department to pick the
        // ticket up. The risk is not that it happens; it is that it becomes
        // every time and nobody notices, because a finished record looks the
        // same either way. Counted here so the pattern can be taken to the
        // department with a number rather than a feeling.
        $onBehalf = $actions
            ->filter(fn ($action) => $action->resolved_at
                && $action->resolved_at->greaterThanOrEqualTo(now()->startOfMonth())
                && $action->wasResolvedOnBehalf());

        $onBehalfStats = [
            'count' => $onBehalf->count(),
            'byDepartment' => $onBehalf
                ->groupBy(fn ($action) => $action->log?->owningDepartmentId())
                ->map->count()
                ->mapWithKeys(fn ($count, $departmentId) => [
                    (\App\Models\Department::find($departmentId)?->dept_name ?? 'ไม่ระบุแผนก') => $count,
                ])
                ->sortDesc(),
        ];

        // AI Smart Tags Trend (Top 5 tags)
        $aiTagsTrend = $actions->pluck('ai_tags')->flatten()->filter()->countBy()->sortDesc()->take(5);

        return view('corrective.index', compact('openActions', 'completedActions', 'assignableUsers', 'routableDepartments', 'repeats', 'stats', 'onBehalfStats', 'aiTagsTrend'));
    }

    /**
     * A department, the one it was split out of, and the ones split out of it.
     *
     * ห้องแคะ was separated from Production and kept Production's head, so a
     * finding in either is that head's business. Used both for who may see a
     * finding and for who it may be handed to, so the two cannot disagree.
     *
     * @return array<int, int>
     */
    private function departmentsAnsweredFor(?int $departmentId): array
    {
        if (! $departmentId) {
            return [];
        }

        $department = \App\Models\Department::select('id', 'parent_department_id')->find($departmentId);

        if (! $department) {
            return [$departmentId];
        }

        return \App\Models\Department::query()
            ->where('id', $departmentId)
            ->orWhere('parent_department_id', $departmentId)
            ->when($department->parent_department_id, fn ($q) => $q
                ->orWhere('id', $department->parent_department_id))
            ->pluck('id')
            ->all();
    }

    public function assign(Request $request)
    {
        $request->validate([
            'action_id' => 'required|exists:corrective_actions,id',
            'assigned_to' => 'required|exists:users,id',
            'due_date' => 'nullable|date|after_or_equal:today'
        ]);

        $action = \App\Models\CorrectiveAction::findOrFail($request->action_id);

        // Reassigning a closed CAR silently reopened finished audit work.
        if ($action->status === 'closed') {
            return back()->with('error', 'ใบแจ้งปัญหานี้ปิดไปแล้ว ไม่สามารถจ่ายงานใหม่ได้ (CAR is already closed)');
        }

        $user = auth()->user();
        // Who owns the problem, not who found it. See InspectionLog::owningDepartmentId().
        $targetDeptId = $action->log?->owningDepartmentId();

        $assignee = \App\Models\User::find($request->assigned_to);
        $routable = $this->departmentsAnsweredFor($targetDeptId);

        // Authorization: Admin, QA, or Manager/Supervisor (level >= 4) of the target department
        if (!$user->isAdmin() && !$user->isQA()) {
            if ($user->level < 4 || ! in_array($user->department_id, $routable, true)) {
                return back()->with('error', 'คุณไม่มีสิทธิ์กำหนดผู้รับผิดชอบงานนี้ (Unauthorized to assign)');
            }
        }

        // Where the work may go, for everyone including QA and admin. The
        // dropdown hides the people a finding cannot be handed to, and a check
        // that only lives in the browser is decoration.
        //
        // QA and admins stay assignable from any department: QA taking a
        // finding on themselves is one of the three routes this page is for.
        if ($assignee
            && ! $assignee->isAdmin()
            && ! $assignee->isQA()
            && ! in_array($assignee->department_id, $routable, true)) {
            return back()->with('error', 'มอบหมายข้ามสายงานไม่ได้ — เลือกคนในแผนกที่พบข้อบกพร่อง แผนกแม่ หรือแผนกย่อยของแผนกนั้น');
        }
        
        $oldAssignee = $action->assigned_to;
        
        $dueDate = $request->due_date ? \Carbon\Carbon::parse($request->due_date) : $action->due_date;
        if ($request->filled('due_preset')) {
            $presetMap = [
                '2h' => now()->addHours(2),
                '1d' => now()->addDay(),
                '3d' => now()->addDays(3),
                '7d' => now()->addDays(7),
            ];
            if (isset($presetMap[$request->due_preset])) {
                $dueDate = $presetMap[$request->due_preset];
            }
        }

        $action->update([
            'assigned_to' => $request->assigned_to,
            'assigned_at' => now(),
            'status' => 'assigned',
            'due_date' => $dueDate,
            'financial_loss' => $request->input('financial_loss', $action->financial_loss),
        ]);

        // Manual Activity Log
        \App\Models\ActivityLog::create([
            'user_id' => auth()->id(),
            'action' => 'change_assignee',
            'model_type' => \App\Models\CorrectiveAction::class,
            'model_id' => $action->id,
            'old_values' => ['assigned_to' => $oldAssignee],
            'new_values' => ['assigned_to' => $request->assigned_to],
            'description' => 'Changed assignee for CAR #' . $action->id,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);

        // Email Notification
        try {
            $recipient = \App\Models\User::find($request->assigned_to);
            if ($recipient && $recipient->email && $recipient->wantsEmailFor('email_car_new')) {
                \Illuminate\Support\Facades\Mail::to($recipient->email)->send(new \App\Mail\NewCAREscalated($action));
            }
        } catch (\Exception $e) {
            \Log::error('Failed to send CAR assignment email: ' . $e->getMessage());
        }

        return back()->with('success', 'Assigned task to user successfully.');
    }

    public function escalate(Request $request)
    {
        $request->validate([
            'log_id' => 'required|exists:inspection_logs,id',
            'note' => 'nullable|string',
            'assignee_id' => 'nullable|exists:users,id',
            'due_date' => 'nullable|date|after_or_equal:today',
        ]);

        $log = \App\Models\InspectionLog::find($request->log_id);
        
        $user = auth()->user();
        $targetDeptId = $log?->owningDepartmentId();
        
        // Authorization: Admin, QA, Inspector of this session, or Manager/Supervisor of target dept
        if (!$user->isAdmin() && !$user->isQA() && $log->session?->inspector_id !== $user->id) {
            if ($user->level < 4 || $user->department_id !== $targetDeptId) {
                return back()->with('error', 'คุณไม่มีสิทธิ์สร้างใบแจ้งปัญหา (Unauthorized to escalate)');
            }
        }

        $assigneeId = $request->assignee_id;
        
        // SECURITY FIX: Ensure the assignee is from the SAME department
        if ($assigneeId && !$user->isAdmin() && !$user->isQA()) {
            $assignee = \App\Models\User::find($assigneeId);
            if ($assignee && $assignee->department_id !== $targetDeptId && !$assignee->isAdmin() && !$assignee->isQA()) {
                return back()->with('error', 'ไม่สามารถจ่ายงานข้ามแผนกได้ (Cannot assign to user in different department)');
            }
        }
        // BUG-010 Fix: Extract magic number / Use config
        $defaultDueHours = 24;
        $dueDate = $request->due_date ? \Carbon\Carbon::parse($request->due_date) : now()->addHours($defaultDueHours);

        $existing = \App\Models\CorrectiveAction::where('inspection_log_id', $log->id)->first();

        // A CAR that has already been resolved or closed is a finished audit record.
        // updateOrCreate() used to silently reopen and rewrite it, which let anyone
        // authorised to escalate in this department erase the recorded root cause and
        // reassign the escalator. Refuse instead.
        if ($existing && in_array($existing->status, ['resolved', 'closed'], true)) {
            return back()->with('error', 'ใบแจ้งปัญหานี้ปิดไปแล้ว ไม่สามารถแจ้งซ้ำได้ (CAR already resolved/closed)');
        }

        $attributes = [
            'status' => $assigneeId ? 'assigned' : 'open',
            'root_cause' => $request->note,
            'assigned_to' => $assigneeId,
            'assigned_at' => $assigneeId ? now() : null,
            'due_date' => $dueDate,
            'ai_tags' => \App\Services\AIService::getTagsFromFinding($request->note ?? ''),
        ];

        // escalated_by is the key close() authorises on, so it is set once at creation
        // and never transferred by a later escalate() on the same log.
        if (! $existing) {
            $attributes['escalated_by'] = auth()->id();
        }

        $action = \App\Models\CorrectiveAction::updateOrCreate(
            ['inspection_log_id' => $log->id],
            $attributes
        );

        // Email Notification
        try {
            $deptId = $log->session->department_id;
            
            // Determine Recipients
            $recipients = collect();
            if ($assigneeId) {
                $user = \App\Models\User::find($assigneeId);
                if ($user) $recipients->push($user);
            } else {
                // Auto-route to Managers and Supervisors
                $recipients = \App\Models\User::where('department_id', $deptId)
                            ->where(function($q) {
                                $q->whereIn('role', ['supervisor', 'manager'])
                                  ->orWhere('level', '>=', 4);
                            })
                            ->get();
            }
            
            $emails = [];
            foreach ($recipients as $recipient) {
                $recipient->notify(new \App\Notifications\NewCARNotification($action));
                if ($recipient->email && $recipient->wantsEmailFor('email_car_new')) {
                    $emails[] = $recipient->email;
                }
            }

            if (count($emails) > 0) {
                \Illuminate\Support\Facades\Mail::bcc($emails)->send(new \App\Mail\NewCAREscalated($action));
            }
        } catch (\Exception $e) {
            \Log::error('Failed to send CAR email: ' . $e->getMessage());
        }

        return back()->with('success', 'Defect escalated' . ($assigneeId ? ' & assigned' : '') . ' successfully.');
    }

    public function resolve(Request $request)
    {
        $request->validate([
            'action_id' => 'required|exists:corrective_actions,id',
            'action_taken' => 'required|string',
            'preventive_action' => 'required|string',
            'proof_image' => 'required|mimes:jpeg,png,jpg,gif,webp|max:10240' // 10MB
        ]);

        $action = \App\Models\CorrectiveAction::findOrFail($request->action_id);

        // A closed CAR is a finished audit record. Without this guard it could be
        // pushed back to 'resolved' indefinitely — and resolve() sets assigned_to to
        // the caller, so the escalator of a closed ticket could reopen it and claim
        // ownership of work someone else completed.
        if ($action->status === 'closed') {
            return back()->with('error', 'ใบแจ้งปัญหานี้ปิดไปแล้ว ไม่สามารถแก้ไขได้ (CAR is already closed)');
        }

        $user = auth()->user();
        if ($action->assigned_to !== $user->id && $action->escalated_by !== $user->id && !$user->isAdmin() && !$user->isQA()) {
            return back()->with('error', 'คุณไม่มีสิทธิ์แก้ไขรายการนี้ (Only assigned user or escalator can resolve)');
        }
        
        $path = $request->file('proof_image')->store('corrective_proofs', 'public');

        $action->update([
            'status' => 'resolved',
            'action_taken' => $request->action_taken,
            'preventive_action' => $request->preventive_action,
            'proof_image' => $path,
            'resolved_at' => now(),
            // Who did it, in its own column.
            //
            // This used to write the resolver into assigned_to - "auto-claim by
            // resolver" - so the moment QA fixed something on Production's
            // behalf, the record stopped saying it had ever been Production's.
            // Stepping in for another department is meant to be an exception
            // made for speed, and nothing could count it; what cannot be
            // counted cannot be noticed turning into the rule.
            'resolved_by' => $user->id,
            // Nobody had it, so the person who did it takes it. If somebody was
            // already assigned, that stays - it is who was answerable.
            'assigned_to' => $action->assigned_to ?? $user->id,
        ]);

        if ($action->log) {
            $action->log->update([
                'correction_action' => $request->action_taken
            ]);
        }

        // Loop Engineering: Work is resolved, goes back to QA via Verify page.
        // Removed startApprovalFlow() to break the linear cycle.

        // Notify the person who escalated it
        if ($action->escalator) {
            $action->escalator->notify(new \App\Notifications\CARResolvedNotification($action));
        } elseif ($action->log && $action->log->session) {
            // Notify the inspector if escalator relation doesn't exist
            $inspector = \App\Models\User::find($action->log->session->inspector_id);
            if ($inspector) {
                $inspector->notify(new \App\Notifications\CARResolvedNotification($action));
            }
        }

        return back()->with('success', 'Corrective action resolved successfully.');
    }

    public function delegate(Request $request)
    {
        $request->validate([
            'action_id' => 'required|exists:corrective_actions,id',
            'assigned_to' => 'required|exists:users,id'
        ]);

        $action = \App\Models\CorrectiveAction::findOrFail($request->action_id);
        
        $user = auth()->user();
        $targetDeptId = $action->log?->session?->department_id;

        // Only Manager of the Target Department, Admin, or QA can delegate
        if ($user->department_id !== $targetDeptId && !$user->isAdmin() && !$user->isQA()) {
            return back()->with('error', 'คุณไม่มีสิทธิ์มอบหมายงานในแผนกนี้ (Only Manager of the target department can delegate)');
        }

        // Only Managers (level >= 5) or QA/Admin can delegate
        if ($user->level < 5 && !$user->isAdmin() && !$user->isQA()) {
            return back()->with('error', 'คุณต้องมีสิทธิ์ระดับ Manager ขึ้นไปเพื่อมอบหมายงาน (Manager level required)');
        }

        // SECURITY FIX: Ensure the assignee is from the SAME department
        if (!$user->isAdmin() && !$user->isQA()) {
            $assignee = \App\Models\User::find($request->assigned_to);
            if ($assignee && $assignee->department_id !== $targetDeptId && !$assignee->isAdmin() && !$assignee->isQA()) {
                return back()->with('error', 'ไม่สามารถจ่ายงานข้ามแผนกได้ (Cannot delegate to user in different department)');
            }
        }

        $action->update([
            'assigned_to' => $request->assigned_to,
            'assigned_at' => now(),
            'status' => 'open' // Still open, just assigned
        ]);

        return back()->with('success', 'มอบหมายงานเรียบร้อยแล้ว (Work delegated successfully.)');
    }

    /**
     * QA confirms the fix was really made.
     *
     * This step existed in the data and nowhere in the building. A finding
     * reached 'resolved' here, and the only control offered was a link to the
     * verification page - where the matching card, already verified as an
     * inspection record, had nothing left to press. The finding sat in
     * "สิ่งที่ต้องดำเนินการ" with no action in the system able to move it, for
     * as long as anyone cared to look at it.
     *
     * The two records are brought back together here as well: the log keeps
     * its own verification_status, and leaving it at 'reclean' after the fix
     * had been checked is what kept the card in สั่งแก้ไข. One act of
     * checking, so one write to both.
     */
    public function verifyFix(Request $request)
    {
        $request->validate(['action_id' => 'required|exists:corrective_actions,id']);

        $action = \App\Models\CorrectiveAction::with('log')->findOrFail($request->action_id);
        $user = auth()->user();

        // Same reach as close(): QA, an admin, the person who raised it, or a
        // manager answering for the department that owns it.
        $owner = $action->log?->owningDepartmentId();
        $isAuthorisedManager = $user->level >= 5
            && $owner !== null
            && in_array($user->department_id, \App\Models\CorrectiveAction::departmentsAnsweringFor($owner), true);

        if ($user->id !== $action->escalated_by && ! $user->isAdmin() && ! $user->isQA() && ! $isAuthorisedManager) {
            return back()->with('error', 'คุณไม่มีสิทธิ์ทวนสอบรายการนี้ (Only QA, the escalator, or the owning manager can verify)');
        }

        if ($action->status !== 'resolved') {
            return back()->with('error', 'ทวนสอบได้เฉพาะรายการที่บันทึกการแก้ไขแล้วเท่านั้น (Only a resolved finding can be verified)');
        }

        // Checking your own work is not much of a check, and this used to
        // refuse it. On a shift with one QA supervisor - who is often also the
        // person who stepped in and did the fix - that refusal did not produce
        // a second pair of eyes. It produced a finding that could never be
        // closed by anyone, which hides more than a self-check does.
        //
        // So it is allowed and labelled instead, the way the verification page
        // already labels a round whose inspector and verifier are the same
        // person. The second signature still exists: a manager approves after
        // this, and that is someone else by construction.
        if (blank($action->action_taken)) {
            return back()->with('error', 'ยังไม่ได้บันทึกวิธีแก้ไข จึงทวนสอบไม่ได้ (No action recorded to verify)');
        }

        $action->update([
            'status' => 'verified',
            'verified_by' => $user->id,
            'verified_at' => now(),
        ]);

        // The inspection log is the other half of the same finding. Left at
        // 'reclean' it keeps the card on the supervisor's สั่งแก้ไข tab after
        // the work is done, which is the shape of stuck this whole change is
        // about.
        if ($action->log && in_array($action->log->verification_status, ['reclean', null], true)) {
            $action->log->update([
                'verification_status' => 'verified',
                'verified_at' => now(),
                'verifier_id' => $user->id,
            ]);
        }

        try {
            $action->startApprovalFlow();
        } catch (\Throwable $e) {
            // No approval flow configured is a setup question, not a reason to
            // lose the verification that just happened.
            \Log::warning('CAR verified but approval flow did not start: ' . $e->getMessage());
        }

        return back()->with('success', 'ทวนสอบเรียบร้อย รายการนี้รอการอนุมัติปิดงาน');
    }

    public function close(Request $request)
    {
        $request->validate(['action_id' => 'required|exists:corrective_actions,id']);
        
        // findOrFail, not find: the `exists` rule above queries the raw table and so
        // matches soft-deleted rows, which find() then excludes — leaving $action null
        // and 500ing on the update below. 404 is the right answer for a trashed CAR.
        $action = \App\Models\CorrectiveAction::findOrFail($request->action_id);

        $isQA = auth()->user()->isQA();
        $isManager = auth()->user()->level >= 5;
        $targetDeptId = $action->log?->session?->department_id;

        // Manager can only close tickets in their own department. Strict comparison and
        // an explicit null guard: with loose ==, a departmentless manager matched an
        // orphaned log's null department and was treated as authorised.
        $isAuthorizedManager = $isManager
            && $targetDeptId !== null
            && auth()->user()->department_id === $targetDeptId;

        if (auth()->id() != $action->escalated_by && !auth()->user()->isAdmin() && !$isQA && !$isAuthorizedManager) {
             return back()->with('error', 'Only the escalator, QA, or authorized Manager can close this ticket.');
        }

        // Closing says the problem is fixed and somebody checked. With nothing
        // written down the record cannot answer the question it exists for, so
        // say what is missing rather than letting the model guard throw.
        if (blank($action->action_taken)) {
            return back()->with('error', 'ยังไม่ได้บันทึกวิธีแก้ไข จึงปิดใบนี้ไม่ได้ — กรุณาบันทึกสิ่งที่ทำไปก่อน (ถ้าตรวจซ้ำแล้วไม่พบปัญหา ให้ระบุไว้เช่นกัน)');
        }

        $action->update([
            'status' => 'closed',
            'closed_at' => now()
        ]);

        // Email Notification: Send Email to Assignee when QA closes the ticket
        if ($action->assignee) {
            try {
                $action->assignee->notify(new \App\Notifications\CARClosedNotification($action));
            } catch (\Exception $e) {
                \Log::error('Failed to send CARClosedNotification: ' . $e->getMessage());
            }
        }

        // --- AUTO-APPROVE INSPECTION LOG AND RELATED GROUP LOGS ---
        if ($action->inspection_log_id) {
            $log = \App\Models\InspectionLog::find($action->inspection_log_id);
            if ($log) {
                // Determine the new status based on the user's role closing the CAR
                $newStatus = null;
                $user = auth()->user();
                
                if ($user->isAdmin() || $user->isQA() || $user->level >= 5) {
                    $newStatus = 'approved';
                } elseif ($user->level >= 4) { // Supervisor
                    $newStatus = 'verified';
                } // Inspector / Staff (Level < 4) do not auto-approve/verify. Log remains 'reclean'
                
                if ($newStatus) {
                    // 1. Update the primary log
                    $log->update([
                        'verification_status' => $newStatus,
                        'verified_at' => now()
                    ]);
    
                    // 2. Find and close ALL related 'reclean' logs in the same group
                    //    Group = Same session + Same employee/machine/location
                    $relatedQuery = \App\Models\InspectionLog::where('session_id', $log->session_id)
                        ->where('verification_status', 'reclean');
                    
                    // BUG-002 Fix: Better targeting of related logs
                    // Ensure we don't accidentally select all logs if identifiers are missing
                    $hasIdentifier = false;
    
                    if ($log->employee_id) {
                        $relatedQuery->where('employee_id', $log->employee_id);
                        $hasIdentifier = true;
                    } 
                    if ($log->machine_id) {
                        $relatedQuery->where('machine_id', $log->machine_id);
                        $hasIdentifier = true;
                    }
                    if ($log->location_id) {
                        // Only use location if it's an Area inspection (no machine/employee)
                        // Or if we want to group by location generally. 
                        // Current logic implies specific target.
                        if (!$log->machine_id && !$log->employee_id) {
                            $relatedQuery->where('location_id', $log->location_id);
                            $hasIdentifier = true;
                        }
                    }
    
                    // Guard: If no valid identifier found (unlikely but safe), don't update others
                    if (!$hasIdentifier) {
                        $relatedQuery->whereRaw('0 = 1'); // Return empty set
                    }
    
                    $relatedLogs = $relatedQuery->get();
    
                    foreach ($relatedLogs as $relatedLog) {
                        // Check if this log's CAR is also closed
                        $relatedCAR = $relatedLog->correctiveAction;
                        
                        if (!$relatedCAR || $relatedCAR->status === 'closed') {
                            // No CAR or CAR is closed -> Approve this log too
                            $relatedLog->update([
                                'verification_status' => $newStatus,
                                'verified_at' => now()
                            ]);
                        }
                    }
                }
            }
        }
        // -----------------------------------

        return back()->with('success', 'Ticket closed.');
    }
}
