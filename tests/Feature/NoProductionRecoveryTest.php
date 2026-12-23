<?php

/**
 * Two faults reported from the floor on 23 Dec 2026, when three rooms
 * (ห้องเจาะมะพร้าว, ห้องบรรจุน้ำขวด, ห้องบรรจุพุดดิ้ง) showed
 * "งดใช้งานทั้งหมด" and the inspector could not press anything:
 *
 *   1. Once every target in a room carries a no_production log, the dashboard
 *      renders each row with a disabled checkbox and no name attribute, so no
 *      target can be submitted. Nothing on the dashboard takes it back. The
 *      only escape was "เริ่มรอบใหม่", which throws away the whole
 *      department's round for the sake of one room.
 *
 *   2. The quick "ไม่มีผลิต" radio is offered on a room's own area row as well
 *      as on its machines, but storeBulkNoProductionRemainingMachines dropped
 *      every non-machine target on the floor - and still answered 200 with
 *      "บันทึกเรียบร้อย". The inspector was told the room was recorded when
 *      nothing had been written.
 */

use App\Models\Checkpoint;
use App\Models\Department;
use App\Models\InspectionLog;
use App\Models\InspectionSession;
use App\Models\Location;
use App\Models\Machine;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

beforeEach(function () {
    $this->deptQA = Department::create([
        'dept_name' => 'Quality Assurance',
        'dept_code' => 'QA',
        'visibility_type' => 'global',
    ]);

    $this->deptPd = Department::create([
        'dept_name' => 'Production',
        'dept_code' => 'PD',
        'visibility_type' => 'isolated',
    ]);

    $this->staff = User::create([
        'name' => 'QA Staff',
        'email' => 'staff@example.com',
        'password' => Hash::make('password'),
        'role' => 'staff',
        'level' => 2,
        'department_id' => $this->deptQA->id,
    ]);

    $this->supervisor = User::create([
        'name' => 'QA Supervisor',
        'email' => 'supervisor@example.com',
        'password' => Hash::make('password'),
        'role' => 'supervisor',
        'level' => 4,
        'department_id' => $this->deptQA->id,
    ]);

    // An inspector from another department, with no claim on the round.
    $this->outsider = User::create([
        'name' => 'Line Staff',
        'email' => 'outsider@example.com',
        'password' => Hash::make('password'),
        'role' => 'staff',
        'level' => 2,
        'department_id' => $this->deptPd->id,
    ]);

    // ห้องเจาะมะพร้าว, as reported: area checkpoints of its own plus machines.
    $this->room = Location::create(['location_name' => 'ห้องเจาะมะพร้าว']);
    $this->areaCp = Checkpoint::create([
        'title' => 'พื้น/ผนัง/เพดาน',
        'description' => 'clean',
        'is_active' => true,
        'type' => 'area',
    ]);
    $this->room->checkpoints()->attach($this->areaCp->id);

    $this->machineCp = Checkpoint::create([
        'title' => 'ตัวเครื่องสะอาด',
        'description' => 'clean',
        'is_active' => true,
        'type' => 'area',
    ]);
    $this->machineA = Machine::create(['location_id' => $this->room->id, 'name' => 'เครื่องเจาะ 1', 'is_active' => true]);
    $this->machineB = Machine::create(['location_id' => $this->room->id, 'name' => 'เครื่องเจาะ 2', 'is_active' => true]);
    $this->machineA->checkpoints()->attach($this->machineCp->id);
    $this->machineB->checkpoints()->attach($this->machineCp->id);

    $this->session = InspectionSession::create([
        'department_id' => $this->deptPd->id,
        'inspection_date' => now()->toDateString(),
        'shift' => 'morning',
        'inspector_id' => $this->staff->id,
        'status' => 'in_progress',
        'type' => 'area',
        'round' => 1,
    ]);
});

/** Mark the whole room no_production, the way the "ไม่มีผลิต ทั้งห้อง" button does. */
function markWholeRoomIdle($session, $room, $areaCp, $machines, $machineCp): void
{
    InspectionLog::create([
        'session_id' => $session->id,
        'location_id' => $room->id,
        'machine_id' => null,
        'checkpoint_id' => $areaCp->id,
        'result' => 'no_production',
        'inspected_at' => now(),
    ]);

    foreach ($machines as $m) {
        InspectionLog::create([
            'session_id' => $session->id,
            'location_id' => $room->id,
            'machine_id' => $m->id,
            'checkpoint_id' => $machineCp->id,
            'result' => 'no_production',
            'inspected_at' => now(),
        ]);
    }
}

// ---------------------------------------------------------------------------
// Fault 2: the area target was dropped silently
// ---------------------------------------------------------------------------

