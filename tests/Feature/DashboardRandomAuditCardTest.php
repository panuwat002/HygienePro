<?php

use App\Models\Department;
use App\Models\RandomAudit;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * The dashboard card used to send the supervisor to the generic inspection
 * pages, so nothing tied the round to the audit. Its personnel button now goes
 * through audits.start like the weekly schedule page does.
 */
beforeEach(function () {
    Cache::flush();

    $this->dept = Department::factory()->create();
    $this->qa = Department::create([
        'dept_name' => 'Quality Assurance', 'dept_code' => 'QA', 'visibility_type' => 'global',
    ]);

    $this->supervisor = User::create([
        'name' => 'QA Supervisor', 'email' => 'sup@example.com', 'password' => bcrypt('x'),
        'role' => 'supervisor', 'level' => 4, 'department_id' => $this->qa->id,
    ]);

    $this->audit = RandomAudit::factory()->create([
        'department_id' => $this->dept->id,
        'audit_date' => '2026-12-08',
        'shift' => 'morning',
        'status' => RandomAudit::PENDING,
    ]);
});

afterEach(fn () => Carbon::setTestNow());

it('posts the personnel button to the audit start route', function () {
    Carbon::setTestNow('2026-12-08 09:00:00');

    $this->actingAs($this->supervisor)->get('/dashboard')
        ->assertSee(route('audits.start', $this->audit), false);
});

it('tells the supervisor the round will use whoever is on duty once the drawn shift has gone by', function () {
    Carbon::setTestNow('2026-12-08 14:00:00');

    $this->actingAs($this->supervisor)->get('/dashboard')->assertSee('ตรวจคนที่ปฏิบัติงานอยู่ขณะนี้ได้');
});

it('says nothing about crossing shifts while the drawn shift is still the clock window', function () {
    Carbon::setTestNow('2026-12-08 09:00:00');

    $this->actingAs($this->supervisor)->get('/dashboard')->assertSee(route('audits.start', $this->audit), false)
        ->assertDontSee('ตรวจคนที่ปฏิบัติงานอยู่ขณะนี้ได้');
});

// Final review: the card keyed on the calendar date, so between 00:00 and 06:00
// it showed tomorrow's audit and hid the one still startable (design 9.2.5).
it('shows the previous business day\'s audit in the small hours, not the next calendar day\'s', function () {
    $this->audit->update(['audit_date' => '2026-12-08']);
    $this->audit->department->update(['dept_name' => 'แผนกเมื่อวาน']);
    $tomorrow = Department::factory()->create(['dept_name' => 'แผนกพรุ่งนี้']);
    RandomAudit::factory()->create([
        'department_id' => $tomorrow->id, 'audit_date' => '2026-12-09',
        'shift' => 'morning', 'status' => RandomAudit::PENDING,
    ]);

    Carbon::setTestNow('2026-12-09 02:00:00');

    $this->actingAs($this->supervisor)->get('/dashboard')
        ->assertSee('แผนกเมื่อวาน')
        ->assertDontSee('แผนกพรุ่งนี้');
});

// R13: a button that answers 403 is worse than no button.
it('does not offer the personnel button to a department head who cannot open the round', function () {
    Carbon::setTestNow('2026-12-08 09:00:00');
    $head = User::create([
        'name' => 'PD Head', 'email' => 'pd@example.com', 'password' => bcrypt('x'),
        'role' => 'supervisor', 'level' => 4, 'department_id' => $this->dept->id,
    ]);

    $this->actingAs($head)->get('/dashboard')
        ->assertSee($this->audit->department->dept_name)
        ->assertDontSee(route('audits.start', $this->audit), false);

    // ...and the route really would have refused them.
    $this->actingAs($head)->post(route('audits.start', $this->audit))->assertForbidden();
});

// The card, the weekly page and the 07:30 email must agree: a parent
// department's head is shown its sub-departments' audits.
it('shows a parent department\'s head the audits drawn on its sub-departments', function () {
    Carbon::setTestNow('2026-12-08 09:00:00');
    // The factory default is global visibility, which would see everything.
    $this->dept->update(['visibility_type' => 'isolated']);
    $sub = Department::factory()->create(['dept_name' => 'ห้องแคะ', 'parent_department_id' => $this->dept->id]);
    $other = Department::factory()->create(['dept_name' => 'คลังสินค้าทดสอบ']);
    RandomAudit::factory()->create(['department_id' => $sub->id, 'audit_date' => '2026-12-08', 'shift' => 'morning', 'status' => RandomAudit::PENDING]);
    RandomAudit::factory()->create(['department_id' => $other->id, 'audit_date' => '2026-12-08', 'shift' => 'morning', 'status' => RandomAudit::PENDING]);
    $head = User::create([
        'name' => 'PD Head', 'email' => 'pd@example.com', 'password' => bcrypt('x'),
        'role' => 'supervisor', 'level' => 4, 'department_id' => $this->dept->id,
    ]);

    $this->actingAs($head)->get('/dashboard')
        ->assertSee('ห้องแคะ')
        ->assertDontSee('คลังสินค้าทดสอบ');
});

it('shows a departmentless level-4 user nothing rather than every top-level department', function () {
    Carbon::setTestNow('2026-12-08 09:00:00');
    $this->audit->department->update(['dept_name' => 'แผนกที่ต้องไม่โผล่']);
    $homeless = User::create([
        'name' => 'No Dept', 'email' => 'nodept@example.com', 'password' => bcrypt('x'),
        'role' => 'supervisor', 'level' => 4, 'department_id' => null,
    ]);

    $this->actingAs($homeless)->get('/dashboard')->assertDontSee('แผนกที่ต้องไม่โผล่');
});
