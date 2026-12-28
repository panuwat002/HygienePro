<?php

/**
 * The ปัญหาซ้ำซาก report: which checkpoint keeps failing in which department.
 *
 * Two things here are easy to get wrong and expensive when wrong. The page
 * cannot sit behind can:view-reports alone, because that gate needs level >= 5
 * or role = manager and the department head this report exists for is a
 * level-4 supervisor - they would see the badge on a corrective action and get
 * a 403 on its link. And a user with no department must see nothing: the
 * where('department_id', $user->department_id) shape has leaked scope five
 * times in this codebase, and an "empty list means no filter" API would be the
 * sixth.
 */

use App\Models\Checkpoint;
use App\Models\CorrectiveAction;
use App\Models\Department;
use App\Models\User;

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

    $this->qaDept = Department::create([
        'dept_name' => 'QA',
        'dept_code' => 'QA',
        'visibility_type' => 'isolated',
    ]);

    // Passes can:view-reports through isQA() && isSupervisor().
    $this->qaSupervisor = User::factory()->create([
        'department_id' => $this->qaDept->id,
        'role' => 'supervisor',
        'level' => 4,
    ]);

    // The audience for the whole feature, and the user can:view-reports omits.
    $this->departmentHead = User::factory()->create([
        'department_id' => $this->production->id,
        'role' => 'supervisor',
        'level' => 4,
    ]);

    $this->operator = User::factory()->create([
        'department_id' => $this->production->id,
        'role' => 'staff',
        'level' => 3,
    ]);
});

it('lists repeating checkpoints with their department, occasions and points', function () {
    $checkpoint = Checkpoint::factory()->create(['title' => 'พื้นสะอาด ไม่มีน้ำขัง', 'type' => 'area']);
    $room = rdRoom($this->production->id, 'ห้องเจาะมะพร้าว');

    rdFail(rdSession($this->production->id), $checkpoint, ['location_id' => $room->id]);
    rdFail(rdSession($this->production->id), $checkpoint, ['location_id' => $room->id]);

    $this->actingAs($this->qaSupervisor)
        ->get(route('reports.repeat-defects'))
        ->assertOk()
        ->assertSee('พื้นสะอาด ไม่มีน้ำขัง')
        ->assertSee('Production');
});

it('defaults to a 90 day window and honours a days parameter', function () {
    $old = Checkpoint::factory()->create(['title' => 'จุดตรวจเก่า']);
    $room = rdRoom($this->production->id);

    rdFail(rdSession($this->production->id), $old, [
        'location_id' => $room->id,
        'inspected_at' => now()->subDays(60),
    ]);

    $this->actingAs($this->qaSupervisor)
        ->get(route('reports.repeat-defects'))
        ->assertOk()
        ->assertSee('จุดตรวจเก่า');

    $this->actingAs($this->qaSupervisor)
        ->get(route('reports.repeat-defects', ['days' => 30]))
        ->assertOk()
        ->assertDontSee('จุดตรวจเก่า');
});

it('shows a QA supervisor every department', function () {
    $checkpoint = Checkpoint::factory()->create();

    rdFail(rdSession($this->production->id), $checkpoint, ['location_id' => rdRoom($this->production->id, 'ห้องผลิต')->id]);
    rdFail(rdSession($this->packing->id), $checkpoint, ['location_id' => rdRoom($this->packing->id, 'ห้องบรรจุ')->id]);

    $this->actingAs($this->qaSupervisor)
        ->get(route('reports.repeat-defects'))
        ->assertOk()
        ->assertSee('Production')
        ->assertSee('Packing');
});

it('opens to a level 4 department head', function () {
    $this->actingAs($this->departmentHead)
        ->get(route('reports.repeat-defects'))
        ->assertOk();
});