test('a room area marked ไม่มีผลิต is actually written, not silently dropped', function () {
    $this->actingAs($this->staff);

    $response = $this->postJson(
        route('inspection.area.bulk-no-production-remaining', [
            'session' => $this->session->id,
            'location' => $this->room->id,
        ]),
        ['targets_query' => "loc:{$this->room->id}"]
    );

    $response->assertStatus(200);

    $areaLog = InspectionLog::where('session_id', $this->session->id)
        ->where('location_id', $this->room->id)
        ->whereNull('machine_id')
        ->first();

    expect($areaLog)->not->toBeNull()
        ->and($areaLog->result)->toBe('no_production');
});

test('marking only the room area idle leaves its machines alone', function () {
    // This is what separates this endpoint from "ไม่มีผลิต ทั้งห้อง", which
    // deliberately cascades. Here the room's floor is out of use but the
    // machines in it are still to be inspected.
    $this->actingAs($this->staff);

    $this->postJson(
        route('inspection.area.bulk-no-production-remaining', [
            'session' => $this->session->id,
            'location' => $this->room->id,
        ]),
        ['targets_query' => "loc:{$this->room->id}"]
    )->assertStatus(200);

    // The area row was recorded - without this the assertion below would hold
    // simply because the endpoint wrote nothing at all, which is the very bug
    // this file exists to close.
    expect(InspectionLog::where('session_id', $this->session->id)
        ->whereNull('machine_id')->count())->toBe(1);

    expect(InspectionLog::where('session_id', $this->session->id)
        ->whereNotNull('machine_id')->count())->toBe(0);
});

test('a room area that already has a log is not overwritten', function () {
    InspectionLog::create([
        'session_id' => $this->session->id,
        'location_id' => $this->room->id,
        'machine_id' => null,
        'checkpoint_id' => $this->areaCp->id,
        'result' => 'pass',
        'inspected_at' => now(),
    ]);

    $this->actingAs($this->staff);

    // Machine A rides along untouched, so a pass here proves the endpoint ran
    // and skipped the area deliberately, rather than skipping everything.
    $this->postJson(
        route('inspection.area.bulk-no-production-remaining', [
            'session' => $this->session->id,
            'location' => $this->room->id,
        ]),
        ['targets_query' => "loc:{$this->room->id},machine:{$this->machineA->id}"]
    )->assertStatus(200);

    expect(InspectionLog::where('session_id', $this->session->id)
        ->whereNull('machine_id')->first()->result)->toBe('pass')
        ->and(InspectionLog::where('session_id', $this->session->id)
            ->where('machine_id', $this->machineA->id)->first()->result)->toBe('no_production');
});

// ---------------------------------------------------------------------------
// Fault 1: no way back from "งดใช้งานทั้งหมด"
// ---------------------------------------------------------------------------

test('clearing a room marked งดใช้งานทั้งหมด makes it inspectable again', function () {
    markWholeRoomIdle($this->session, $this->room, $this->areaCp, [$this->machineA, $this->machineB], $this->machineCp);

    expect(InspectionLog::where('session_id', $this->session->id)->count())->toBe(3);

    $this->actingAs($this->staff);

    $response = $this->postJson(route('inspection.area.clear-no-production', [
        'session' => $this->session->id,
        'location' => $this->room->id,
    ]));

    $response->assertStatus(200);

    // No log at all for the room: the dashboard reads "not inspected" as the
    // absence of a log, which is what puts the checkboxes back.
    expect(InspectionLog::where('session_id', $this->session->id)
        ->where('location_id', $this->room->id)->count())->toBe(0);
});

test('clearing a room leaves inspected work alone and removes only the idle marks', function () {
    // Machine A was really inspected and failed; the rest of the room was
    // closed out as idle. Clearing must not erase the failure.
    InspectionLog::create([
        'session_id' => $this->session->id,
        'location_id' => $this->room->id,
        'machine_id' => $this->machineA->id,
        'checkpoint_id' => $this->machineCp->id,
        'result' => 'fail',
        'correction_action' => 'ล้างใหม่',
        'inspected_at' => now(),
    ]);
    InspectionLog::create([
        'session_id' => $this->session->id,
        'location_id' => $this->room->id,
        'machine_id' => $this->machineB->id,
        'checkpoint_id' => $this->machineCp->id,
        'result' => 'no_production',
        'inspected_at' => now(),
    ]);

    $this->actingAs($this->staff);

    $this->postJson(route('inspection.area.clear-no-production', [
        'session' => $this->session->id,
        'location' => $this->room->id,
    ]))->assertStatus(200);

    $remaining = InspectionLog::where('session_id', $this->session->id)->get();

    expect($remaining)->toHaveCount(1)
        ->and($remaining->first()->result)->toBe('fail')
        ->and($remaining->first()->machine_id)->toBe($this->machineA->id);
});

