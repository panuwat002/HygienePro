<?php

use App\Models\Checkpoint;
use App\Models\Department;
use App\Models\Employee;
use App\Models\InspectionLog;
use App\Models\InspectionSession;
use App\Models\Location;
use App\Models\Machine;
use App\Support\RepeatDefects;

/**
 * A round dated today, so it is not backdated and the inspected_at each test
 * sets survives InspectionLog::booted(). A factory session is dated randomly
 * within the last month, which makes it backdated and silently rewrites every
 * log's inspected_at to the session's own date - the window tests below would
 * all measure the factory's dice instead of the code.
 */
function rdSession(int $departmentId): InspectionSession
{
    return InspectionSession::factory()->create([
        'department_id' => $departmentId,
        'inspection_date' => now()->toDateString(),
    ]);
}

/** A failed log. Written through create() rather than the factory, whose default employee would put a department on every area finding. */
function rdFail(InspectionSession $session, Checkpoint $checkpoint, array $attributes = []): InspectionLog
{
    return InspectionLog::create(array_merge([
        'session_id' => $session->id,
        'checkpoint_id' => $checkpoint->id,
        'employee_id' => null,
        'result' => 'fail',
        'inspected_at' => now()->subDay(),
        'checkpoint_title_snapshot' => $checkpoint->title,
    ], $attributes));
}

function rdRoom(?int $departmentId, string $name = 'ห้องตรวจ'): Location
{
    return Location::create(['location_name' => $name, 'department_id' => $departmentId]);
}

it('groups failures by checkpoint and owning department', function () {
    $dept = Department::factory()->create();
    $checkpoint = Checkpoint::factory()->create();
    $room = rdRoom($dept->id);

    rdFail(rdSession($dept->id), $checkpoint, ['location_id' => $room->id]);
    rdFail(rdSession($dept->id), $checkpoint, ['location_id' => $room->id]);

    $rows = RepeatDefects::grouped(true);

    expect($rows)->toHaveCount(1);
    expect($rows->first()->occasions)->toBe(2);
    expect($rows->first()->department_id)->toBe($dept->id);
});

it('attributes a machine finding to the room department, not the session department', function () {
    $qa = Department::factory()->create(['dept_name' => 'QA']);
    $production = Department::factory()->create(['dept_name' => 'Production']);
    $room = rdRoom($production->id, 'ห้องบรรจุน้ำขวด');
    $machine = Machine::create(['location_id' => $room->id, 'name' => 'เครื่องบรรจุ 1']);
    $checkpoint = Checkpoint::factory()->create(['type' => 'area']);

    rdFail(rdSession($qa->id), $checkpoint, ['machine_id' => $machine->id]);

    expect(RepeatDefects::grouped(true)->first()->department_id)->toBe($production->id);
});

it('attributes a personnel finding to the employee department', function () {
    $qa = Department::factory()->create();
    $packing = Department::factory()->create();
    $employee = Employee::factory()->create(['department_id' => $packing->id]);
    $checkpoint = Checkpoint::factory()->create(['type' => 'person']);

    rdFail(rdSession($qa->id), $checkpoint, ['employee_id' => $employee->id]);

    expect(RepeatDefects::grouped(true)->first()->department_id)->toBe($packing->id);
});

it('falls back to the session department for a room with no department', function () {
    $dept = Department::factory()->create();
    $room = rdRoom(null, 'ห้องที่ยังไม่มีเจ้าของ');
    $checkpoint = Checkpoint::factory()->create(['type' => 'area']);

    rdFail(rdSession($dept->id), $checkpoint, ['location_id' => $room->id]);

    expect(RepeatDefects::grouped(true)->first()->department_id)->toBe($dept->id);
});

it('keeps the same checkpoint in two departments apart', function () {
    $production = Department::factory()->create();
    $packing = Department::factory()->create();
    $checkpoint = Checkpoint::factory()->create();

    rdFail(rdSession($production->id), $checkpoint, ['location_id' => rdRoom($production->id)->id]);
    rdFail(rdSession($packing->id), $checkpoint, ['location_id' => rdRoom($packing->id)->id]);

    $rows = RepeatDefects::grouped(true);

    expect($rows)->toHaveCount(2);
    expect($rows->pluck('occasions')->all())->toBe([1, 1]);
});

