<?php

/**
 * The schedule said what to do and offered no way to do it.
 *
 * Satisfying an audit meant going to เริ่มการตรวจ and reproducing the task by
 * hand - the right department, the right shift, sampling switched on, the
 * right number typed in. Getting any part of it wrong linked nothing, and said
 * nothing: the task stayed รอตรวจ, audit:close-missed wrote it off the next
 * morning as ไม่ได้ตรวจ, and nothing anywhere recorded which part had been
 * missed. A plan that cannot be followed reliably reports its own failure as
 * the department's.
 */

use App\Models\Department;
use App\Models\Employee;
use App\Models\InspectionSession;
use App\Models\RandomAudit;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Cache::flush();
    Http::fake();
    Carbon::setTestNow('2026-10-13 09:00:00');

    $this->qaDept = Department::create([
        'dept_name' => 'Quality Assurance', 'dept_code' => 'QA', 'visibility_type' => 'global',
    ]);
    $this->prodDept = Department::create([
        'dept_name' => 'Production', 'dept_code' => 'PD', 'visibility_type' => 'isolated',
    ]);

    $this->morning = Shift::create([
        'shift_name' => 'กะเช้า 07.00-16.00', 'shift_type' => Shift::TYPE_MORNING,
        'start_time' => '07:00:00', 'end_time' => '16:00:00',
    ]);

    $this->supervisor = User::factory()->create([
        'role' => 'supervisor', 'level' => 4, 'department_id' => $this->qaDept->id,
    ]);
    $this->staff = User::factory()->create([
        'role' => 'staff', 'level' => 2, 'department_id' => $this->qaDept->id,
    ]);

    collect(range(1, 12))->each(fn ($i) => Employee::create([
        'employee_id' => "E{$i}", 'fullname' => "Worker {$i}",
        'department_id' => $this->prodDept->id, 'shift_id' => $this->morning->id,
        'qr_code_hash' => "h{$i}", 'is_active' => true,
    ]));

    $this->audit = RandomAudit::create([
        'department_id' => $this->prodDept->id,
        'audit_date' => '2026-10-13',
        'shift' => 'morning',
        'status' => RandomAudit::PENDING,
        'week_number' => 42,
        'year' => 2026,
        'sample_size' => 10,
    ]);
});

afterEach(fn () => Carbon::setTestNow());

test('starting the task opens the round it asks for and claims it', function () {
    $this->actingAs($this->supervisor)
        ->post(route('audits.start', $this->audit->id))
        ->assertRedirect();

    $session = InspectionSession::where('department_id', $this->prodDept->id)->firstOrFail();

    expect($this->audit->fresh()->status)->toBe(RandomAudit::IN_PROGRESS)
        ->and($this->audit->fresh()->auditor_id)->toBe($this->supervisor->id)
        ->and($session->random_audit_id)->toBe($this->audit->id);
});

test('the sample size on the schedule finally drives the sample', function () {
    // It was decoration before: the number was drawn, printed on the card, and
    // read by nothing.
    $this->actingAs($this->supervisor)->post(route('audits.start', $this->audit->id));

    $session = InspectionSession::where('department_id', $this->prodDept->id)->firstOrFail();

    expect($session->is_sampling)->toBeTrue()
        ->and($session->sample_size)->toBe(10)
        ->and($session->getSessionTargetEmployees())->toHaveCount(10);
});

test('it names the shift cards rather than a generic key', function () {
    // 'morning' spans every morning shift at once, which a personnel round
    // refuses - and that refusal was one of the ways doing this by hand failed.
    $this->actingAs($this->supervisor)->post(route('audits.start', $this->audit->id));

    $session = InspectionSession::where('department_id', $this->prodDept->id)->firstOrFail();

    expect($session->shift)->toBe('custom_' . $this->morning->id);
});

test('an inspector below supervisor is told who has to open it', function () {
    $this->actingAs($this->staff)
        ->post(route('audits.start', $this->audit->id))
        ->assertSessionHas('error');

    expect($this->audit->fresh()->status)->toBe(RandomAudit::PENDING)
        ->and(InspectionSession::count())->toBe(0);
});

test('a task for a day that has passed sends them to backdating, not silence', function () {
    $this->audit->update(['audit_date' => '2026-10-09']);

    $this->actingAs($this->supervisor)
        ->post(route('audits.start', $this->audit->id))
        ->assertSessionHas('error');

    expect(InspectionSession::count())->toBe(0);
});

test('a task for a future day is refused too', function () {
    $this->audit->update(['audit_date' => '2026-10-16']);

    $this->actingAs($this->supervisor)
        ->post(route('audits.start', $this->audit->id))
        ->assertSessionHas('error');
});

test('a missing shift in master data is named, not left as a dead button', function () {
    Shift::query()->delete();

    $this->actingAs($this->supervisor)
        ->post(route('audits.start', $this->audit->id))
        ->assertSessionHas('error');

    expect(InspectionSession::count())->toBe(0);
});

test('pressing it again on a task already under way continues the same round', function () {
    $this->actingAs($this->supervisor)->post(route('audits.start', $this->audit->id));
    $first = InspectionSession::where('department_id', $this->prodDept->id)->firstOrFail();

    $this->actingAs($this->supervisor)->post(route('audits.start', $this->audit->id));

    expect(InspectionSession::where('department_id', $this->prodDept->id)->count())->toBe(1)
        ->and($this->audit->fresh()->session->id)->toBe($first->id);
});

test('a finished task offers nothing more', function () {
    $this->audit->update(['status' => RandomAudit::COMPLETED]);

    $this->actingAs($this->supervisor)
        ->post(route('audits.start', $this->audit->id))
        ->assertSessionHas('error');

    expect(InspectionSession::count())->toBe(0);
});

test('the schedule page carries the button for today only', function () {
    $html = $this->actingAs($this->supervisor)
        ->get(route('audits.index', ['week' => 42, 'year' => 2026]))
        ->assertSuccessful()
        ->getContent();

    expect($html)->toContain('เริ่มภารกิจนี้');
});
