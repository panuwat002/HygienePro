<?php

/**
 * Every counting report scoped and grouped by session.department_id - the
 * department that WALKED the round. An area round is stamped with whoever
 * walked it, and that is QA, so Production's rooms, Production's machines and
 * the cost of repairing them were all reported as QA's business: absent from
 * the Production head's own charts and offender rankings, and billed to QA on
 * the money report.
 *
 * The corrective action page and ปัญหาซ้ำซาก already use the owning
 * department. These make the rest of the reports agree.
 */

use App\Models\Checkpoint;
use App\Models\CorrectiveAction;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Machine;
use App\Models\User;

beforeEach(function () {
    $this->production = Department::create([
        'dept_name' => 'Production',
        'dept_code' => 'PD',
        'visibility_type' => 'isolated',
    ]);

    $this->qaDept = Department::create([
        'dept_name' => 'QA',
        'dept_code' => 'QA',
        'visibility_type' => 'isolated',
    ]);

    // Answers for Production, and confined to it.
    $this->productionHead = User::factory()->create([
        'department_id' => $this->production->id,
        'role' => 'manager',
        'level' => 5,
    ]);

    $this->admin = User::factory()->create([
        'department_id' => $this->qaDept->id,
        'role' => 'admin',
        'level' => 9,
    ]);

    $this->productionRoom = rdRoom($this->production->id, 'ห้องเจาะมะพร้าว');

    // The round that finds everything below is walked by QA, as area rounds are.
    $this->qaRound = rdSession($this->qaDept->id);
});

it('puts a room findings in the owning department charts, not the inspector ones', function () {
    $checkpoint = Checkpoint::factory()->create(['title' => 'พื้นสะอาด', 'type' => 'area']);

    rdFail($this->qaRound, $checkpoint, ['location_id' => $this->productionRoom->id]);

    $response = $this->actingAs($this->productionHead)->get(route('reports.index'))->assertOk();

    expect($response->viewData('recurringAreas'))->toHaveCount(1);
    expect($response->viewData('commonDefects'))->toHaveCount(1);
});

it('keeps another department findings out of those charts', function () {
    $checkpoint = Checkpoint::factory()->create(['type' => 'area']);
    $qaRoom = rdRoom($this->qaDept->id, 'ห้องแล็บ QA');

    rdFail($this->qaRound, $checkpoint, ['location_id' => $qaRoom->id]);

    $response = $this->actingAs($this->productionHead)->get(route('reports.index'))->assertOk();

    expect($response->viewData('recurringAreas'))->toHaveCount(0);
    expect($response->viewData('commonDefects'))->toHaveCount(0);
});

it('ranks a machine under the department whose room it stands in', function () {
    $checkpoint = Checkpoint::factory()->create(['type' => 'area']);
    $machine = Machine::create([
        'location_id' => $this->productionRoom->id,
        'name' => 'เครื่องเจาะ 1',
        'is_active' => true,
    ]);

    rdFail($this->qaRound, $checkpoint, [
        'machine_id' => $machine->id,
        'inspected_at' => now(),
    ]);

    $response = $this->actingAs($this->productionHead)->get(route('reports.offenders'))->assertOk();

    expect($response->viewData('machineOffenders'))->toHaveCount(1);
    expect($response->viewData('areaOffenders'))->toHaveCount(0);
});

it('bills the repair to the department that owns the room', function () {
    $checkpoint = Checkpoint::factory()->create(['type' => 'area']);

    $log = rdFail($this->qaRound, $checkpoint, [
        'location_id' => $this->productionRoom->id,
        'inspected_at' => now(),
    ]);

    CorrectiveAction::create([
        'inspection_log_id' => $log->id,
        'status' => 'closed',
        'escalated_by' => $this->admin->id,
        'financial_loss' => 1500,
    ]);

    $response = $this->actingAs($this->admin)
        ->get(route('reports.money', ['month' => now()->format('Y-m')]))
        ->assertOk();

    $losses = $response->viewData('deptLosses');

    expect($losses)->toHaveKey('Production');
    expect($losses)->not->toHaveKey('QA');
    expect((float) $losses['Production'])->toBe(1500.0);
});

it('still counts a personnel finding against the employee department', function () {
    $checkpoint = Checkpoint::factory()->create(['type' => 'person']);
    $employee = Employee::factory()->create(['department_id' => $this->production->id]);

    rdFail($this->qaRound, $checkpoint, [
        'employee_id' => $employee->id,
        'inspected_at' => now(),
    ]);

    $response = $this->actingAs($this->productionHead)->get(route('reports.index'))->assertOk();

    expect($response->viewData('recurringPersonnel'))->toHaveCount(1);
});
