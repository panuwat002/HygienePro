<?php

/**
 * A roster import that fails partway leaves the week half written.
 *
 * RosterImport::collection() throws the moment it meets an employee code that
 * is not in Master Data - a good error, raised in the middle of a loop that
 * has already written everyone above that row. There is no transaction, so
 * the roster ends up part old and part new, and the person re-running the
 * import hits the same error at the same row and never gets a whole week.
 *
 * The user's report was simply "จัดกะไม่ได้ค่ะ".
 */

use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeSchedule;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Http\UploadedFile;

beforeEach(function () {
    $this->department = Department::create([
        'dept_name' => 'Production',
        'dept_code' => 'PD',
        'visibility_type' => 'isolated',
    ]);

    $this->manager = User::factory()->create([
        'department_id' => $this->department->id,
        'role' => 'manager',
        'level' => 5,
    ]);

    $this->shift = Shift::create([
        'shift_name' => 'กะเช้า 08.00-17.00',
        'start_time' => '08:00:00',
        'end_time' => '17:00:00',
        'department_id' => $this->department->id,
    ]);

    $this->known = Employee::factory()->create([
        'employee_id' => 'EMP001',
        'department_id' => $this->department->id,
        'is_active' => true,
    ]);

    $this->startDate = '2026-12-28';
});

function rdRosterCsv(array $dataRows): UploadedFile
{
    $header = ['Employee ID', 'Title', 'First Name', 'Last Name'];
    for ($i = 0; $i < 7; $i++) {
        $header[] = 'วัน ' . ($i + 1);
    }

    $lines = [implode(',', $header)];
    foreach ($dataRows as $row) {
        $lines[] = implode(',', $row);
    }

    return UploadedFile::fake()->createWithContent('roster.csv', implode("\n", $lines));
}

it('writes a whole week when every employee is known', function () {
    $file = rdRosterCsv([
        ['EMP001', 'นาย', 'สมชาย', 'ใจดี', 'กะเช้า 08.00-17.00', 'กะเช้า 08.00-17.00', 'OFF', '', '', '', ''],
    ]);

    $this->actingAs($this->manager)
        ->post(route('departments.roster.import', $this->department->id), [
            'file' => $file,
            'start_date' => $this->startDate,
        ])
        ->assertOk()
        ->assertJson(['success' => true]);

    expect(EmployeeSchedule::where('employee_id', $this->known->id)->count())->toBe(3);
});

it('writes nothing at all when a later row names an employee the system does not have', function () {
    $file = rdRosterCsv([
        ['EMP001', 'นาย', 'สมชาย', 'ใจดี', 'กะเช้า 08.00-17.00', 'กะเช้า 08.00-17.00', 'OFF', '', '', '', ''],
        ['EMP999', 'นาย', 'ไม่มี', 'ในระบบ', 'กะเช้า 08.00-17.00', '', '', '', '', '', ''],
    ]);

    $response = $this->actingAs($this->manager)
        ->post(route('departments.roster.import', $this->department->id), [
            'file' => $file,
            'start_date' => $this->startDate,
        ]);

    expect($response->status())->toBe(500);
    expect($response->json('message'))->toContain('EMP999');

    // The point: row one must not have survived.
    expect(EmployeeSchedule::count())->toBe(0);
});

it('leaves last week alone when this week fails to import', function () {
    // A week already rostered by hand.
    EmployeeSchedule::create([
        'employee_id' => $this->known->id,
        'date' => '2026-12-28',
        'shift_id' => $this->shift->id,
        'is_day_off' => false,
    ]);

    $file = rdRosterCsv([
        ['EMP001', 'นาย', 'สมชาย', 'ใจดี', 'OFF', '', '', '', '', '', ''],
        ['EMP999', 'นาย', 'ไม่มี', 'ในระบบ', 'OFF', '', '', '', '', '', ''],
    ]);

    $this->actingAs($this->manager)
        ->post(route('departments.roster.import', $this->department->id), [
            'file' => $file,
            'start_date' => $this->startDate,
        ])
        ->assertStatus(500);

    $schedule = EmployeeSchedule::where('employee_id', $this->known->id)->first();

    expect($schedule)->not->toBeNull();
    expect($schedule->is_day_off)->toBeFalse();
    expect($schedule->shift_id)->toBe($this->shift->id);
});
