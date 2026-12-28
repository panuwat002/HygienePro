<?php

/**
 * An empty Chart.js canvas still draws its axes, so a panel with no data
 * rendered as a blank grid labelled 0 to 1 - indistinguishable from a chart
 * that failed to load. On a UAT box with little data that was four panels out
 * of four, and the reports page looked broken on arrival.
 */

use App\Models\Checkpoint;
use App\Models\Department;
use App\Models\Employee;
use App\Models\User;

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

    $this->qaSupervisor = User::factory()->create([
        'department_id' => $this->qaDept->id,
        'role' => 'supervisor',
        'level' => 4,
    ]);
});

it('says a panel is empty rather than drawing a blank chart', function () {
    $this->actingAs($this->qaSupervisor)
        ->get(route('reports.index'))
        ->assertOk()
        ->assertDontSee('id="areaChart"', false)
        ->assertDontSee('id="personnelChart"', false)
        ->assertSee('ยังไม่มีพื้นที่ที่พบปัญหาซ้ำใน 30 วันล่าสุด')
        ->assertSee('ยังไม่มีพนักงานที่พบปัญหาซ้ำใน 30 วันล่าสุด');
});

it('draws the area chart once there is something to draw', function () {
    $checkpoint = Checkpoint::factory()->create(['type' => 'area']);

    // In the viewer's own department: the reports index scopes an isolated
    // department to its own rounds, and QA is isolated here.
    rdFail(rdSession($this->qaDept->id), $checkpoint, [
        'location_id' => rdRoom($this->qaDept->id, 'ห้องเจาะมะพร้าว')->id,
    ]);

    $this->actingAs($this->qaSupervisor)
        ->get(route('reports.index'))
        ->assertOk()
        ->assertSee('id="areaChart"', false)
        ->assertDontSee('ยังไม่มีพื้นที่ที่พบปัญหาซ้ำใน 30 วันล่าสุด');
});

it('draws the personnel chart once there is something to draw', function () {
    $checkpoint = Checkpoint::factory()->create(['type' => 'person']);
    $employee = Employee::factory()->create(['department_id' => $this->qaDept->id]);

    rdFail(rdSession($this->qaDept->id), $checkpoint, ['employee_id' => $employee->id]);

    $this->actingAs($this->qaSupervisor)
        ->get(route('reports.index'))
        ->assertOk()
        ->assertSee('id="personnelChart"', false)
        ->assertDontSee('ยังไม่มีพนักงานที่พบปัญหาซ้ำใน 30 วันล่าสุด');
});

it('gives ปัญหาซ้ำซาก a card of its own, not a second button on another report', function () {
    $response = $this->actingAs($this->qaSupervisor)
        ->get(route('reports.index'))
        ->assertOk()
        ->assertSee('ปัญหาซ้ำซาก')
        ->assertSee(route('reports.repeat-defects'));

    // Every card in the hub carries exactly one call to action. The repeat
    // report was briefly a second button inside Top Offenders, which is a
    // different report and left that card alone with two.
    $offendersCard = \Illuminate\Support\Str::between(
        $response->getContent(),
        '<!-- 4. Top Offenders Card -->',
        '<!-- 5. Repeat Defects Card -->'
    );

    expect(substr_count($offendersCard, '<a href='))->toBe(1);
    expect($offendersCard)->not->toContain(route('reports.repeat-defects'));
});
