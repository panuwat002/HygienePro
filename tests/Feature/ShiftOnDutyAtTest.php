<?php

use App\Models\Department;
use App\Models\Shift;
use Illuminate\Support\Carbon;

beforeEach(function () {
    $this->morning = Shift::create(['shift_name' => 'กะเช้า 06.00-15.00', 'shift_type' => Shift::TYPE_MORNING, 'start_time' => '06:00:00', 'end_time' => '15:00:00']);
    $this->afternoon = Shift::create(['shift_name' => 'กะบ่าย 12.30-21.30', 'shift_type' => Shift::TYPE_AFTERNOON, 'start_time' => '12:30:00', 'end_time' => '21:30:00']);
    $this->late = Shift::create(['shift_name' => 'กะบ่าย 18.00-03.00', 'shift_type' => Shift::TYPE_AFTERNOON, 'start_time' => '18:00:00', 'end_time' => '03:00:00']);
});

afterEach(fn () => Carbon::setTestNow());

it('returns every card whose window covers the moment, across shift types', function () {
    Carbon::setTestNow('2026-12-08 14:00:00');

    expect(Shift::onDutyAt()->pluck('id')->all())
        ->toEqualCanonicalizing([$this->morning->id, $this->afternoon->id]);
});

// Review Focus #1
it('counts a card that runs past midnight as on duty in the small hours', function () {
    Carbon::setTestNow('2026-12-09 01:00:00');

    expect(Shift::onDutyAt()->pluck('id')->all())->toContain($this->late->id);
});

it('leaves out a card that has not started yet', function () {
    Carbon::setTestNow('2026-12-08 14:00:00');

    expect(Shift::onDutyAt()->pluck('id')->all())->not->toContain($this->late->id);
});

it('keeps a department to its own cards and the global ones', function () {
    Carbon::setTestNow('2026-12-08 14:00:00');
    $mine = Department::factory()->create();
    $theirs = Department::factory()->create();
    $ownCard = Shift::create(['shift_name' => 'กะเช้า 06.00-15.00 (แผนกเรา)', 'shift_type' => Shift::TYPE_MORNING, 'start_time' => '06:00:00', 'end_time' => '15:00:00', 'department_id' => $mine->id]);
    $other = Shift::create(['shift_name' => 'กะเช้า 06.00-15.00 (อีกแผนก)', 'shift_type' => Shift::TYPE_MORNING, 'start_time' => '06:00:00', 'end_time' => '15:00:00', 'department_id' => $theirs->id]);

    $ids = Shift::onDutyAt($mine->id)->pluck('id')->all();

    expect($ids)->not->toContain($other->id)
        ->toContain($ownCard->id)
        ->toContain($this->morning->id); // global card still offered
});

it('never offers a day-off card', function () {
    Carbon::setTestNow('2026-12-08 14:00:00');
    $off = Shift::create(['shift_name' => 'วันหยุด', 'shift_type' => Shift::TYPE_DAYOFF, 'start_time' => '00:00:00', 'end_time' => '23:59:00', 'is_dayoff' => true]);

    expect(Shift::onDutyAt()->pluck('id')->all())->not->toContain($off->id);
});
