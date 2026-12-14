<?php

use App\Mail\RandomAuditTodayReport;
use App\Models\Department;
use App\Models\RandomAudit;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    Carbon::setTestNow(Carbon::create(2026, 9, 23, 7, 30));

    $qa = Department::create(['dept_name' => 'QA', 'dept_code' => 'QA', 'visibility_type' => 'isolated']);
    $this->dept = Department::create(['dept_name' => 'Production', 'dept_code' => 'PD', 'visibility_type' => 'isolated']);

    $this->supervisor = User::create([
        'name' => 'QA Supervisor', 'email' => 'qa@example.com', 'password' => bcrypt('x'),
        'role' => 'supervisor', 'level' => 4, 'department_id' => $qa->id,
    ]);
    $this->audit = RandomAudit::factory()->create([
        'department_id' => $this->dept->id,
        'audit_date' => now()->toDateString(),
        'shift' => 'morning',
    ]);
});

afterEach(fn () => Carbon::setTestNow());

it('mails QA supervisors the audits drawn for today', function () {
    Mail::fake();

    $this->artisan('audit:notify-today')->assertSuccessful();

    Mail::assertSent(RandomAuditTodayReport::class, fn ($mail) => $mail->hasTo($this->supervisor->email));
});

it('sends nothing when no audit is drawn for today', function () {
    Mail::fake();
    $this->audit->delete();

    $this->artisan('audit:notify-today')->assertSuccessful();

    Mail::assertNothingSent();
});

it('respects a supervisor who has switched this email off', function () {
    Mail::fake();
    $this->supervisor->update(['notification_preferences' => ['email_random_audit' => false]]);

    $this->artisan('audit:notify-today')->assertSuccessful();

    Mail::assertNotSent(RandomAuditTodayReport::class);
});

it('leaves out an inspector below the level that may satisfy an audit', function () {
    Mail::fake();
    $inspector = User::create([
        'name' => 'Inspector', 'email' => 'insp@example.com', 'password' => bcrypt('x'),
        'role' => 'inspector', 'level' => 2, 'department_id' => $this->dept->id,
    ]);

    $this->artisan('audit:notify-today')->assertSuccessful();

    Mail::assertNotSent(RandomAuditTodayReport::class, fn ($mail) => $mail->hasTo($inspector->email));
});

it('does not mail a department head about another department\'s audit', function () {
    Mail::fake();
    $otherDept = Department::create(['dept_name' => 'Warehouse', 'dept_code' => 'WH', 'visibility_type' => 'isolated']);
    $head = User::create([
        'name' => 'WH Head', 'email' => 'wh@example.com', 'password' => bcrypt('x'),
        'role' => 'supervisor', 'level' => 4, 'department_id' => $otherDept->id,
    ]);

    $this->artisan('audit:notify-today')->assertSuccessful();

    Mail::assertNotSent(RandomAuditTodayReport::class, fn ($mail) => $mail->hasTo($head->email));
});

// R13: both mails say "go and inspect", and the route behind that is can:inspect,
// which needs QA. A production head who cannot open the round is not told to.
it('tells a non-QA department head nothing, because the route would refuse them', function () {
    Mail::fake();
    $sub = Department::create([
        'dept_name' => 'Production (ห้องแคะ)', 'dept_code' => 'PDK', 'visibility_type' => 'isolated',
        'parent_department_id' => $this->dept->id,
    ]);
    $subAudit = RandomAudit::factory()->create(['department_id' => $sub->id, 'audit_date' => now()->toDateString()]);
    $head = User::create([
        'name' => 'PD Head', 'email' => 'pd@example.com', 'password' => bcrypt('x'),
        'role' => 'supervisor', 'level' => 4, 'department_id' => $this->dept->id,
    ]);

    $this->artisan('audit:notify-today')->assertSuccessful();

    Mail::assertNotSent(RandomAuditTodayReport::class, fn ($mail) => $mail->hasTo($head->email));
    // QA sees every department, sub-departments included.
    Mail::assertSent(RandomAuditTodayReport::class, fn ($mail) => $mail->hasTo($this->supervisor->email)
        && $mail->audits->pluck('id')->sort()->values()->all() === [$this->audit->id, $subAudit->id]);
});

it('still mails an admin', function () {
    Mail::fake();
    $admin = User::create([
        'name' => 'Admin', 'email' => 'admin@example.com', 'password' => bcrypt('x'),
        'role' => 'admin', 'level' => 5, 'department_id' => $this->dept->id,
    ]);

    $this->artisan('audit:notify-today')->assertSuccessful();

    Mail::assertSent(RandomAuditTodayReport::class, fn ($mail) => $mail->hasTo($admin->email));
});

it('finds today\'s audit even when its audit_date was stored with a time part', function () {
    Mail::fake();
    \Illuminate\Support\Facades\DB::table('random_audits')->where('id', $this->audit->id)
        ->update(['audit_date' => now()->toDateString() . ' 00:00:00']);

    $this->artisan('audit:notify-today')->assertSuccessful();

    Mail::assertSent(RandomAuditTodayReport::class, fn ($mail) => $mail->hasTo($this->supervisor->email));
});

it('does not mail about audits that are no longer open', function () {
    Mail::fake();
    $this->audit->update(['status' => RandomAudit::COMPLETED]);

    $this->artisan('audit:notify-today')->assertSuccessful();

    Mail::assertNothingSent();
});

it('keeps the preference when the settings page is saved', function () {
    $this->supervisor->update(['notification_preferences' => ['email_random_audit' => false]]);

    $this->actingAs($this->supervisor)
        ->post(route('settings.update'), ['email_car_new' => 'on'])
        ->assertRedirect();

    expect($this->supervisor->fresh()->wantsEmailFor('email_random_audit'))->toBeFalse();

    $this->actingAs($this->supervisor)
        ->post(route('settings.update'), ['email_random_audit' => 'on'])
        ->assertRedirect();

    expect($this->supervisor->fresh()->wantsEmailFor('email_random_audit'))->toBeTrue();
});

it('mails nothing to a level-4 user with no department rather than treating them as every department', function () {
    Mail::fake();
    // department_id is optional on the user form. A null binding compiles to
    // "parent_department_id IS NULL", which matches every top-level department.
    $homeless = User::create([
        'name' => 'No Dept', 'email' => 'nodept@example.com', 'password' => bcrypt('x'),
        'role' => 'supervisor', 'level' => 4, 'department_id' => null,
    ]);

    $this->artisan('audit:notify-today')->assertSuccessful();

    Mail::assertNotSent(RandomAuditTodayReport::class, fn ($mail) => $mail->hasTo($homeless->email));
});