it('counts a sub-department separately from its parent', function () {
    $production = Department::factory()->create(['dept_name' => 'Production']);
    $khae = Department::factory()->create([
        'dept_name' => 'ห้องแคะ',
        'parent_department_id' => $production->id,
    ]);
    $checkpoint = Checkpoint::factory()->create();

    rdFail(rdSession($production->id), $checkpoint, ['location_id' => rdRoom($production->id)->id]);
    rdFail(rdSession($khae->id), $checkpoint, ['location_id' => rdRoom($khae->id)->id]);

    $rows = RepeatDefects::grouped(true);

    expect($rows)->toHaveCount(2);
    expect($rows->pluck('department_id')->sort()->values()->all())
        ->toBe(collect([$production->id, $khae->id])->sort()->values()->all());
});

it('keeps a renamed checkpoint as one group and shows the newer title', function () {
    $dept = Department::factory()->create();
    $room = rdRoom($dept->id);
    $checkpoint = Checkpoint::factory()->create(['title' => 'เล็บสั้น']);

    rdFail(rdSession($dept->id), $checkpoint, [
        'location_id' => $room->id,
        'inspected_at' => now()->subDays(20),
        'checkpoint_title_snapshot' => 'เล็บสั้น',
    ]);
    rdFail(rdSession($dept->id), $checkpoint, [
        'location_id' => $room->id,
        'inspected_at' => now()->subDays(2),
        'checkpoint_title_snapshot' => 'เล็บสั้น ตะไบเรียบร้อย',
    ]);

    $rows = RepeatDefects::grouped(true);

    expect($rows)->toHaveCount(1);
    expect($rows->first()->occasions)->toBe(2);
    expect($rows->first()->checkpoint_title)->toBe('เล็บสั้น ตะไบเรียบร้อย');
});

it('counts personnel, machine and area failures alike', function () {
    $dept = Department::factory()->create();
    $room = rdRoom($dept->id);
    $machine = Machine::create(['location_id' => $room->id, 'name' => 'เครื่อง 1']);
    $employee = Employee::factory()->create(['department_id' => $dept->id]);
    $session = rdSession($dept->id);

    rdFail($session, Checkpoint::factory()->create(['type' => 'person']), ['employee_id' => $employee->id]);
    rdFail($session, Checkpoint::factory()->create(['type' => 'area']), ['machine_id' => $machine->id]);
    rdFail($session, Checkpoint::factory()->create(['type' => 'area']), ['location_id' => $room->id]);

    $rows = RepeatDefects::grouped(true);

    expect($rows)->toHaveCount(3);
    expect($rows->every(fn ($row) => $row->department_id === $dept->id))->toBeTrue();
});

it('ignores anything that is not a fail', function () {
    $dept = Department::factory()->create();
    $room = rdRoom($dept->id);
    $checkpoint = Checkpoint::factory()->create();
    $session = rdSession($dept->id);

    foreach (['pass', 'no_production', 'absent'] as $result) {
        rdFail($session, $checkpoint, ['location_id' => $room->id, 'result' => $result]);
    }

    expect(RepeatDefects::grouped(true))->toHaveCount(0);
});

it('does not count a recheck as its own occurrence', function () {
    $dept = Department::factory()->create();
    $room = rdRoom($dept->id);
    $checkpoint = Checkpoint::factory()->create();

    $original = rdFail(rdSession($dept->id), $checkpoint, [
        'location_id' => $room->id,
        'inspected_at' => now()->subDays(5),
    ]);
    rdFail(rdSession($dept->id), $checkpoint, [
        'location_id' => $room->id,
        'inspected_at' => now()->subDay(),
        'parent_id' => $original->id,
    ]);

    $row = RepeatDefects::grouped(true)->first();

    expect($row->occasions)->toBe(1);
    expect($row->points)->toBe(1);
});

