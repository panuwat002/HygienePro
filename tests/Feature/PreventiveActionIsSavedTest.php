<?php

/**
 * The resolve form requires "ระบุวิธีป้องกันไม่ให้เกิดปัญหานี้ซ้ำ" and
 * CorrectiveActionController::resolve() passes it to update() - but
 * preventive_action was never listed in CorrectiveAction::$fillable, so mass
 * assignment dropped it silently on every fix anyone has ever recorded.
 *
 * Nothing complained because the two places that print it
 * (corrective/index.blade.php:330 and :454) test it first, so the page simply
 * never showed a preventive action. Found while building the ปัญหาซ้ำซาก
 * drill-down, whose whole purpose is to show what was tried last time.
 */

use App\Models\CorrectiveAction;
use App\Models\Department;
use App\Models\InspectionLog;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

it('saves the preventive action the resolve form requires', function () {
    Storage::fake('public');

    $department = Department::create([
        'dept_name' => 'Production',
        'dept_code' => 'PD',
        'visibility_type' => 'isolated',
    ]);

    $resolver = User::factory()->create([
        'department_id' => $department->id,
        'role' => 'supervisor',
        'level' => 4,
    ]);

    $log = InspectionLog::factory()->create();

    $action = CorrectiveAction::create([
        'inspection_log_id' => $log->id,
        'status' => 'open',
        'escalated_by' => $resolver->id,
        'assigned_to' => $resolver->id,
    ]);

    $this->actingAs($resolver)
        ->post(route('corrective.resolve'), [
            'action_id' => $action->id,
            'action_taken' => 'เปลี่ยนข้อต่อใหม่',
            'preventive_action' => 'ตรวจข้อต่อทุกสัปดาห์',
            'proof_image' => UploadedFile::fake()->image('proof.jpg'),
        ])
        ->assertRedirect();

    expect($action->fresh()->preventive_action)->toBe('ตรวจข้อต่อทุกสัปดาห์');
});

it('keeps showing the preventive action on the corrective action page', function () {
    $department = Department::create([
        'dept_name' => 'Production',
        'dept_code' => 'PD',
        'visibility_type' => 'isolated',
    ]);

    $head = User::factory()->create([
        'department_id' => $department->id,
        'role' => 'supervisor',
        'level' => 4,
    ]);

    $log = InspectionLog::factory()->create();

    CorrectiveAction::create([
        'inspection_log_id' => $log->id,
        'status' => 'resolved',
        'escalated_by' => $head->id,
        'assigned_to' => $head->id,
        'action_taken' => 'เปลี่ยนข้อต่อใหม่',
        'preventive_action' => 'ตรวจข้อต่อทุกสัปดาห์',
    ]);

    $this->actingAs($head)
        ->get(route('corrective.index'))
        ->assertOk()
        ->assertSee('ตรวจข้อต่อทุกสัปดาห์');
});
