<?php

/**
 * The import reported "นำเข้าสำเร็จ!" after writing nothing at all.
 *
 * RosterImport reads the employee code from column A and the seven days from
 * columns E..K - the shape RosterExport writes. Any other spreadsheet, such as
 * the one HR keeps by hand, has the code somewhere else, so `if (!$row[0])
 * continue;` skipped every single row. The import then returned
 * `['success' => true]`, the page showed a green tick and reloaded, and the
 * roster was exactly as empty as before.
 *
 * The user's report was "ไม่มี error แต่ไม่เข้ากะ".
 *
 * An import that matched nobody is a failed import and has to say so, and an
 * import that worked has to say how much it wrote, so that the next report can
 * be about numbers instead of about nothing happening.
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
        'shift_type' => 'กะเช้า',
        'start_time' => '08:00:00',
        'end_time' => '17:00:00',
        'department_id' => $this->department->id,
    ]);

    $this->employee = Employee::factory()->create([
        'employee_id' => 'EMP001',
        'department_id' => $this->department->id,
        'is_active' => true,
    ]);

    $this->startDate = '2026-12-28';
});

/** A file in the shape RosterExport writes: code in A, seven days from E. */
function rdiTemplateFile(array $dataRows, string $firstDay = '28/12/2026'): UploadedFile
{
    $start = \Carbon\Carbon::parse(
        \DateTime::createFromFormat('d/m/Y', $firstDay)->format('Y-m-d')
    );

    $header = ['Employee ID', 'Title', 'First Name', 'Last Name'];
    for ($i = 0; $i < 7; $i++) {
        $header[] = 'วัน ' . $start->copy()->addDays($i)->format('d/m/Y');
    }

    return rdiCsv(array_merge([$header], $dataRows));
}

/** The shape HR keeps by hand: a blank first column, the code in B, days from D. */
function rdiHandMadeFile(): UploadedFile
{
    return rdiCsv([
        ['', 'รหัส', 'ชื่อ-สกุล', 'จ.', 'อ.', 'พ.', 'พฤ.', 'ศ.', 'ส.', 'อา.'],
        ['', 'EMP001', 'สมชาย ใจดี', '08.00-17.00', '08.00-17.00', 'WH', 'WH', '', '', ''],
    ]);
}

function rdiCsv(array $rows): UploadedFile
{
    $lines = array_map(fn ($row) => implode(',', $row), $rows);

    return UploadedFile::fake()->createWithContent('roster.csv', implode("\n", $lines));
}

function rdiImport($ctx, UploadedFile $file, ?string $startDate = null)
{
    return $ctx->actingAs($ctx->manager)
        ->post(route('departments.roster.import', $ctx->department->id), [
            'file' => $file,
            'start_date' => $startDate ?? $ctx->startDate,
        ]);
}

it('refuses a file it recognised no employee code in, instead of claiming success', function () {
    $response = rdiImport($this, rdiHandMadeFile());

    expect($response->status())->toBe(500);
    expect($response->json('success'))->toBeFalse();
    expect(EmployeeSchedule::count())->toBe(0);
});

it('says where the employee code has to be when it recognised none', function () {
    $message = rdiImport($this, rdiHandMadeFile())->json('message');

    // The person reading this has the wrong spreadsheet open, so the message has
    // to name the column and point at the way to get a right one.
    expect($message)->toContain('คอลัมน์แรก');
    expect($message)->toContain('ส่งออก Excel');
});

it('reports how many people and how many days it wrote', function () {
    $file = rdiTemplateFile([
        ['EMP001', 'นาย', 'สมชาย', 'ใจดี', 'กะเช้า 08.00-17.00', 'กะเช้า 08.00-17.00', 'OFF', '', '', '', ''],
    ]);

    $response = rdiImport($this, $file);

    $response->assertOk();
    expect($response->json('summary.employees'))->toBe(1);
    expect($response->json('summary.days_set'))->toBe(2);
    expect($response->json('summary.days_off'))->toBe(1);
    expect(EmployeeSchedule::count())->toBe(3);
});

it('counts the days it cleared, because clearing a day is a change too', function () {
    EmployeeSchedule::create([
        'employee_id' => $this->employee->id,
        'date' => '2026-12-30',
        'shift_id' => $this->shift->id,
        'is_day_off' => false,
    ]);

    $file = rdiTemplateFile([
        ['EMP001', 'นาย', 'สมชาย', 'ใจดี', 'OFF', '', '', '', '', '', ''],
    ]);

    $response = rdiImport($this, $file);

    $response->assertOk();
    expect($response->json('summary.days_cleared'))->toBe(1);
    expect(EmployeeSchedule::whereDate('date', '2026-12-30')->count())->toBe(0);
});

it('refuses a file whose heading dates belong to another week', function () {
    // Exported last week, imported while this week is on screen. Every day would
    // land seven days out, and the roster decides who an inspection round covers.
    $file = rdiTemplateFile([
        ['EMP001', 'นาย', 'สมชาย', 'ใจดี', 'OFF', '', '', '', '', '', ''],
    ], '21/12/2026');

    $response = rdiImport($this, $file);

    expect($response->status())->toBe(500);
    expect($response->json('message'))->toContain('21/12/2026');
    expect($response->json('message'))->toContain('28/12/2026');
    expect(EmployeeSchedule::count())->toBe(0);
});

it('imports a hand-written file whose heading carries no dates at all', function () {
    $file = rdiCsv([
        ['Employee ID', 'Title', 'First Name', 'Last Name', 'วันที่ 1', 'วันที่ 2', 'วันที่ 3', 'วันที่ 4', 'วันที่ 5', 'วันที่ 6', 'วันที่ 7'],
        ['EMP001', 'นาย', 'สมชาย', 'ใจดี', 'OFF', '', '', '', '', '', ''],
    ]);

    rdiImport($this, $file)->assertOk();

    expect(EmployeeSchedule::count())->toBe(1);
});
