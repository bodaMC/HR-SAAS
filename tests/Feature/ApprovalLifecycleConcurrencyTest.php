<?php

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\CompensatoryBalance;
use App\Models\PermissionRequest;
use App\Services\Workflow\ApprovalWorkflowGenerator;
use App\Services\Workflow\ApprovalWorkflowTransitionService;
use App\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/AccountLifecycle/Support.php';

uses(DatabaseTruncation::class);

test('independent postgres connections serialize competing lifecycle actions', function (bool $cancelFirst) {
    if (DB::connection()->getDriverName() !== 'pgsql') {
        $this->markTestSkipped('Requires independent PostgreSQL row locks.');
    }
    $company = Company::factory()->create();
    [$owner] = lc_user($company);
    [$reviewer] = lc_user($company, 'sysadmin');
    $employee = lc_emp($company, ['user_id' => $owner->id]);
    app(TenantContext::class)->set($company);
    $request = PermissionRequest::factory()->create(['employee_id' => $employee->id, 'type' => 'deduction']);
    $workflow = app(ApprovalWorkflowGenerator::class)->generateForPermission($request, $owner);
    $step = $workflow->currentStep();

    if ($cancelFirst) {
        $balance = CompensatoryBalance::create(['employee_id' => $employee->id, 'total_earned_hours' => 12, 'used_as_permission_hours' => 3]);
        $request->type = 'compensatory';
        $request->balance_postings = [];
        $request->save();
        foreach ($workflow->steps as $pending) {
            app(ApprovalWorkflowTransitionService::class)->decide($pending, $reviewer, 'approved', null, true);
        }
        expect((float) $balance->fresh()->used_as_permission_hours)->toBe(5.0);
    }
    $primary = DB::getDefaultConnection();
    config(['database.connections.competing' => config("database.connections.$primary")]);
    $competing = DB::connection('competing');
    expect($competing->selectOne('select current_database() as db')->db)->toBe(DB::connection()->getDatabaseName());
    $competing->statement("set lock_timeout = '250ms'");
    $service = app(ApprovalWorkflowTransitionService::class);
    DB::transaction(function () use ($service, $step, $reviewer, $request, $primary, $cancelFirst) {
        if ($cancelFirst) {
            $service->cancel($request, $reviewer, 'Documented concurrent administrative cancellation');
        } else {
            $service->decide($step, $reviewer, 'rejected', null, true);
        }
        DB::setDefaultConnection('competing');
        try {
            $contested = PermissionRequest::findOrFail($request->id);
            expect($contested->status)->toBe($cancelFirst ? 'approved' : 'pending');
            try {
                $service->cancel($contested, $reviewer, 'Documented concurrent administrative cancellation');
                $this->fail('The competing cancellation crossed the decision lock.');
            } catch (QueryException $e) {
                // R4: the refusal is a PostgreSQL lock_not_available (55P03). Any other driver error is reported with its
                // own class and message so a failure in another environment is diagnosable instead of mysterious.
                expect($e->getCode())->toBe('55P03', 'Competing write was refused with '.get_class($e).' code '.$e->getCode().': '.$e->getMessage());
            }
        } finally {
            DB::setDefaultConnection($primary);
        }
    });
    if ($cancelFirst) {
        expect((float) $balance->fresh()->used_as_permission_hours)->toBe(3.0);
    }
    expect($request->fresh()->status)->toBe($cancelFirst ? 'cancelled' : 'rejected')
        ->and(AuditLog::where('action', 'workflow.step.exceptional_rejected')->count())->toBe($cancelFirst ? 0 : 1)
        ->and(AuditLog::where('action', 'workflow.request.cancelled')->count())->toBe($cancelFirst ? 1 : 0);
    DB::disconnect('competing');
})->with([false, true]);
