<?php

use App\Models\Department;
use App\Models\RandomAudit;
use App\Notifications\DailyDigestLineNotification;
use Illuminate\Support\Carbon;

beforeEach(function () {
    Carbon::setTestNow(Carbon::create(2026, 9, 23, 8, 0));

    $this->dept = Department::factory()->create();
    $this->audit = RandomAudit::factory()->create([
        'department_id' => $this->dept->id,
        'audit_date' => now()->toDateString(),
        'shift' => 'morning',
    ]);
});

afterEach(fn () => Carbon::setTestNow());

it('names today\'s random audits in the morning digest', function () {
    $message = (new DailyDigestLineNotification())->toLine(null);

    expect($message)->toContain('ภารกิจสุ่มตรวจวันนี้')->toContain($this->dept->dept_name);
});

it('leaves the audit section out entirely when there is none today', function () {
    $this->audit->delete();

    expect((new DailyDigestLineNotification())->toLine(null))->not->toContain('ภารกิจสุ่มตรวจวันนี้');
});

it('names at most five departments and counts the rest', function () {
    RandomAudit::factory()->count(6)->create([
        'department_id' => fn () => Department::factory()->create()->id,
        'audit_date' => now()->toDateString(),
        'shift' => 'morning',
    ]);

    $message = (new DailyDigestLineNotification())->toLine(null);

    expect(substr_count($message, '• '))->toBe(5)
        ->and($message)->toContain('และอีก 2 แผนก');
});
