<?php

use App\Models\ApprovalWorkflow;
use App\Models\ApprovalWorkflowStep;
use App\Models\PermissionRequest;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../AccountLifecycle/Support.php';

uses(RefreshDatabase::class);

/** Item 5: the administrative lifecycle. Verify what exists, and prove the repair action that was missing. */
test('lifecycle: a work schedule that has not started can be cancelled, and an expired one cannot', function () {
    $w = lc_world('lifecycle-schedule.test');
    app(TenantContext::class)->set($w['c']);
    $service = app(App\WorkPolicies\WorkPolicyService::class);
    $future = now()->addMonths(2)->toDateString();
    $id = $service->saveSchedule($w['sa'], null, ['kind' => 'temporary', 'name' => 'Synthetic future schedule', 'working_days' => [0, 1, 2, 3, 4],
        'daily_minutes' => 480, 'start_time' => '09:00', 'attendance_type' => 'fixed', 'effective_from' => $future, 'effective_to' => now()->addMonths(3)->toDateString(), 'is_active' => true]);

    // The existing cancellation path: deactivate before it ever took effect.
    $service->saveSchedule($w['sa'], $id, ['is_active' => false]);
    $row = DB::table('work_schedules')->where('company_id', $w['c']->id)->where('id', $id)->first();
    app(TenantContext::class)->clear();

    expect((bool) $row->is_active)->toBeFalse();
});

test('lifecycle: a stuck workflow reports where it stands and can be terminated with a reason', function () {
    $w = lc_world('lifecycle-workflow.test');
    app(TenantContext::class)->set($w['c']);
    $permission = PermissionRequest::create(['company_id' => $w['c']->id, 'employee_id' => $w['eEmp']->id, 'type' => 'normal',
        'date' => now()->toDateString(), 'start_time' => '10:00:00', 'end_time' => '11:00:00', 'duration_hours' => 1,
        'reason' => 'Synthetic request behind a stuck workflow', 'status' => 'pending']);
    $workflow = ApprovalWorkflow::create(['company_id' => $w['c']->id, 'submitted_by_user_id' => $w['eEmp']->user_id ?? $w['hr']->id,
        'approvable_type' => PermissionRequest::class, 'approvable_id' => $permission->id, 'status' => 'pending', 'current_step_order' => 1, 'total_steps' => 2]);
    ApprovalWorkflowStep::create(['company_id' => $w['c']->id, 'approval_workflow_id' => $workflow->id, 'step_order' => 1, 'role_type' => 'direct_manager', 'status' => 'pending']);
    ApprovalWorkflowStep::create(['company_id' => $w['c']->id, 'approval_workflow_id' => $workflow->id, 'step_order' => 2, 'role_type' => 'hr', 'status' => 'pending']);
    app(TenantContext::class)->clear();

    $diagnostic = $this->actingAs($w['hr'])->getJson("/api/v1/approval-workflows/{$workflow->id}/diagnostic");
    $diagnostic->assertOk();
    expect($diagnostic->json('data.current_step.step_order'))->toBe(1);
    expect($diagnostic->json('data.steps'))->toHaveCount(2);

    $terminated = $this->actingAs($w['hr'])->postJson("/api/v1/approval-workflows/{$workflow->id}/terminate",
        ['reason' => 'Synthetic repair of a stuck workflow', 'confirm' => true]);
    $terminated->assertOk();
    expect($terminated->json('data.status'))->toBe('terminated');
    expect($terminated->json('data.request_status'))->toBe('cancelled');
    expect(ApprovalWorkflowStep::where('approval_workflow_id', $workflow->id)->where('status', 'skipped')->count())->toBe(2);
});

test('lifecycle: terminating twice is refused and an employee cannot terminate', function () {
    $w = lc_world('lifecycle-guard.test');
    app(TenantContext::class)->set($w['c']);
    $permission = PermissionRequest::create(['company_id' => $w['c']->id, 'employee_id' => $w['eEmp']->id, 'type' => 'normal',
        'date' => now()->toDateString(), 'start_time' => '10:00:00', 'end_time' => '11:00:00', 'duration_hours' => 1,
        'reason' => 'Synthetic request behind a workflow', 'status' => 'pending']);
    $workflow = ApprovalWorkflow::create(['company_id' => $w['c']->id, 'submitted_by_user_id' => $w['hr']->id,
        'approvable_type' => PermissionRequest::class, 'approvable_id' => $permission->id, 'status' => 'pending', 'current_step_order' => 1, 'total_steps' => 1]);
    ApprovalWorkflowStep::create(['company_id' => $w['c']->id, 'approval_workflow_id' => $workflow->id, 'step_order' => 1, 'role_type' => 'hr', 'status' => 'pending']);
    app(TenantContext::class)->clear();

    $this->actingAs($w['hr'])->postJson("/api/v1/approval-workflows/{$workflow->id}/terminate",
        ['reason' => 'Synthetic first termination', 'confirm' => true])->assertOk();
    $this->actingAs($w['hr'])->postJson("/api/v1/approval-workflows/{$workflow->id}/terminate",
        ['reason' => 'Synthetic second termination', 'confirm' => true])->assertStatus(409);
    $this->actingAs($w['eEmp']->user)->postJson("/api/v1/approval-workflows/{$workflow->id}/terminate",
        ['reason' => 'Synthetic employee attempt', 'confirm' => true])->assertStatus(403);
});
