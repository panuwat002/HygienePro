<?php

use App\Models\RandomAudit;
use Illuminate\Support\Carbon;

afterEach(fn () => Carbon::setTestNow());

it('reports the clock window the audit would be carried out in', function () {
    Carbon::setTestNow('2026-12-08 09:00:00');
    expect(RandomAudit::factory()->make(['shift' => 'morning'])->shiftForNow())->toBe('morning');

    Carbon::setTestNow('2026-12-08 14:00:00');
    expect(RandomAudit::factory()->make(['shift' => 'morning'])->shiftForNow())->toBe('afternoon');
});

it('calls it cross-shift only when the clock window differs from the drawn shift', function () {
    Carbon::setTestNow('2026-12-08 09:00:00');

    expect(RandomAudit::factory()->make(['shift' => 'morning'])->isCrossShiftNow())->toBeFalse()
        ->and(RandomAudit::factory()->make(['shift' => 'afternoon'])->isCrossShiftNow())->toBeTrue();
});

it('reads actual_shift back as a Thai label, and says nothing when it is unset', function () {
    expect(RandomAudit::factory()->make(['actual_shift' => 'afternoon'])->actual_shift_label)->toBe('กะบ่าย');
    expect(RandomAudit::factory()->make(['actual_shift' => null])->actual_shift_label)->toBe('');
});
