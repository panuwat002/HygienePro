<?php

/**
 * The money report prints ฿0.00 with total confidence.
 *
 * A row's loss is the corrective action's financial_loss when it is set, and
 * the checkpoint's default_cost_impact otherwise. No form in the application
 * writes either one - the checkpoint form has no cost field, and the only
 * assignment of financial_loss reads it back from the model it is saving. And
 * default_cost_impact is decimal DEFAULT 0, so the `?? 500` fallback in the
 * old formula could never fire: null was never the value, 0 was.
 *
 * So the page renders every finding at ฿0.00 and a grand total of ฿0.00, in
 * large red type, as though the month's defects had cost nothing. It has to
 * say which figures are real, which are estimates, and which were never
 * priced at all.
 */

use App\Models\Checkpoint;
use App\Models\CorrectiveAction;
use App\Models\Department;
use App\Models\Machine;
use App\Models\User;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->production = Department::create([
        'dept_name' => 'Production',
        'dept_code' => 'PD',
        'visibility_type' => 'isolated',
    ]);

    $this->qaDept = Department::create([
        'dept_name' => 'QA',
        'dept_code' => 'QA',
        'visibility_type' => 'isolated',
    ]);

    $this->admin = User::factory()->create([
        'department_id' => $this->qaDept->id,
        'role' => 'admin',
        'level' => 9,
    ]);

    $this->productionRoom = rdRoom($this->production->id, 'ห้องเจาะมะพร้าว');
    $this->qaRound = rdSession($this->qaDept->id);
});

function rdMoneyPage($test)
{
    return $test->actingAs($test->admin)
        ->get(route('reports.money', ['month' => now()->format('Y-m')]))
        ->assertOk();
}

it('names the owning department in the detail table, like the breakdown above it', function () {
    $checkpoint = Checkpoint::factory()->create(['title' => 'พื้นสะอาด', 'type' => 'area']);

    rdFail($this->qaRound, $checkpoint, [
        'location_id' => $this->productionRoom->id,
        'inspected_at' => now(),
    ]);

    $detail = Str::after(rdMoneyPage($this)->getContent(), '<!-- Detail Logs Table -->');

    expect($detail)->toContain('Production');
    expect($detail)->not->toContain('QA');
});

it('says a finding was never priced instead of calling it zero baht', function () {
    // default_cost_impact is 0 and no corrective action carries a loss.
    $checkpoint = Checkpoint::factory()->create(['title' => 'พื้นสะอาด']);

    rdFail($this->qaRound, $checkpoint, [
        'location_id' => $this->productionRoom->id,
        'inspected_at' => now(),
    ]);

    rdMoneyPage($this)
        ->assertSee('ยังไม่ได้กำหนดมูลค่า')
        ->assertSee('ยังไม่ได้ตั้งมูลค่าความเสียหาย');
});

it('tells a recorded loss apart from one estimated off the checkpoint', function () {
    $priced = Checkpoint::factory()->create(['title' => 'จุดตรวจมีราคาตั้งไว้', 'default_cost_impact' => 300]);
    $plain = Checkpoint::factory()->create(['title' => 'จุดตรวจที่กรอกค่าเสียหายจริง']);

    rdFail($this->qaRound, $priced, [
        'location_id' => $this->productionRoom->id,
        'inspected_at' => now(),
    ]);

    $realLog = rdFail($this->qaRound, $plain, [
        'location_id' => $this->productionRoom->id,
        'inspected_at' => now(),
    ]);

    CorrectiveAction::create([
        'inspection_log_id' => $realLog->id,
        'status' => 'closed',
        'escalated_by' => $this->admin->id,
        'financial_loss' => 1500,
    ]);

    $response = rdMoneyPage($this)
        ->assertSee('บันทึกจริง')
        ->assertSee('ประเมินจากจุดตรวจ');

    expect((float) $response->viewData('recordedLoss'))->toBe(1500.0);
    expect((float) $response->viewData('estimatedLoss'))->toBe(300.0);
    expect((float) $response->viewData('totalLoss'))->toBe(1800.0);
});

it('puts the most expensive finding at the top', function () {
    $cheap = Checkpoint::factory()->create(['title' => 'ของถูก', 'default_cost_impact' => 100]);
    $dear = Checkpoint::factory()->create(['title' => 'ของแพง', 'default_cost_impact' => 9000]);

    rdFail($this->qaRound, $cheap, ['location_id' => $this->productionRoom->id, 'inspected_at' => now()]);
    rdFail($this->qaRound, $dear, ['location_id' => $this->productionRoom->id, 'inspected_at' => now()]);

    $logs = rdMoneyPage($this)->viewData('logs');

    expect($logs->first()->checkpoint->title)->toBe('ของแพง');
    expect((float) $logs->first()->loss_amount)->toBe(9000.0);
});

it('computes a row loss once, in the controller, not again in the view', function () {
    $checkpoint = Checkpoint::factory()->create(['default_cost_impact' => 250]);
    $machine = Machine::create(['location_id' => $this->productionRoom->id, 'name' => 'เครื่อง 1']);

    rdFail($this->qaRound, $checkpoint, ['machine_id' => $machine->id, 'inspected_at' => now()]);

    expect((float) rdMoneyPage($this)->viewData('logs')->first()->loss_amount)->toBe(250.0);

    // The formula lived in the controller, the page and the PDF at once. Three
    // copies of one rule is how two of them end up disagreeing.
    $view = file_get_contents(resource_path('views/reports/money.blade.php'));
    expect($view)->not->toContain('default_cost_impact');
});

it('still renders the PDF, with the same figures as the screen', function () {
    $checkpoint = Checkpoint::factory()->create(['title' => 'พื้นสะอาด', 'default_cost_impact' => 750]);

    rdFail($this->qaRound, $checkpoint, [
        'location_id' => $this->productionRoom->id,
        'inspected_at' => now(),
    ]);

    // Nothing priced, to exercise the caveat branch as well.
    rdFail($this->qaRound, Checkpoint::factory()->create(), [
        'location_id' => $this->productionRoom->id,
        'inspected_at' => now(),
    ]);

    $this->actingAs($this->admin)
        ->get(route('reports.money.pdf', ['month' => now()->format('Y-m')]))
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf');

    // The sheet reads its figures from the controller too, rather than
    // working them out a second time and drifting from the screen.
    $pdfView = file_get_contents(resource_path('views/reports/pdf/money_summary.blade.php'));
    expect($pdfView)->not->toContain('default_cost_impact');
    expect($pdfView)->not->toContain('session->department');
});