it('shows a level 4 head their own department, its parent and its children', function () {
    $khae = Department::create([
        'dept_name' => 'ห้องแคะ',
        'dept_code' => 'KH',
        'visibility_type' => 'isolated',
        'parent_department_id' => $this->production->id,
    ]);

    $mine = Checkpoint::factory()->create(['title' => 'จุดตรวจของผม']);
    $child = Checkpoint::factory()->create(['title' => 'จุดตรวจห้องแคะ']);
    $theirs = Checkpoint::factory()->create(['title' => 'จุดตรวจแผนกอื่น']);

    rdFail(rdSession($this->production->id), $mine, ['location_id' => rdRoom($this->production->id, 'ห้องผลิต')->id]);
    rdFail(rdSession($khae->id), $child, ['location_id' => rdRoom($khae->id, 'ห้องแคะ')->id]);
    rdFail(rdSession($this->packing->id), $theirs, ['location_id' => rdRoom($this->packing->id, 'ห้องบรรจุ')->id]);

    $this->actingAs($this->departmentHead)
        ->get(route('reports.repeat-defects'))
        ->assertOk()
        ->assertSee('จุดตรวจของผม')
        ->assertSee('จุดตรวจห้องแคะ')
        ->assertDontSee('จุดตรวจแผนกอื่น');
});

it('shows a user with no department nothing at all', function () {
    $unassigned = User::factory()->create([
        'department_id' => null,
        'role' => 'supervisor',
        'level' => 4,
    ]);

    $checkpoint = Checkpoint::factory()->create(['title' => 'จุดตรวจที่ไม่ควรเห็น']);
    rdFail(rdSession($this->production->id), $checkpoint, ['location_id' => rdRoom($this->production->id)->id]);

    $this->actingAs($unassigned)
        ->get(route('reports.repeat-defects'))
        ->assertOk()
        ->assertDontSee('จุดตรวจที่ไม่ควรเห็น');
});

it('is closed to a level 3 user', function () {
    $this->actingAs($this->operator)
        ->get(route('reports.repeat-defects'))
        ->assertForbidden();
});

it('expands a group into its individual occurrences', function () {
    $checkpoint = Checkpoint::factory()->create(['title' => 'เล็บสั้น ตะไบเรียบร้อย', 'type' => 'person']);
    $room = rdRoom($this->production->id, 'ห้องเจาะมะพร้าว');

    rdFail(rdSession($this->production->id), $checkpoint, [
        'location_id' => $room->id,
        'inspected_at' => now()->subDays(12),
        'note' => 'เล็บยาวเกินเกณฑ์',
    ]);
    rdFail(rdSession($this->production->id), $checkpoint, [
        'location_id' => $room->id,
        'inspected_at' => now()->subDays(3),
        'note' => 'ยังไม่ได้ตัดเล็บ',
    ]);

    $this->actingAs($this->qaSupervisor)
        ->get(route('reports.repeat-defects', [
            'checkpoint' => $checkpoint->id,
            'department' => $this->production->id,
        ]))
        ->assertOk()
        ->assertSee('เล็บยาวเกินเกณฑ์')
        ->assertSee('ยังไม่ได้ตัดเล็บ');
});

it('shows what was tried last time on each occurrence', function () {
    $checkpoint = Checkpoint::factory()->create(['title' => 'พื้นสะอาด']);
    $room = rdRoom($this->production->id);

    $log = rdFail(rdSession($this->production->id), $checkpoint, ['location_id' => $room->id]);

    CorrectiveAction::create([
        'inspection_log_id' => $log->id,
        'status' => 'closed',
        'escalated_by' => $this->qaSupervisor->id,
        'root_cause' => 'ท่อน้ำรั่วที่ข้อต่อ',
        'action_taken' => 'เปลี่ยนข้อต่อใหม่',
        'preventive_action' => 'ตรวจข้อต่อทุกสัปดาห์',
    ]);

    $this->actingAs($this->qaSupervisor)
        ->get(route('reports.repeat-defects', [
            'checkpoint' => $checkpoint->id,
            'department' => $this->production->id,
        ]))
        ->assertOk()
        ->assertSee('ท่อน้ำรั่วที่ข้อต่อ')
        ->assertSee('เปลี่ยนข้อต่อใหม่')
        ->assertSee('ตรวจข้อต่อทุกสัปดาห์');
});

it('is reachable from the reports index', function () {
    $this->actingAs($this->qaSupervisor)
        ->get(route('reports.index'))
        ->assertOk()
        ->assertSee(route('reports.repeat-defects'));
});
