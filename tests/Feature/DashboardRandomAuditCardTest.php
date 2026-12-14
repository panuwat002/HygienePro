<?php

use App\Models\Department;
use App\Models\RandomAudit;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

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

    // The date cast writes '2026-12-08 00:00:00' on sqlite, which the
    // controller's `where audit_date = '2026-12-08'` never matches (a MySQL
    // date column truncates it). Store the bare date the way production does.
    DB::table('random_audits')->where('id', $this->audit->id)->update(['audit_date' => '2026-12-08']);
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

    $this->actingAs($this->supervisor)->get('/dashboard')->assertDontSee('ตรวจคนที่ปฏิบัติงานอยู่ขณะนี้ได้');
});
