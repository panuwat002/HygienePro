<?php

/**
 * The 08:00 digest has been throwing every morning.
 *
 *   [2026-12-28 08:00:09] local.ERROR: SQLSTATE[42S22]: Column not found:
 *   1054 Unknown column 'verify_status' ... select count(*) from
 *   `inspection_logs` where `verify_status` = pending
 *
 * The column is verification_status, and 'pending' was never one of its
 * values - they are null, reclean, verified, approved and rejected. The whole
 * digest dies on that one line, so nobody got any of it.
 *
 * The dashboard's own definition of "waiting to be verified" is
 * whereNull('verification_status') excluding no_production and absent; the
 * digest now asks the same question, so the two cannot disagree.
 */

use App\Models\Checkpoint;
use App\Models\Department;
use App\Models\InspectionLog;
use App\Models\Notifications\Fake;
use App\Models\User;
use App\Notifications\DailyDigestLineNotification;

it('builds the morning digest without dying on a column that does not exist', function () {
    $user = User::factory()->create(['role' => 'admin', 'level' => 9]);

    $message = (new DailyDigestLineNotification)->toLine($user);

    expect($message)->toBeString();
    expect($message)->toContain('สรุปงานค้างประจำวัน');
});

it('counts what is actually waiting to be verified', function () {
    $dept = Department::create(['dept_name' => 'Production', 'dept_code' => 'PD', 'visibility_type' => 'isolated']);
    $checkpoint = Checkpoint::factory()->create();
    $session = rdSession($dept->id);
    $room = rdRoom($dept->id);

    // Waiting: inspected, nobody has verified it yet.
    rdFail($session, $checkpoint, ['location_id' => $room->id, 'verification_status' => null]);
    rdFail($session, $checkpoint, ['location_id' => $room->id, 'result' => 'pass', 'verification_status' => null]);

    // Not waiting: already seen to.
    rdFail($session, $checkpoint, ['location_id' => $room->id, 'verification_status' => 'verified']);
    rdFail($session, $checkpoint, ['location_id' => $room->id, 'verification_status' => 'reclean']);

    // Not waiting: there was nothing to inspect.
    rdFail($session, $checkpoint, ['location_id' => $room->id, 'result' => 'no_production', 'verification_status' => null]);
    rdFail($session, $checkpoint, ['location_id' => $room->id, 'result' => 'absent', 'verification_status' => null]);

    $message = (new DailyDigestLineNotification)->toLine(User::factory()->create());

    expect($message)->toContain('รอทวนสอบ: 2 ');
});

it('does not name a column that does not exist anywhere in the app', function () {
    // SQLite answers 0 for an unknown double-quoted identifier instead of
    // failing, so a query like this passes every test and only breaks in
    // production. A grep is the cheapest guard against the next one.
    $hits = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path())) as $file) {
        if ($file->isFile() && $file->getExtension() === 'php'
            && str_contains(file_get_contents($file->getPathname()), 'verify_status')) {
            $hits[] = $file->getPathname();
        }
    }

    expect($hits)->toBe([]);
});
