<?php

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(Tests\TestCase::class)
    ->use(Illuminate\Foundation\Testing\RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

/**
 * A round dated today, so it is not backdated and the inspected_at a test sets
 * survives InspectionLog::booted(). A factory session is dated randomly within
 * the last month, which makes it backdated and silently rewrites every log's
 * inspected_at to the session's own date - a window test built on one would
 * measure the factory's dice instead of the code.
 */
function rdSession(int $departmentId): \App\Models\InspectionSession
{
    return \App\Models\InspectionSession::factory()->create([
        'department_id' => $departmentId,
        'inspection_date' => now()->toDateString(),
    ]);
}

/**
 * A failed log. Written through create() rather than the factory, whose default
 * employee would put a department on every area finding.
 */
function rdFail(\App\Models\InspectionSession $session, \App\Models\Checkpoint $checkpoint, array $attributes = []): \App\Models\InspectionLog
{
    return \App\Models\InspectionLog::create(array_merge([
        'session_id' => $session->id,
        'checkpoint_id' => $checkpoint->id,
        'employee_id' => null,
        'result' => 'fail',
        'inspected_at' => now()->subDay(),
        'checkpoint_title_snapshot' => $checkpoint->title,
    ], $attributes));
}

function rdRoom(?int $departmentId, string $name = 'ห้องตรวจ'): \App\Models\Location
{
    return \App\Models\Location::create(['location_name' => $name, 'department_id' => $departmentId]);
}