test('a room the supervisor has already reviewed cannot be cleared', function () {
    markWholeRoomIdle($this->session, $this->room, $this->areaCp, [$this->machineA, $this->machineB], $this->machineCp);

    InspectionLog::where('session_id', $this->session->id)
        ->whereNull('machine_id')
        ->update([
            'verification_status' => 'verified',
            'verifier_id' => $this->supervisor->id,
            'verified_at' => now(),
        ]);

    $this->actingAs($this->staff);

    $this->postJson(route('inspection.area.clear-no-production', [
        'session' => $this->session->id,
        'location' => $this->room->id,
    ]))->assertStatus(400);

    expect(InspectionLog::where('session_id', $this->session->id)->count())->toBe(3);
});

test('a locked session cannot be cleared', function () {
    markWholeRoomIdle($this->session, $this->room, $this->areaCp, [$this->machineA, $this->machineB], $this->machineCp);
    $this->session->update(['is_locked' => true]);

    $this->actingAs($this->staff);

    $this->postJson(route('inspection.area.clear-no-production', [
        'session' => $this->session->id,
        'location' => $this->room->id,
    ]))->assertStatus(400);

    expect(InspectionLog::where('session_id', $this->session->id)->count())->toBe(3);
});

test('clearing is refused in reclean-fix mode', function () {
    markWholeRoomIdle($this->session, $this->room, $this->areaCp, [$this->machineA, $this->machineB], $this->machineCp);

    $this->session->update(['status' => 'completed']);
    InspectionLog::create([
        'session_id' => $this->session->id,
        'location_id' => $this->room->id,
        'machine_id' => null,
        'checkpoint_id' => $this->areaCp->id,
        'result' => 'fail',
        'correction_action' => 'ล้างใหม่',
        'verification_status' => 'reclean',
        'inspected_at' => now(),
    ]);

    $this->actingAs($this->staff);

    $this->postJson(route('inspection.area.clear-no-production', [
        'session' => $this->session->id,
        'location' => $this->room->id,
    ]))->assertStatus(400);

    expect(InspectionLog::where('session_id', $this->session->id)
        ->where('result', 'no_production')->count())->toBe(3);
});

test('someone with no claim on the round cannot clear it', function () {
    markWholeRoomIdle($this->session, $this->room, $this->areaCp, [$this->machineA, $this->machineB], $this->machineCp);

    $this->actingAs($this->outsider);

    $this->postJson(route('inspection.area.clear-no-production', [
        'session' => $this->session->id,
        'location' => $this->room->id,
    ]))->assertStatus(403);

    expect(InspectionLog::where('session_id', $this->session->id)->count())->toBe(3);
});

test('clearing one room does not disturb another room marked idle', function () {
    markWholeRoomIdle($this->session, $this->room, $this->areaCp, [$this->machineA, $this->machineB], $this->machineCp);

    $otherRoom = Location::create(['location_name' => 'ห้องบรรจุน้ำขวด']);
    $otherRoom->checkpoints()->attach($this->areaCp->id);
    InspectionLog::create([
        'session_id' => $this->session->id,
        'location_id' => $otherRoom->id,
        'machine_id' => null,
        'checkpoint_id' => $this->areaCp->id,
        'result' => 'no_production',
        'inspected_at' => now(),
    ]);

    $this->actingAs($this->staff);

    $this->postJson(route('inspection.area.clear-no-production', [
        'session' => $this->session->id,
        'location' => $this->room->id,
    ]))->assertStatus(200);

    expect(InspectionLog::where('session_id', $this->session->id)
        ->where('location_id', $otherRoom->id)->count())->toBe(1);
});

// ---------------------------------------------------------------------------
// The dashboard needs the session id to be able to offer the button at all
// ---------------------------------------------------------------------------

test('the dashboard card feed names the session its rows belong to', function () {
    // The machine dashboard looks up its round by type='machine'; the bulk
    // endpoints above are exercised against an 'area' round. Both exist in
    // this system, so this test needs the one the dashboard actually reads.
    $machineSession = InspectionSession::create([
        'department_id' => $this->deptPd->id,
        'inspection_date' => now()->toDateString(),
        'shift' => 'morning',
        'inspector_id' => $this->staff->id,
        'status' => 'in_progress',
        'type' => 'machine',
        'round' => 1,
    ]);

    markWholeRoomIdle($machineSession, $this->room, $this->areaCp, [$this->machineA, $this->machineB], $this->machineCp);

    $this->actingAs($this->staff);

    $response = $this->getJson(route('inspection.stats', [
        'type' => 'machine',
        'department' => $this->deptPd->id,
    ]) . '?shift=morning');

    $response->assertStatus(200);
    expect($response->json('session_id'))->toBe($machineSession->id);
});

