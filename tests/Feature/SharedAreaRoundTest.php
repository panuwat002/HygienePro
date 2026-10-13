<?php

/**
 * "ของเทค เข้าตรวจความสะอาดไม่ได้ค่ะ ไม่แน่ใจว่าเพราะอะไร เมื่อวานเข้าได้ปกติค่ะ"
 *
 * A QA staff member opened the area form, worked through it, pressed the last
 * button and got "Unauthorized: not session owner or supervisor".
 *
 * Two rules disagreed. startSession() returns the open round for that
 * department, shift and day to whoever opens it next - deliberately, so a
 * second person continues the round instead of starting a parallel one. The
 * write path then allowed only the person who had opened it. Pressing
 * เริ่มการตรวจ again handed back the same session, so there was no way out of
 * it: walk the plant, fill the form, be refused, repeat.
 *
 * The session design is the one that reflects how an 86-checkpoint area round
 * is actually walked, so the write rule gave way - and each line now records
 * who entered it, which is what the session's single inspector_id could never
 * say for a round several people contributed to.
 */

use App\Models\Checkpoint;
use App\Models\Department;
use App\Models\InspectionLog;
use App\Models\InspectionSession;
use App\Models\Location;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Cache::flush();
    Http::fake();
    Carbon::setTestNow('2026-10-13 10:04:00');

    $this->qaDept = Department::create([
        'dept_name' => 'Quality Assurance', 'dept_code' => 'QA', 'visibility_type' => 'global',
    ]);
    $this->prodDept = Department::create([
        'dept_name' => 'Production', 'dept_code' => 'PD', 'visibility_type' => 'isolated',
    ]);

    Shift::create(['shift_name' => 'morning', 'start_time' => '07:00:00', 'end_time' => '16:00:00']);

    $this->opener = User::factory()->create([
        'role' => 'staff', 'level' => 2, 'department_id' => $this->qaDept->id,
    ]);
    $this->helper = User::factory()->create([
        'role' => 'staff', 'level' => 2, 'department_id' => $this->qaDept->id,
    ]);

    $this->room = Location::create([
        'location_name' => 'ห้อง บรรจุน้ำขวด', 'department_id' => $this->prodDept->id, 'is_active' => true,
    ]);
    $this->checkpoint = Checkpoint::create([
        'title' => 'ความสะอาด', 'is_active' => true, 'type' => 'area',
    ]);
    $this->room->checkpoints()->attach($this->checkpoint->id);

    $this->session = InspectionSession::create([
        'inspector_id' => $this->opener->id, 'department_id' => $this->prodDept->id,
        'type' => 'area', 'inspection_date' => '2026-10-13',
        'shift' => 'morning', 'round' => 1, 'status' => 'in_progress',
    ]);
});

afterEach(fn () => Carbon::setTestNow());

function openForm($ctx, User $as)
{
    return $ctx->actingAs($as)->get(route('inspection.area.bulk', [
        'department' => $ctx->prodDept->id,
        'session' => $ctx->session->id,
        'targets' => 'loc:' . $ctx->room->id,
    ]));
}

test('a second inspector can open the round somebody else started', function () {
    openForm($this, $this->helper)
        ->assertSuccessful()
        ->assertSessionMissing('error');
});

test('and can record into it', function () {
    $this->actingAs($this->helper)
        ->post(route('inspection.area.bulk-pass', [
            'session' => $this->session->id,
            'location' => $this->room->id,
        ]), ['targets_query' => 'loc:' . $this->room->id])
        ->assertSuccessful();

    expect(InspectionLog::where('session_id', $this->session->id)->count())->toBeGreaterThan(0);
});

test('each line says who entered it, not who opened the round', function () {
    $this->actingAs($this->helper)
        ->post(route('inspection.area.bulk-pass', [
            'session' => $this->session->id,
            'location' => $this->room->id,
        ]), ['targets_query' => 'loc:' . $this->room->id]);

    $log = InspectionLog::where('session_id', $this->session->id)->firstOrFail();

    expect($log->recorded_by)->toBe($this->helper->id)
        ->and($this->session->fresh()->inspector_id)->toBe($this->opener->id);
});

test('a round that has been finished is not open to a second hand', function () {
    $this->session->update(['status' => 'completed']);

    $this->actingAs($this->helper)
        ->post(route('inspection.area.bulk-pass', [
            'session' => $this->session->id,
            'location' => $this->room->id,
        ]), ['targets_query' => 'loc:' . $this->room->id])
        ->assertStatus(403);
});

test('the person who opened it keeps access to their own finished round', function () {
    // Reclean fixes happen on a completed session, so the owner is not shut
    // out of one by the rule above.
    $this->session->update(['status' => 'completed']);

    $this->actingAs($this->opener)
        ->post(route('inspection.area.bulk-pass', [
            'session' => $this->session->id,
            'location' => $this->room->id,
        ]), ['targets_query' => 'loc:' . $this->room->id])
        ->assertSuccessful();
});

test('somebody with no business inspecting is still refused', function () {
    $outsider = User::factory()->create([
        'role' => 'staff', 'level' => 1, 'department_id' => $this->prodDept->id,
    ]);

    $this->actingAs($outsider)
        ->post(route('inspection.area.bulk-pass', [
            'session' => $this->session->id,
            'location' => $this->room->id,
        ]), ['targets_query' => 'loc:' . $this->room->id])
        ->assertForbidden();
});
