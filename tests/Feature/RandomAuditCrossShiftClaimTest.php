<?php

use App\Models\Department;
use App\Models\RandomAudit;
use App\Models\Shift;
use App\Models\User;
use App\Services\InspectionService;
use Illuminate\Support\Carbon;

/**
 * A random audit drawn for one shift can be answered at any time of day, but
 * only by a round the supervisor opened deliberately as a sampling round on a
 * shift that is on duty right now. A department's own routine round must not
 * be able to close the audit that exists to cross-check it.
 */
beforeEach(function () {
    Carbon::setTestNow('2026-12-08 14:00:00');

    $this->dept = Department::factory()->create();
    $this->qa = Department::create([
        'dept_name' => 'Quality Assurance', 'dept_code' => 'QA', 'visibility_type' => 'global',
    ]);

    $this->supervisor = User::create([
        'name' => 'QA Supervisor', 'email' => 'sup@example.com', 'password' => bcrypt('x'),
        'role' => 'supervisor', 'level' => 4, 'department_id' => $this->qa->id,
    ]);

    $this->morning = Shift::create([
        'shift_name' => 'กะเช้า 06.00-15.00', 'shift_type' => Shift::TYPE_MORNING,
        'start_time' => '06:00:00', 'end_time' => '15:00:00',
    ]);
    $this->afternoon = Shift::create([
        'shift_name' => 'กะบ่าย 12.30-21.30', 'shift_type' => Shift::TYPE_AFTERNOON,
        'start_time' => '12:30:00', 'end_time' => '21:30:00',
    ]);

    $this->audit = RandomAudit::factory()->create([
        'department_id' => $this->dept->id,
        'audit_date' => '2026-12-08',
        'shift' => 'morning',
        'status' => RandomAudit::PENDING,
    ]);

    $this->service = app(InspectionService::class);
});

afterEach(fn () => Carbon::setTestNow());

it('is claimed by a sampling round opened on the shift that is on duty', function () {
    $session = $this->service->startSession($this->supervisor, $this->dept->id, 'area', false, 'custom_' . $this->afternoon->id, true, null);

    expect($this->audit->refresh()->status)->toBe(RandomAudit::IN_PROGRESS)
        ->and($session->refresh()->random_audit_id)->toBe($this->audit->id);
});

// Review Focus #3
it('is not claimed by an ordinary round of the department that happens to be running', function () {
    $session = $this->service->startSession($this->supervisor, $this->dept->id, 'area', false, 'custom_' . $this->afternoon->id, false, null);

    expect($this->audit->refresh()->status)->toBe(RandomAudit::PENDING)
        ->and($session->refresh()->random_audit_id)->toBeNull();
});

it('is still claimed by an ordinary round of the drawn shift itself', function () {
    $session = $this->service->startSession($this->supervisor, $this->dept->id, 'area', false, 'custom_' . $this->morning->id, false, null);

    expect($session->refresh()->random_audit_id)->toBe($this->audit->id);
});

// Review Focus #4
it('does not let a backdated round claim through the cross-shift path', function () {
    $old = RandomAudit::factory()->create([
        'department_id' => $this->dept->id, 'audit_date' => '2026-12-02',
        'shift' => 'morning', 'status' => RandomAudit::MISSED,
    ]);

    $session = $this->service->startSession(
        $this->supervisor, $this->dept->id, 'area', false, 'custom_' . $this->afternoon->id, true, null,
        '2026-12-02', 'ได้รับตารางกะจากฝ่ายผลิตล่าช้า'
    );

    expect($old->refresh()->status)->toBe(RandomAudit::MISSED)
        ->and($session->refresh()->random_audit_id)->toBeNull();
});

// The fixture above is a single-card round, a shape start() never produces
// (it opens on every on-duty card). What matters is the clock: the window the
// round ran in is recorded, even when the drawn shift's card is on duty too.
it('records the window it ran in, which is the drawn shift only when the clock agrees', function () {
    Carbon::setTestNow('2026-12-08 09:00:00');

    $this->service->startSession($this->supervisor, $this->dept->id, 'area', false, 'custom_' . $this->morning->id, false, null);

    expect($this->audit->refresh()->actual_shift)->toBe('morning');
});

it('records the afternoon window for a morning-card round run at 14:00', function () {
    $this->service->startSession($this->supervisor, $this->dept->id, 'area', false, 'custom_' . $this->morning->id, false, null);

    expect($this->audit->refresh()->actual_shift)->toBe('afternoon');
});

it('records the drawn shift for a backdated round, where "now" means nothing', function () {
    $old = RandomAudit::factory()->create([
        'department_id' => $this->dept->id, 'audit_date' => '2026-12-02',
        'shift' => 'morning', 'status' => RandomAudit::MISSED,
    ]);

    $this->service->startSession(
        $this->supervisor, $this->dept->id, 'area', false, 'custom_' . $this->morning->id, true, null,
        '2026-12-02', 'ได้รับตารางกะจากฝ่ายผลิตล่าช้า'
    );

    expect($old->refresh()->actual_shift)->toBe('morning');
});

it('records the clock window when the round crosses shifts', function () {
    $this->service->startSession($this->supervisor, $this->dept->id, 'area', false, 'custom_' . $this->afternoon->id, true, null);

    expect($this->audit->refresh()->actual_shift)->toBe('afternoon');
});

it('does not auto-close a cross-shift round the moment it opens', function () {
    $session = $this->service->startSession($this->supervisor, $this->dept->id, 'area', false, 'custom_' . $this->afternoon->id, true, null);

    expect($this->service->isStale($session))->toBeFalse();
});
