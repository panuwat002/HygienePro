<?php

/**
 * A random audit scheduled for today could not be started.
 *
 * "ตารางสุ่มตรวจเป็นวันนี้ พอกดแล้วไม่มีขึ้นให้ตรวจเลยค่ะ" - the task was on
 * the schedule, and starting it answered "ไม่มีพนักงานที่เหลือให้สุ่มตรวจใน
 * กะนี้".
 *
 * Starting one subtracted everyone inspected anywhere in the plant that day
 * and refused if nothing was left. Nothing was ever left: the shift's routine
 * round inspects the whole shift, so from the moment it finished, every audit
 * scheduled for that day was refused - by the same system that had scheduled
 * it - and audit:close-missed recorded it the next morning as not done.
 *
 * An audit re-checks work that has already been checked. That is the only
 * thing it can be.
 */

use App\Models\Department;
use App\Models\Employee;
use App\Models\InspectionLog;
use App\Models\InspectionSession;
use App\Models\Checkpoint;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Cache::flush();
    Http::fake();
    Carbon::setTestNow('2026-10-12 14:03:00');

    $this->dept = Department::create([
        'dept_name' => 'Production', 'dept_code' => 'PD', 'visibility_type' => 'isolated',
    ]);
    $this->otherDept = Department::create([
        'dept_name' => 'Quality Assurance', 'dept_code' => 'QA', 'visibility_type' => 'global',
    ]);

    $this->shift = Shift::create([
        'shift_name' => 'morning', 'start_time' => '07:00:00', 'end_time' => '16:00:00',
    ]);

    $this->checkpoint = Checkpoint::create([
        'title' => 'ล้างมือ', 'is_active' => true, 'type' => 'person',
    ]);

    // Only QA may inspect, and QA's department carries global visibility, so
    // the inspector sits in QA and walks Production's round.
    $this->qa = User::factory()->create([
        'role' => 'supervisor', 'level' => 4, 'department_id' => $this->otherDept->id,
    ]);

    $this->staff = collect(range(1, 4))->map(fn ($i) => Employee::create([
        'employee_id' => "E{$i}", 'fullname' => "Worker {$i}",
        'department_id' => $this->dept->id, 'shift_id' => $this->shift->id,
        'qr_code_hash' => "h{$i}", 'is_active' => true,
    ]));
});

afterEach(fn () => Carbon::setTestNow());

function morningRoundCovering($ctx, $employees): InspectionSession
{
    $session = InspectionSession::create([
        'inspector_id' => $ctx->qa->id, 'department_id' => $ctx->dept->id,
        'type' => 'personnel', 'inspection_date' => '2026-10-12',
        'shift' => 'morning', 'round' => 1, 'status' => 'completed',
    ]);

    $session->forceFill(['created_at' => '2026-10-12 08:00:00'])->save();

    foreach ($employees as $employee) {
        InspectionLog::create([
            'session_id' => $session->id, 'checkpoint_id' => $ctx->checkpoint->id,
            'employee_id' => $employee->id, 'result' => 'pass',
            'inspected_at' => '2026-10-12 08:30:00',
        ])->forceFill(['created_at' => '2026-10-12 08:30:00'])->save();
    }

    return $session;
}

function startAudit($ctx)
{
    return $ctx->actingAs($ctx->qa)->post(route('inspection.start', ['type' => 'personnel']), [
        'department_id' => $ctx->dept->id,
        'shift' => 'morning',
        'round' => 2,
        'is_sampling' => 1,
        'sample_size' => 2,
    ]);
}

test('an audit can start after the routine round has covered everyone', function () {
    morningRoundCovering($this, $this->staff);

    startAudit($this)->assertSessionMissing('error');

    expect(InspectionSession::where('is_sampling', true)->count())->toBe(1);
});

test('its sample is drawn from the whole shift, not from who is left over', function () {
    morningRoundCovering($this, $this->staff);
    startAudit($this);

    $audit = InspectionSession::where('is_sampling', true)->firstOrFail();

    expect($audit->getTargetEmployees())->toHaveCount(4)
        ->and($audit->getSessionTargetEmployees())->toHaveCount(2);
});

test('it is refused only when the shift has nobody on it', function () {
    Employee::where('department_id', $this->dept->id)->update(['is_active' => false]);

    startAudit($this)->assertSessionHas('error');

    expect(InspectionSession::where('is_sampling', true)->count())->toBe(0);
});

test('a routine second round still only shows who the first one missed', function () {
    // The exclusion is right for routine work and stays there: round 2 is for
    // whoever round 1 did not reach.
    morningRoundCovering($this, $this->staff->take(3));

    $round2 = InspectionSession::create([
        'inspector_id' => $this->qa->id, 'department_id' => $this->dept->id,
        'type' => 'personnel', 'inspection_date' => '2026-10-12',
        'shift' => 'morning', 'round' => 2, 'status' => 'in_progress',
        'is_sampling' => false,
    ]);

    $html = $this->actingAs($this->qa)
        ->get(route('inspection.browse', $round2->id))
        ->assertSuccessful()
        ->getContent();

    expect($html)->toContain('Worker 4')
        ->and($html)->not->toContain('Worker 1');
});

test('a round in another department does not empty this one', function () {
    // The exclusion used to be unscoped, so somebody inspected in QA's round
    // this morning disappeared from Production's roster.
    $otherSession = InspectionSession::create([
        'inspector_id' => $this->qa->id, 'department_id' => $this->otherDept->id,
        'type' => 'personnel', 'inspection_date' => '2026-10-12',
        'shift' => 'morning', 'round' => 1, 'status' => 'completed',
    ]);
    $otherSession->forceFill(['created_at' => '2026-10-12 08:00:00'])->save();

    foreach ($this->staff as $employee) {
        InspectionLog::create([
            'session_id' => $otherSession->id, 'checkpoint_id' => $this->checkpoint->id,
            'employee_id' => $employee->id, 'result' => 'pass',
            'inspected_at' => '2026-10-12 08:30:00',
        ])->forceFill(['created_at' => '2026-10-12 08:30:00'])->save();
    }

    $round2 = InspectionSession::create([
        'inspector_id' => $this->qa->id, 'department_id' => $this->dept->id,
        'type' => 'personnel', 'inspection_date' => '2026-10-12',
        'shift' => 'morning', 'round' => 2, 'status' => 'in_progress',
        'is_sampling' => false,
    ]);

    $html = $this->actingAs($this->qa)
        ->get(route('inspection.browse', $round2->id))
        ->assertSuccessful()
        ->getContent();

    expect($html)->toContain('Worker 1');
});
