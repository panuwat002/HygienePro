<?php

/**
 * Setting a week's roster is one request per week, not per cell - but it was
 * costing a query per cell, twice over.
 *
 * The page posts every cell the user changed. Rostering a fresh week means
 * every cell changed, so a department of 120 people posts 840 of them, and
 * store() ran updateOrCreate (a SELECT then an INSERT or UPDATE) for each:
 * 3,243 queries measured for one save. Nothing in laravel.log when the users
 * reported "จัดกะไม่ได้", which is what a request killed above PHP looks
 * like.
 *
 * It is also not in a transaction, so a save that dies halfway leaves the
 * week part old and part new. The Excel import has been atomic all along -
 * Maatwebsite wraps imports in one by default - and the hand-edited path
 * should not be the weaker of the two.
 */

use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeSchedule;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Support\Facades\DB;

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
});

function rdWeekPayload($test, int $headcount): array
{
    $schedules = [];

    for ($n = 0; $n < $headcount; $n++) {
        $employee = Employee::factory()->create([
            'department_id' => $test->department->id,
            'is_active' => true,
        ]);

        for ($d = 0; $d < 7; $d++) {
            $schedules[] = [
                'employee_id' => $employee->id,
                // What the page sends: the Blade prints a Carbon object, so
                // the date arrives with a midnight time on it.
                'date' => \Illuminate\Support\Carbon::parse('2026-12-28')->addDays($d)->format('Y-m-d H:i:s'),
                'shift_id' => $d === 6 ? null : $test->shift->id,
                'is_day_off' => $d === 6 ? 1 : 0,
            ];
        }
    }

    return $schedules;
}

it('saves a whole week without a query per cell', function () {
    $schedules = rdWeekPayload($this, 40);

    $queries = 0;
    DB::listen(function () use (&$queries) { $queries++; });

    $this->actingAs($this->manager)
        ->postJson(route('departments.roster.store', $this->department->id), ['schedules' => $schedules])
        ->assertOk()
        ->assertJson(['success' => true]);

    expect(count($schedules))->toBe(280);
    expect(EmployeeSchedule::count())->toBe(280);
    expect($queries)->toBeLessThan(20);
});

it('does not cost more queries as the department grows', function () {
    // DB::listen cannot be unregistered, so the query log is the only way to
    // measure two requests separately in one test.
    $small = rdWeekPayload($this, 5);
    DB::enableQueryLog();
    $this->actingAs($this->manager)
        ->postJson(route('departments.roster.store', $this->department->id), ['schedules' => $small])
        ->assertOk();
    $smallCount = count(DB::getQueryLog());

    $large = rdWeekPayload($this, 60);
    DB::flushQueryLog();
    $this->actingAs($this->manager)
        ->postJson(route('departments.roster.store', $this->department->id), ['schedules' => $large])
        ->assertOk();
    $largeCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    // Twelve times the people must not mean twelve times the queries.
    expect($largeCount)->toBeLessThanOrEqual($smallCount + 4);
});

it('still clears a cell that was emptied', function () {
    $employee = Employee::factory()->create([
        'department_id' => $this->department->id,
        'is_active' => true,
    ]);

    EmployeeSchedule::create([
        'employee_id' => $employee->id,
        'date' => '2026-12-28',
        'shift_id' => $this->shift->id,
        'is_day_off' => false,
    ]);

    $this->actingAs($this->manager)
        ->postJson(route('departments.roster.store', $this->department->id), [
            'schedules' => [[
                'employee_id' => $employee->id,
                'date' => '2026-12-28 00:00:00',
                'shift_id' => null,
                'is_day_off' => 0,
            ]],
        ])
        ->assertOk();

    expect(EmployeeSchedule::where('employee_id', $employee->id)->count())->toBe(0);
});