test('the machine dashboard ships the way out of งดใช้งานทั้งหมด', function () {
    // Guards the view half of the fix: the card feed knowing the session id is
    // no use if the page never draws the button or the handler behind it.
    $this->actingAs($this->staff);

    $response = $this->get(route('inspection.dashboard', 'machine'));

    $response->assertStatus(200)
        ->assertSee('clearRoomNoProduction', false)
        ->assertSee('clear-no-production', false)
        ->assertSee('roomAllIdle', false);
});

// ---------------------------------------------------------------------------
// Saying who closed the room out, and when
//
// A round is one per department, shift and day, and the system hands it to
// whoever opens it next - so a room can be marked idle by somebody other than
// the inspector now staring at the dashboard. That is why this reached us as
// "ขึ้นงดผลิตเอง": the card gave no way to tell it was a colleague.
// ---------------------------------------------------------------------------

test('the card feed says who closed a room out as idle, and when', function () {
    $machineSession = InspectionSession::create([
        'department_id' => $this->deptPd->id,
        'inspection_date' => now()->toDateString(),
        'shift' => 'morning',
        'inspector_id' => $this->staff->id,
        'status' => 'in_progress',
        'type' => 'machine',
        'round' => 1,
    ]);

    $markedAt = now()->setTime(15, 31);
    InspectionLog::create([
        'session_id' => $machineSession->id,
        'location_id' => $this->room->id,
        'machine_id' => $this->machineA->id,
        'checkpoint_id' => $this->machineCp->id,
        'recorded_by' => $this->supervisor->id,
        'result' => 'no_production',
        'inspected_at' => $markedAt,
    ]);

    $this->actingAs($this->staff);

    $response = $this->getJson(route('inspection.stats', [
        'type' => 'machine',
        'department' => $this->deptPd->id,
    ]) . '?shift=morning');

    $response->assertStatus(200);

    $card = collect($response->json('locations'))->firstWhere('id', $this->room->id);

    expect($card['no_production_by'])->toBe('QA Supervisor')
        ->and($card['no_production_at'])->toBe($markedAt->format('d/m/Y H:i'));
});

test('a room nobody closed out carries no stamp', function () {
    InspectionSession::create([
        'department_id' => $this->deptPd->id,
        'inspection_date' => now()->toDateString(),
        'shift' => 'morning',
        'inspector_id' => $this->staff->id,
        'status' => 'in_progress',
        'type' => 'machine',
        'round' => 1,
    ]);

    $this->actingAs($this->staff);

    $response = $this->getJson(route('inspection.stats', [
        'type' => 'machine',
        'department' => $this->deptPd->id,
    ]) . '?shift=morning');

    $card = collect($response->json('locations'))->firstWhere('id', $this->room->id);

    expect($card['no_production_by'])->toBeNull()
        ->and($card['no_production_at'])->toBeNull();
});

test('the stamp names whoever overwrote the room, not whoever opened the round', function () {
    // The round belongs to staff. A supervisor presses "ไม่มีผลิต ทั้งห้อง"
    // over work staff had already saved. The overwrite path uses update(),
    // which skips the creating() hook that normally stamps recorded_by - so
    // the row kept staff's name for an action staff did not take.
    InspectionLog::create([
        'session_id' => $this->session->id,
        'location_id' => $this->room->id,
        'machine_id' => $this->machineA->id,
        'checkpoint_id' => $this->machineCp->id,
        'recorded_by' => $this->staff->id,
        'result' => 'pass',
        'inspected_at' => now(),
    ]);

    $this->actingAs($this->supervisor);

    $this->postJson(
        route('inspection.area.bulk-no-production', [
            'session' => $this->session->id,
            'location' => $this->room->id,
        ]),
        ['targets_query' => "loc:{$this->room->id}"]
    )->assertStatus(200);

    $overwritten = InspectionLog::where('session_id', $this->session->id)
        ->where('machine_id', $this->machineA->id)
        ->first();

    expect($overwritten->result)->toBe('no_production')
        ->and($overwritten->recorded_by)->toBe($this->supervisor->id);
});

test('the machine dashboard draws the idle stamp on the card', function () {
    $this->actingAs($this->staff);

    $this->get(route('inspection.dashboard', 'machine'))
        ->assertStatus(200)
        ->assertSee('no_production_by', false)
        ->assertSee('งดใช้งานโดย', false);
});
