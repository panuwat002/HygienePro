<?php

use App\Models\Department;
use App\Models\Employee;
use App\Models\InspectionSession;
use App\Models\RandomAudit;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * The start button samples the people standing on the floor when it is
 * pressed, not the cards that happen to share the drawn shift's label.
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

    foreach ([$this->morning, $this->afternoon] as $shift) {
        foreach (range(1, 3) as $i) {
            Employee::create([
                'employee_id' => "E{$shift->id}-{$i}", 'fullname' => "Worker {$shift->id}-{$i}",
                'department_id' => $this->dept->id, 'shift_id' => $shift->id,
                'qr_code_hash' => "h{$shift->id}-{$i}", 'is_active' => true,
            ]);
        }
    }

    $this->audit = RandomAudit::factory()->create([
        'department_id' => $this->dept->id,
        'audit_date' => '2026-12-08',
        'shift' => 'morning',
        'status' => RandomAudit::PENDING,
    ]);
});

afterEach(fn () => Carbon::setTestNow());

it('opens the round on every card on duty, not on the cards of one shift type', function () {
    Carbon::setTestNow('2026-12-08 14:00:00');

    $this->actingAs($this->supervisor)->post(route('audits.start', $this->audit))->assertRedirect();

    $session = InspectionSession::latest('id')->first();
    $keys = explode(',', $session->shift);

    expect($keys)->toEqualCanonicalizing(['custom_' . $this->morning->id, 'custom_' . $this->afternoon->id])
        ->and($session->random_audit_id)->toBe($this->audit->id);
});

it('says on screen that the round is crossing shifts', function () {
    Carbon::setTestNow('2026-12-08 14:00:00');

    $this->actingAs($this->supervisor)->post(route('audits.start', $this->audit))
        ->assertSessionHas('success', fn ($m) => str_contains($m, 'กะเช้า') && str_contains($m, 'กะบ่าย'));
});

// Review Focus #2
it('refuses rather than open a round with nobody to inspect', function () {
    Carbon::setTestNow('2026-12-08 14:00:00');
    Employee::where('department_id', $this->dept->id)->update(['is_active' => false]);

    $this->actingAs($this->supervisor)->post(route('audits.start', $this->audit))
        ->assertSessionHas('error', fn ($m) => str_contains($m, 'ไม่มีพนักงาน'));

    expect(InspectionSession::count())->toBe(0)
        ->and($this->audit->refresh()->status)->toBe(RandomAudit::PENDING);
});

it('refuses when no shift card is on duty at all', function () {
    // 04:30 is still the previous business day, so aim the audit at it
    // or the date gate would refuse first and prove nothing.
    Carbon::setTestNow('2026-12-08 04:30:00');
    $this->audit->update(['audit_date' => '2026-12-07']);

    $this->actingAs($this->supervisor)->post(route('audits.start', $this->audit))
        ->assertSessionHas('error', fn ($m) => str_contains($m, 'ไม่มีกะใด'));

    expect(InspectionSession::count())->toBe(0);
});

// Final review, Critical: start() opens the round on every card on duty, so a
// morning card still on duty at 14:00 made the round "cover" the drawn shift
// and actual_shift collapsed back onto it - the flagship case left no evidence.
it('records the clock window of a morning audit carried out in the afternoon', function () {
    Carbon::setTestNow('2026-12-08 14:00:00');

    $this->actingAs($this->supervisor)->post(route('audits.start', $this->audit))->assertRedirect();

    $audit = $this->audit->refresh();

    expect(InspectionSession::latest('id')->first()->random_audit_id)->toBe($audit->id)
        ->and($audit->actual_shift)->toBe('afternoon')
        ->and($audit->shift)->toBe('morning');
});