it('counts one round that failed many machines as a single occurrence', function () {
    $dept = Department::factory()->create();
    $room = rdRoom($dept->id);
    $checkpoint = Checkpoint::factory()->create(['type' => 'area']);
    $session = rdSession($dept->id);

    foreach (range(1, 12) as $n) {
        $machine = Machine::create(['location_id' => $room->id, 'name' => "เครื่อง {$n}"]);
        rdFail($session, $checkpoint, ['machine_id' => $machine->id]);
    }

    $row = RepeatDefects::grouped(true)->first();

    expect($row->occasions)->toBe(1);
    expect($row->points)->toBe(12);
});

it('includes a failure exactly at the window edge and excludes one past it', function () {
    $dept = Department::factory()->create();
    $room = rdRoom($dept->id);
    $inside = Checkpoint::factory()->create(['title' => 'ขอบใน']);
    $outside = Checkpoint::factory()->create(['title' => 'ขอบนอก']);

    rdFail(rdSession($dept->id), $inside, [
        'location_id' => $room->id,
        'inspected_at' => now()->subDays(90),
    ]);
    rdFail(rdSession($dept->id), $outside, [
        'location_id' => $room->id,
        'inspected_at' => now()->subDays(91),
    ]);

    $rows = RepeatDefects::grouped(true);

    expect($rows)->toHaveCount(1);
    expect($rows->first()->checkpoint_id)->toBe($inside->id);
});

it('ranks occurrences by their session, oldest first', function () {
    $dept = Department::factory()->create();
    $room = rdRoom($dept->id);
    $machine = Machine::create(['location_id' => $room->id, 'name' => 'เครื่อง 1']);
    $checkpoint = Checkpoint::factory()->create(['type' => 'area']);

    $first = rdFail(rdSession($dept->id), $checkpoint, [
        'location_id' => $room->id,
        'inspected_at' => now()->subDays(30),
    ]);
    $second = rdFail(rdSession($dept->id), $checkpoint, [
        'location_id' => $room->id,
        'inspected_at' => now()->subDays(20),
    ]);
    $thirdSession = rdSession($dept->id);
    $third = rdFail($thirdSession, $checkpoint, [
        'location_id' => $room->id,
        'inspected_at' => now()->subDays(10),
    ]);
    // Same round as $third, a second failed point. Same occurrence number.
    $alsoThird = rdFail($thirdSession, $checkpoint, [
        'machine_id' => $machine->id,
        'inspected_at' => now()->subDays(10),
    ]);

    $map = RepeatDefects::forLogs(collect([$first, $second, $third, $alsoThird]));

    expect($map[$first->id]['occurrence'])->toBe(1);
    expect($map[$second->id]['occurrence'])->toBe(2);
    expect($map[$third->id]['occurrence'])->toBe(3);
    expect($map[$alsoThird->id]['occurrence'])->toBe(3);
    expect($map[$third->id]['occasions'])->toBe(3);
    expect($map[$third->id]['points'])->toBe(4);
});

it('shows every department when told it is unrestricted', function () {
    $production = Department::factory()->create();
    $packing = Department::factory()->create();
    $checkpoint = Checkpoint::factory()->create();

    rdFail(rdSession($production->id), $checkpoint, ['location_id' => rdRoom($production->id)->id]);
    rdFail(rdSession($packing->id), $checkpoint, ['location_id' => rdRoom($packing->id)->id]);

    expect(RepeatDefects::grouped(true, []))->toHaveCount(2);
});

it('shows nothing for a restricted caller with an empty department list', function () {
    $dept = Department::factory()->create();
    $checkpoint = Checkpoint::factory()->create();

    rdFail(rdSession($dept->id), $checkpoint, ['location_id' => rdRoom($dept->id)->id]);

    expect(RepeatDefects::grouped(false, []))->toHaveCount(0);
});

it('restricts to the departments it is given', function () {
    $production = Department::factory()->create();
    $packing = Department::factory()->create();
    $checkpoint = Checkpoint::factory()->create();

    rdFail(rdSession($production->id), $checkpoint, ['location_id' => rdRoom($production->id)->id]);
    rdFail(rdSession($packing->id), $checkpoint, ['location_id' => rdRoom($packing->id)->id]);

    $rows = RepeatDefects::grouped(false, [$production->id]);

    expect($rows)->toHaveCount(1);
    expect($rows->first()->department_id)->toBe($production->id);
});
