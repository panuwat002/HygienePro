<?php

/**
 * The money report could only ever print ฿0.00, because nothing in the
 * application wrote a cost. checkpoints.default_cost_impact existed as a
 * column and was listed as fillable, but no form carried a field for it.
 *
 * This is that field: a standing cost per checkpoint, set once, used for every
 * finding against it that nobody has priced individually.
 */

use App\Models\Checkpoint;
use App\Models\Department;
use App\Models\User;

beforeEach(function () {
    $this->qaDept = Department::create([
        'dept_name' => 'QA',
        'dept_code' => 'QA',
        'visibility_type' => 'isolated',
    ]);

    // Passes can:manage-master-data.
    $this->qaSupervisor = User::factory()->create([
        'department_id' => $this->qaDept->id,
        'role' => 'supervisor',
        'level' => 4,
    ]);
});

it('offers the cost field on the create form', function () {
    $this->actingAs($this->qaSupervisor)
        ->get(route('checkpoints.create'))
        ->assertOk()
        ->assertSee('name="default_cost_impact"', false)
        ->assertSee('มูลค่าความเสียหายมาตรฐาน');
});

it('saves the cost when a checkpoint is created', function () {
    $this->actingAs($this->qaSupervisor)
        ->post(route('checkpoints.store'), [
            'title' => 'พื้นสะอาด ไม่มีน้ำขัง',
            'default_cost_impact' => '1250.50',
        ])
        ->assertRedirect(route('checkpoints.index'));

    expect((float) Checkpoint::where('title', 'พื้นสะอาด ไม่มีน้ำขัง')->first()->default_cost_impact)
        ->toBe(1250.50);
});

it('shows the current cost on the edit form', function () {
    $checkpoint = Checkpoint::factory()->create(['default_cost_impact' => 800]);

    $this->actingAs($this->qaSupervisor)
        ->get(route('checkpoints.edit', $checkpoint))
        ->assertOk()
        ->assertSee('name="default_cost_impact"', false)
        ->assertSee('800.00');
});

it('updates the cost', function () {
    $checkpoint = Checkpoint::factory()->create(['default_cost_impact' => 800]);

    $this->actingAs($this->qaSupervisor)
        ->put(route('checkpoints.update', $checkpoint), [
            'title' => $checkpoint->title,
            'default_cost_impact' => '2000',
        ])
        ->assertRedirect(route('checkpoints.index'));

    expect((float) $checkpoint->fresh()->default_cost_impact)->toBe(2000.0);
});

it('treats a blank cost as not priced rather than failing', function () {
    // The field is optional. Leaving it empty must store 0 - "nobody has said"
    // - not reject the form and not write an empty string into a decimal.
    $this->actingAs($this->qaSupervisor)
        ->post(route('checkpoints.store'), [
            'title' => 'จุดตรวจที่ยังไม่ตั้งราคา',
            'default_cost_impact' => '',
        ])
        ->assertRedirect(route('checkpoints.index'))
        ->assertSessionHasNoErrors();

    expect((float) Checkpoint::where('title', 'จุดตรวจที่ยังไม่ตั้งราคา')->first()->default_cost_impact)
        ->toBe(0.0);
});

it('refuses a negative cost', function () {
    $this->actingAs($this->qaSupervisor)
        ->post(route('checkpoints.store'), [
            'title' => 'จุดตรวจติดลบ',
            'default_cost_impact' => '-50',
        ])
        ->assertSessionHasErrors('default_cost_impact');

    expect(Checkpoint::where('title', 'จุดตรวจติดลบ')->exists())->toBeFalse();
});

it('lists which checkpoints have a cost set and which do not', function () {
    Checkpoint::factory()->create(['title' => 'จุดตรวจตั้งราคาแล้ว', 'default_cost_impact' => 1500]);
    Checkpoint::factory()->create(['title' => 'จุดตรวจยังไม่ตั้ง', 'default_cost_impact' => 0]);

    $this->actingAs($this->qaSupervisor)
        ->get(route('checkpoints.index'))
        ->assertOk()
        ->assertSee('1,500.00')
        ->assertSee('ยังไม่ตั้ง');
});

it('reaches the money report: a priced checkpoint stops reading as zero baht', function () {
    $production = Department::create([
        'dept_name' => 'Production',
        'dept_code' => 'PD',
        'visibility_type' => 'isolated',
    ]);

    $admin = User::factory()->create([
        'department_id' => $this->qaDept->id,
        'role' => 'admin',
        'level' => 9,
    ]);

    $this->actingAs($this->qaSupervisor)
        ->post(route('checkpoints.store'), [
            'title' => 'พื้นสะอาด',
            'default_cost_impact' => '750',
        ])
        ->assertRedirect();

    $checkpoint = Checkpoint::where('title', 'พื้นสะอาด')->first();

    rdFail(rdSession($this->qaDept->id), $checkpoint, [
        'location_id' => rdRoom($production->id, 'ห้องเจาะมะพร้าว')->id,
        'inspected_at' => now(),
    ]);

    $response = $this->actingAs($admin)
        ->get(route('reports.money', ['month' => now()->format('Y-m')]))
        ->assertOk()
        ->assertSee('ประเมินจากจุดตรวจ')
        ->assertDontSee('ยังไม่ได้ตั้งมูลค่าความเสียหาย');

    expect((float) $response->viewData('totalLoss'))->toBe(750.0);
});
