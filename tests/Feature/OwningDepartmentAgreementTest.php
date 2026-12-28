<?php

/**
 * Three pieces of code answer "whose problem is this?" - the accessor
 * InspectionLog::owningDepartmentId(), the scope ownedByDepartments() that the
 * reports filter with, and the SQL CASE expression RepeatDefects groups by.
 * They are three because a value, a WHERE clause and a GROUP BY key cannot be
 * the same piece of SQL, not because anyone wanted three.
 *
 * This walks every shape of log the system can produce and asserts all three
 * give the same answer. If one is ever changed alone, this fails.
 */

use App\Models\Checkpoint;
use App\Models\Department;
use App\Models\Employee;
use App\Models\InspectionLog;
use App\Models\Machine;
use App\Support\RepeatDefects;

beforeEach(function () {
    $this->owner = Department::factory()->create(['dept_name' => 'Production']);
    $this->walker = Department::factory()->create(['dept_name' => 'QA']);

    $this->ownedRoom = rdRoom($this->owner->id, 'ห้องของฝ่ายผลิต');
    $this->orphanRoom = rdRoom(null, 'ห้องที่ยังไม่มีเจ้าของ');

    $this->checkpoint = Checkpoint::factory()->create();

    // Every round below is walked by QA. That is the normal case for an area
    // round and the reason the session is the wrong thing to count by.
    $this->session = rdSession($this->walker->id);
});

/** @return array<string, InspectionLog> */
function rdEveryShape($test): array
{
    return [
        'a person of the owning department' => rdFail($test->session, $test->checkpoint, [
            'employee_id' => Employee::factory()->create(['department_id' => $test->owner->id])->id,
        ]),

        'a room the owning department runs' => rdFail($test->session, $test->checkpoint, [
            'location_id' => $test->ownedRoom->id,
        ]),

        'a machine standing in that room' => rdFail($test->session, $test->checkpoint, [
            'machine_id' => Machine::create(['location_id' => $test->ownedRoom->id, 'name' => 'เครื่อง A'])->id,
        ]),

        'a machine named together with its room' => rdFail($test->session, $test->checkpoint, [
            'location_id' => $test->ownedRoom->id,
            'machine_id' => Machine::create(['location_id' => $test->ownedRoom->id, 'name' => 'เครื่อง B'])->id,
        ]),
    ];
}

it('agrees with itself across every shape of finding', function () {
    $shapes = rdEveryShape($this);

    foreach ($shapes as $description => $log) {
        expect($log->fresh()->owningDepartmentId())
            ->toBe($this->owner->id, "owningDepartmentId() for {$description}");
    }

    $matched = InspectionLog::ownedByDepartments([$this->owner->id])->pluck('id')->sort()->values()->all();
    $expected = collect($shapes)->pluck('id')->sort()->values()->all();

    expect($matched)->toBe($expected);
});

it('falls back to the round only when no room has an owner', function () {
    $viaRoom = rdFail($this->session, $this->checkpoint, [
        'location_id' => $this->orphanRoom->id,
    ]);

    $viaMachine = rdFail($this->session, $this->checkpoint, [
        'machine_id' => Machine::create(['location_id' => $this->orphanRoom->id, 'name' => 'เครื่อง C'])->id,
    ]);

    foreach ([$viaRoom, $viaMachine] as $log) {
        expect($log->fresh()->owningDepartmentId())->toBe($this->walker->id);
    }

    expect(InspectionLog::ownedByDepartments([$this->walker->id])->pluck('id')->sort()->values()->all())
        ->toBe(collect([$viaRoom->id, $viaMachine->id])->sort()->values()->all());

    // ...and none of them land on the owning department.
    expect(InspectionLog::ownedByDepartments([$this->owner->id])->count())->toBe(0);
});

it('groups in RepeatDefects the same way it filters', function () {
    rdEveryShape($this);

    rdFail($this->session, $this->checkpoint, ['location_id' => $this->orphanRoom->id]);

    $grouped = RepeatDefects::grouped(true);

    foreach ($grouped as $row) {
        $viaScope = InspectionLog::ownedByDepartments([$row->department_id])
            ->where('checkpoint_id', $row->checkpoint_id)
            ->whereNull('parent_id')
            ->where('result', 'fail')
            ->count();

        expect($viaScope)->toBe($row->points,
            "RepeatDefects counted {$row->points} for department {$row->department_id}, the scope finds {$viaScope}");
    }

    // The four owned findings on one side, the orphan round's one on the other.
    expect($grouped->firstWhere('department_id', $this->owner->id)->points)->toBe(4);
    expect($grouped->firstWhere('department_id', $this->walker->id)->points)->toBe(1);
});

it('matches nothing when given no departments', function () {
    rdEveryShape($this);

    expect(InspectionLog::ownedByDepartments([])->count())->toBe(0);
    expect(InspectionLog::ownedByDepartments([0])->count())->toBe(0);
});
