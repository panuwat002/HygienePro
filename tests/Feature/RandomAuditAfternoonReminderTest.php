<?php

use App\Channels\LineMessagingChannel;
use App\Mail\RandomAuditPendingReminder;
use App\Models\Department;
use App\Models\RandomAudit;
use App\Models\User;
use App\Notifications\PendingRandomAuditLineNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    // Pinned before the fixtures so audit_date is the business date at 15:00.
    Carbon::setTestNow(Carbon::create(2026, 12, 8, 15, 0));

    $qa = Department::create(['dept_name' => 'QA', 'dept_code' => 'QA', 'visibility_type' => 'isolated']);
    $this->dept = Department::create(['dept_name' => 'Production', 'dept_code' => 'PD', 'visibility_type' => 'isolated']);

    $this->supervisor = User::create([
        'name' => 'QA Supervisor', 'email' => 'qa@example.com', 'password' => bcrypt('x'),
        'role' => 'supervisor', 'level' => 4, 'department_id' => $qa->id,
    ]);
    $this->audit = RandomAudit::factory()->create([
        'department_id' => $this->dept->id,
        'audit_date' => RandomAudit::currentBusinessDate(),
        'shift' => 'morning',
    ]);
});

afterEach(fn () => Carbon::setTestNow());

it('reminds by email and LINE when an audit is still untouched', function () {
    Mail::fake(); Notification::fake();
    Carbon::setTestNow('2026-12-08 15:00:00');

    $this->artisan('audit:remind-pending')->assertSuccessful();

    Mail::assertSent(RandomAuditPendingReminder::class, fn ($m) => $m->hasTo($this->supervisor->email));
    Notification::assertSentOnDemand(PendingRandomAuditLineNotification::class);
});

it('tells a supervisor whose drawn shift has gone by that they may inspect whoever is on duty', function () {
    Carbon::setTestNow('2026-12-08 15:00:00');
    $audits = RandomAudit::with('department')->where('shift', 'morning')->get();

    expect((new PendingRandomAuditLineNotification($audits))->toLine(null))
        ->toContain('ตรวจคนที่ปฏิบัติงานอยู่ขณะนี้แทนได้');
});

// Review Focus #5
it('does not tell a supervisor still inside the drawn shift that it has gone by', function () {
    Carbon::setTestNow('2026-12-08 15:00:00');
    $this->audit->update(['shift' => 'afternoon']);
    $audits = RandomAudit::with('department')->get();

    $line = (new PendingRandomAuditLineNotification($audits))->toLine(null);

    // Not vacuous: an empty message would also lack the phrase, so first prove
    // the audit was found and named.
    expect($audits)->toHaveCount(1)
        ->and($line)->not->toBe('')
        ->and($line)->toContain($this->dept->dept_name)
        ->and($line)->not->toContain('ผ่านไปแล้ว');
});

it('sends nothing at all when every audit has been completed', function () {
    Mail::fake(); Notification::fake();
    $this->audit->update(['status' => RandomAudit::COMPLETED]);

    $this->artisan('audit:remind-pending')->assertSuccessful();

    Mail::assertNothingSent();
    Notification::assertNothingSent();
});

it('does not pester somebody who is part-way through the round', function () {
    Mail::fake(); Notification::fake();
    $this->audit->update(['status' => RandomAudit::IN_PROGRESS]);

    $this->artisan('audit:remind-pending')->assertSuccessful();

    Mail::assertNothingSent();
    Notification::assertNothingSent();
});

it('makes no HTTP call at all when nothing is pending', function () {
    Mail::fake();
    $this->audit->update(['status' => RandomAudit::COMPLETED]);

    $this->artisan('audit:remind-pending')->assertSuccessful();

    \Illuminate\Support\Facades\Http::assertNothingSent();
});

it('sends one LINE broadcast for all departments, not one per department', function () {
    Mail::fake(); Notification::fake();
    RandomAudit::factory()->create(['audit_date' => RandomAudit::currentBusinessDate(), 'shift' => 'afternoon']);

    $this->artisan('audit:remind-pending')->assertSuccessful();

    Notification::assertSentOnDemandTimes(PendingRandomAuditLineNotification::class, 1);
    Notification::assertSentOnDemand(PendingRandomAuditLineNotification::class,
        fn ($n, $channels) => in_array(LineMessagingChannel::class, $channels) && $n->audits->count() === 2);
});

it('does not remind a non-QA department head who could not open the round anyway', function () {
    Mail::fake(); Notification::fake();
    $head = User::create([
        'name' => 'PD Head', 'email' => 'pd@example.com', 'password' => bcrypt('x'),
        'role' => 'supervisor', 'level' => 4, 'department_id' => $this->dept->id,
    ]);

    $this->artisan('audit:remind-pending')->assertSuccessful();

    Mail::assertNotSent(RandomAuditPendingReminder::class, fn ($m) => $m->hasTo($head->email));
    Mail::assertSent(RandomAuditPendingReminder::class, fn ($m) => $m->hasTo($this->supervisor->email));
});

it('respects a supervisor who has switched this email off', function () {
    Mail::fake(); Notification::fake();
    $this->supervisor->update(['notification_preferences' => ['email_random_audit' => false]]);

    $this->artisan('audit:remind-pending')->assertSuccessful();

    Mail::assertNotSent(RandomAuditPendingReminder::class);
});

it('drops the heading of a group that has no audits', function () {
    Carbon::setTestNow('2026-12-08 15:00:00');
    $audits = RandomAudit::with('department')->get(); // only the morning (gone by) audit

    $line = (new PendingRandomAuditLineNotification($audits))->toLine(null);

    expect($line)->toContain('ตรวจคนที่ปฏิบัติงานอยู่ขณะนี้แทนได้')
        ->not->toContain('ยังอยู่ในกะที่สุ่มได้');
});

it('renders the reminder email with each group under its own wording', function () {
    RandomAudit::factory()->create(['audit_date' => RandomAudit::currentBusinessDate(), 'shift' => 'afternoon']);
    $audits = RandomAudit::with('department')->get();

    $html = (new RandomAuditPendingReminder($audits))->render();

    expect($html)->toContain('ตรวจคนที่ปฏิบัติงานอยู่ขณะนี้แทนได้')->toContain('ยังอยู่ในกะที่สุ่มได้');
});