it('overwrites a shift that was already set, rather than adding a second row', function () {
    $employee = Employee::factory()->create([
        'department_id' => $this->department->id,
        'is_active' => true,
    ]);

    $night = Shift::create([
        'shift_name' => 'กะดึก 22.00-07.00',
        'start_time' => '22:00:00',
        'end_time' => '07:00:00',
        'department_id' => $this->department->id,
    ]);

    EmployeeSchedule::create([
        'employee_id' => $employee->id,
        'date' => '2026-12-28',
        'shift_id' => $this->shift->id,
        'is_day_off' => false,
    ]);

    $this->actingAs($this->manager)
        ->postJson(route('departments.roster.store', $this->department->id), [
            'schedules' => [[
                'employee_id' => $employee->id,
                'date' => '2026-12-28 00:00:00',
                'shift_id' => $night->id,
                'is_day_off' => 0,
            ]],
        ])
        ->assertOk();

    $rows = EmployeeSchedule::where('employee_id', $employee->id)->get();

    expect($rows)->toHaveCount(1);
    expect($rows->first()->shift_id)->toBe($night->id);
});

it('marks a day off', function () {
    $employee = Employee::factory()->create([
        'department_id' => $this->department->id,
        'is_active' => true,
    ]);

    $this->actingAs($this->manager)
        ->postJson(route('departments.roster.store', $this->department->id), [
            'schedules' => [[
                'employee_id' => $employee->id,
                'date' => '2026-12-28 00:00:00',
                'shift_id' => null,
                'is_day_off' => 1,
            ]],
        ])
        ->assertOk();

    $row = EmployeeSchedule::where('employee_id', $employee->id)->first();

    expect($row)->not->toBeNull();
    expect($row->is_day_off)->toBeTrue();
    expect($row->shift_id)->toBeNull();
});

it('still refuses an employee from another department', function () {
    $other = Department::create(['dept_name' => 'Packing', 'dept_code' => 'PK', 'visibility_type' => 'isolated']);
    $outsider = Employee::factory()->create(['department_id' => $other->id, 'is_active' => true]);

    $this->actingAs($this->manager)
        ->postJson(route('departments.roster.store', $this->department->id), [
            'schedules' => [[
                'employee_id' => $outsider->id,
                'date' => '2026-12-28 00:00:00',
                'shift_id' => $this->shift->id,
                'is_day_off' => 0,
            ]],
        ])
        ->assertForbidden();

    expect(EmployeeSchedule::count())->toBe(0);
});

it('refuses a shift belonging to another department', function () {
    $other = Department::create(['dept_name' => 'Packing', 'dept_code' => 'PK', 'visibility_type' => 'isolated']);
    $theirShift = Shift::create([
        'shift_name' => 'กะบรรจุ 06.00-15.00',
        'start_time' => '06:00:00',
        'end_time' => '15:00:00',
        'department_id' => $other->id,
    ]);

    $employee = Employee::factory()->create([
        'department_id' => $this->department->id,
        'is_active' => true,
    ]);

    $this->actingAs($this->manager)
        ->postJson(route('departments.roster.store', $this->department->id), [
            'schedules' => [[
                'employee_id' => $employee->id,
                'date' => '2026-12-28 00:00:00',
                'shift_id' => $theirShift->id,
                'is_day_off' => 0,
            ]],
        ])
        ->assertForbidden();

    expect(EmployeeSchedule::count())->toBe(0);
});

it('accepts a shift that belongs to no department, which the page offers to everyone', function () {
    $global = Shift::create([
        'shift_name' => 'กะกลาง 09.00-18.00',
        'start_time' => '09:00:00',
        'end_time' => '18:00:00',
        'department_id' => null,
    ]);

    $employee = Employee::factory()->create([
        'department_id' => $this->department->id,
        'is_active' => true,
    ]);

    $this->actingAs($this->manager)
        ->postJson(route('departments.roster.store', $this->department->id), [
            'schedules' => [[
                'employee_id' => $employee->id,
                'date' => '2026-12-28 00:00:00',
                'shift_id' => $global->id,
                'is_day_off' => 0,
            ]],
        ])
        ->assertOk();

    expect(EmployeeSchedule::first()->shift_id)->toBe($global->id);
});

it('tells the page why a save failed instead of one fixed sentence', function () {
    // The roster page replaced every failure with
    // "ไม่สามารถบันทึกข้อมูลได้ กรุณาลองใหม่อีกครั้ง", so a user could only
    // ever report "จัดกะไม่ได้" and nobody could tell them why.
    $view = file_get_contents(resource_path('views/departments/roster.blade.php'));

    expect($view)->toContain('data.message');
    expect(substr_count($view, 'error.message'))->toBeGreaterThanOrEqual(2);
});
