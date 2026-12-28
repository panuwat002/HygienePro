<?php

/**
 * "ซ้ำครั้งที่ N" on หน้าติดตามการแก้ไข.
 *
 * The department head is already looking at this page when they decide what to
 * do about a finding. Telling them there that the same checkpoint has failed in
 * their department three times before is the whole feature - everything else is
 * a report somebody has to remember to open.
 *
 * Two constraints the badge has to respect. It must not appear for an operator
 * who only sees their own assigned finding, because the count aggregates
 * failures they cannot open. And it must cost a fixed number of queries: the
 * corrective action list is unpaginated, and three N+1 loops have already had
 * to be taken off the verification page.
 */

use App\Models\Checkpoint;
use App\Models\CorrectiveAction;
use App\Models\Department;
use App\Models\User;
use Illuminate\Support\Facades\DB;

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

    $this->qaSupervisor = User::factory()->create([
        'department_id' => $this->qaDept->id,
        'role' => 'supervisor',
        'level' => 4,
    ]);
});

it('shows no badge when the checkpoint has failed once', function () {
    $checkpoint = Checkpoint::factory()->create(['title' => 'พื้นสะอาด']);
    $log = rdFail(rdSession($this->production->id), $checkpoint, [
        'location_id' => rdRoom($this->production->id)->id,
    ]);

    CorrectiveAction::create([
        'inspection_log_id' => $log->id,
        'status' => 'open',
        'escalated_by' => $this->qaSupervisor->id,
    ]);

    $this->actingAs($this->qaSupervisor)
        ->get(route('corrective.index'))
        ->assertOk()
        ->assertDontSee('ซ้ำครั้งที่');
});

it('shows the repeat count from the second occurrence onward', function () {
    $checkpoint = Checkpoint::factory()->create(['title' => 'พื้นสะอาด']);
    $room = rdRoom($this->production->id);

    rdFail(rdSession($this->production->id), $checkpoint, [
        'location_id' => $room->id,
        'inspected_at' => now()->subDays(20),
    ]);

    $second = rdFail(rdSession($this->production->id), $checkpoint, [
        'location_id' => $room->id,
        'inspected_at' => now()->subDays(2),
    ]);

    CorrectiveAction::create([
        'inspection_log_id' => $second->id,
        'status' => 'open',
        'escalated_by' => $this->qaSupervisor->id,
    ]);

    $this->actingAs($this->qaSupervisor)
        ->get(route('corrective.index'))
        ->assertOk()
        ->assertSee('ซ้ำครั้งที่ 2');
});

it('counts only failures in the same owning department', function () {
    $checkpoint = Checkpoint::factory()->create(['title' => 'พื้นสะอาด']);

    rdFail(rdSession($this->packing->id), $checkpoint, [
        'location_id' => rdRoom($this->packing->id, 'ห้องบรรจุ')->id,
        'inspected_at' => now()->subDays(20),
    ]);

    $mine = rdFail(rdSession($this->production->id), $checkpoint, [
        'location_id' => rdRoom($this->production->id, 'ห้องผลิต')->id,
        'inspected_at' => now()->subDays(2),
    ]);

    CorrectiveAction::create([
        'inspection_log_id' => $mine->id,
        'status' => 'open',
        'escalated_by' => $this->qaSupervisor->id,
    ]);

    $this->actingAs($this->qaSupervisor)
        ->get(route('corrective.index'))
        ->assertOk()
        ->assertDontSee('ซ้ำครั้งที่');
});

it('shows no badge to an operator who only sees their own finding', function () {
    $operator = User::factory()->create([
        'department_id' => $this->production->id,
        'role' => 'staff',
        'level' => 3,
    ]);

    $checkpoint = Checkpoint::factory()->create(['title' => 'พื้นสะอาด']);
    $room = rdRoom($this->production->id);

    rdFail(rdSession($this->production->id), $checkpoint, [
        'location_id' => $room->id,
        'inspected_at' => now()->subDays(20),
    ]);

    $second = rdFail(rdSession($this->production->id), $checkpoint, [
        'location_id' => $room->id,
        'inspected_at' => now()->subDays(2),
    ]);

    CorrectiveAction::create([
        'inspection_log_id' => $second->id,
        'status' => 'assigned',
        'escalated_by' => $this->qaSupervisor->id,
        'assigned_to' => $operator->id,
    ]);

    $this->actingAs($operator)
        ->get(route('corrective.index'))
        ->assertOk()
        ->assertDontSee('ซ้ำครั้งที่');
});

it('resolves every badge without a query per card', function () {
    $room = rdRoom($this->production->id);

    // Ten findings, each a repeat, each its own checkpoint - the shape that
    // turns a per-card lookup into ten queries.
    foreach (range(1, 10) as $n) {
        $checkpoint = Checkpoint::factory()->create(['title' => "จุดตรวจ {$n}"]);

        rdFail(rdSession($this->production->id), $checkpoint, [
            'location_id' => $room->id,
            'inspected_at' => now()->subDays(20),
        ]);

        $second = rdFail(rdSession($this->production->id), $checkpoint, [
            'location_id' => $room->id,
            'inspected_at' => now()->subDays(2),
        ]);

        CorrectiveAction::create([
            'inspection_log_id' => $second->id,
            'status' => 'open',
            'escalated_by' => $this->qaSupervisor->id,
        ]);
    }

    // direct_loc is RepeatDefects' own join alias, so counting queries that
    // mention it counts exactly the counting queries and nothing else.
    $counting = 0;
    DB::listen(function ($query) use (&$counting) {
        if (str_contains($query->sql, 'direct_loc')) {
            $counting++;
        }
    });

    $this->actingAs($this->qaSupervisor)
        ->get(route('corrective.index'))
        ->assertOk()
        ->assertSee('ซ้ำครั้งที่ 2');

    expect($counting)->toBeLessThanOrEqual(2);
});
