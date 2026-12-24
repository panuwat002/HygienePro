<?php

/**
 * ApprovalRequest::scopePendingForUser decides whose pending approvals a user
 * is shown. Its department test read:
 *
 *     $deptQ->where('department_id', $user->department_id)
 *           ->orWhere(fn ($q) => $q->whereNull('department_id')->where(...line manager...));
 *
 * users.department_id is nullable and optional on the user form. For a user
 * with no department the first branch compiles to "department_id IS NULL",
 * which is exactly the condition that marks a step as dynamic - so it matched
 * every dynamic step and carried the user straight past the "must be the
 * requester's direct manager" test in the second branch.
 *
 * The same NULL-binding shape has now been found five times in this codebase
 * (random audit schedule, audit mail, dashboard card, canAcknowledge, here).
 *
 * ApprovalRequestPolicy::approve null-checks properly, so this leaked the
 * list, not the ability to act on it. Still other departments' business.
 */

use App\Models\ApprovalFlow;
use App\Models\ApprovalFlowStep;
use App\Models\ApprovalRequest;
use App\Models\Department;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

beforeEach(function () {
    $this->production = Department::create([
        'dept_name' => 'Production',
        'dept_code' => 'PD',
        'visibility_type' => 'isolated',
    ]);

    $this->packing = Department::create([
        'dept_name' => 'Packing',
        'dept_code' => 'PK',
        'visibility_type' => 'isolated',
    ]);

    // The requester's real line manager.
    $this->lineManager = User::create([
        'name' => 'Production Manager',
        'email' => 'prodmgr@example.com',
        'password' => Hash::make('password'),
        'role' => 'manager',
        'level' => 5,
        'department_id' => $this->production->id,
    ]);

    // Same role, a different department, no claim on this request.
    $this->otherManager = User::create([
        'name' => 'Packing Manager',
        'email' => 'packmgr@example.com',
        'password' => Hash::make('password'),
        'role' => 'manager',
        'level' => 5,
        'department_id' => $this->packing->id,
    ]);

    // Same role, no department at all - department_id is optional on the form.
    $this->homelessManager = User::create([
        'name' => 'Unassigned Manager',
        'email' => 'nodept@example.com',
        'password' => Hash::make('password'),
        'role' => 'manager',
        'level' => 5,
        'department_id' => null,
    ]);

    $this->requester = User::create([
        'name' => 'Production Staff',
        'email' => 'prodstaff@example.com',
        'password' => Hash::make('password'),
        'role' => 'staff',
        'level' => 2,
        'department_id' => $this->production->id,
        'manager_id' => $this->lineManager->id,
    ]);

    $this->flow = ApprovalFlow::create([
        'name' => 'CAR approval',
        'target_model' => \App\Models\CorrectiveAction::class,
        'is_active' => true,
    ]);
});

/** A step with no department: "whoever is the requester's direct manager". */
function makeDynamicStep($flow): ApprovalFlowStep
{
    return ApprovalFlowStep::create([
        'approval_flow_id' => $flow->id,
        'step_order' => 1,
        'role' => 'manager',
        'department_id' => null,
        'user_id' => null,
    ]);
}

function makePendingRequest($flow, $requester, $departmentId): ApprovalRequest
{
    return ApprovalRequest::create([
        'approval_flow_id' => $flow->id,
        'department_id' => $departmentId,
        'requester_id' => $requester->id,
        'approvable_id' => 1,
        'approvable_type' => \App\Models\CorrectiveAction::class,
        'current_step_order' => 1,
        'status' => 'pending',
    ]);
}

test('a manager with no department does not see a dynamic step meant for someone else', function () {
    makeDynamicStep($this->flow);
    makePendingRequest($this->flow, $this->requester, $this->production->id);

    expect(ApprovalRequest::pendingForUser($this->homelessManager)->count())->toBe(0);
});

test('the requester\'s own line manager still sees it', function () {
    makeDynamicStep($this->flow);
    makePendingRequest($this->flow, $this->requester, $this->production->id);

    // Guards against "fix" by denying everyone.
    expect(ApprovalRequest::pendingForUser($this->lineManager)->count())->toBe(1);
});

test('a manager of another department does not see a dynamic step', function () {
    makeDynamicStep($this->flow);
    makePendingRequest($this->flow, $this->requester, $this->production->id);

    expect(ApprovalRequest::pendingForUser($this->otherManager)->count())->toBe(0);
});

test('a department step is shown to that department and to nobody else', function () {
    ApprovalFlowStep::create([
        'approval_flow_id' => $this->flow->id,
        'step_order' => 1,
        'role' => 'manager',
        'department_id' => $this->production->id,
        'user_id' => null,
    ]);
    makePendingRequest($this->flow, $this->requester, $this->production->id);

    expect(ApprovalRequest::pendingForUser($this->lineManager)->count())->toBe(1)
        ->and(ApprovalRequest::pendingForUser($this->otherManager)->count())->toBe(0)
        ->and(ApprovalRequest::pendingForUser($this->homelessManager)->count())->toBe(0);
});

test('a step pinned to one person is shown only to that person', function () {
    ApprovalFlowStep::create([
        'approval_flow_id' => $this->flow->id,
        'step_order' => 1,
        'role' => 'manager',
        'department_id' => null,
        'user_id' => $this->otherManager->id,
    ]);
    makePendingRequest($this->flow, $this->requester, $this->production->id);

    expect(ApprovalRequest::pendingForUser($this->otherManager)->count())->toBe(1)
        ->and(ApprovalRequest::pendingForUser($this->lineManager)->count())->toBe(0)
        ->and(ApprovalRequest::pendingForUser($this->homelessManager)->count())->toBe(0);
});
