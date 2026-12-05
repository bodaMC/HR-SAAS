<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\WorkPolicies\WorkPolicyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Phase 3.6 Work Policies. Thin: the service validates, authorizes under the tenant lock and audits. Tenant comes only from the signed-in user. */
class WorkPolicyController extends Controller
{
    public function __construct(private WorkPolicyService $svc) {}

    private function body(Request $r): array
    {
        return $r->json()->all();
    }

    public function schedules(Request $r): JsonResponse
    {
        return response()->json($this->svc->schedules($r->user()));
    }

    public function createSchedule(Request $r): JsonResponse
    {
        return response()->json(['data' => ['id' => $this->svc->saveSchedule($r->user(), null, $this->body($r))]], 201);
    }

    public function updateSchedule(Request $r, int $id): JsonResponse
    {
        return response()->json(['data' => ['id' => $this->svc->saveSchedule($r->user(), $id, $this->body($r))]]);
    }

    public function policies(Request $r, string $type): JsonResponse
    {
        return response()->json($this->svc->policyVersions($r->user(), $type));
    }

    public function savePolicy(Request $r, string $type): JsonResponse
    {
        return response()->json(['data' => ['id' => $this->svc->savePolicyVersion($r->user(), $type, $this->body($r))]], 201);
    }

    public function changePolicy(Request $r, string $type, int $id, string $action): JsonResponse
    {
        $this->svc->changePolicy($r->user(), $type, $id, $action, $this->body($r));

        return response()->json(['data' => ['ok' => true]]);
    }

    public function assignments(Request $r): JsonResponse
    {
        return response()->json($this->svc->assignments($r->user(), $r->query('employee_id') ? (int) $r->query('employee_id') : null, (string) $r->query('q', ''), (int) $r->query('page', 1), (int) $r->query('per_page', 25)));
    }

    public function assign(Request $r): JsonResponse
    {
        return response()->json(['data' => ['ids' => $this->svc->assign($r->user(), $this->body($r))]], 201);
    }

    public function endAssignment(Request $r, int $id): JsonResponse
    {
        $this->svc->endAssignment($r->user(), $id, $this->body($r));

        return response()->json(['data' => ['ok' => true]]);
    }

    public function cancelAssignment(Request $r, int $id): JsonResponse
    {
        $this->svc->cancel($r->user(), 'assignment', $id, $this->body($r));

        return response()->json(['data' => ['ok' => true]]);
    }

    public function cancelPaymentBasis(Request $r, int $employee, int $id): JsonResponse
    {
        $this->svc->cancel($r->user(), 'basis', $id, $this->body($r), $employee);

        return response()->json(['data' => ['ok' => true]]);
    }

    public function cancelMultiplier(Request $r, int $employee, int $id): JsonResponse
    {
        $this->svc->cancel($r->user(), 'multiplier', $id, $this->body($r), $employee);

        return response()->json(['data' => ['ok' => true]]);
    }

    public function context(Request $r): JsonResponse
    {
        return response()->json($this->svc->context($r->user()));
    }

    public function settings(Request $r, int $employee): JsonResponse
    {
        return response()->json($this->svc->employeeSettings($r->user(), $employee));
    }

    public function paymentBasis(Request $r, int $employee): JsonResponse
    {
        return response()->json(['data' => ['id' => $this->svc->setPaymentBasis($r->user(), $employee, $this->body($r))]], 201);
    }

    public function multiplier(Request $r, int $employee): JsonResponse
    {
        return response()->json(['data' => ['id' => $this->svc->setMultiplier($r->user(), $employee, $this->body($r))]], 201);
    }

    public function holidays(Request $r): JsonResponse
    {
        return response()->json($this->svc->holidays($r->user()));
    }

    public function createHoliday(Request $r): JsonResponse
    {
        return response()->json(['data' => ['id' => $this->svc->saveHoliday($r->user(), null, $this->body($r))]], 201);
    }

    public function updateHoliday(Request $r, int $id): JsonResponse
    {
        return response()->json(['data' => ['id' => $this->svc->saveHoliday($r->user(), $id, $this->body($r))]]);
    }

    public function ramadanReadiness(Request $r): JsonResponse
    {
        return response()->json($this->svc->ramadanReadiness($r->user()));
    }

    public function ramadanImpact(Request $r): JsonResponse
    {
        return response()->json($this->svc->ramadanImpact($r->user(), $this->body($r)));
    }

    public function employees(Request $r): JsonResponse
    {
        return response()->json($this->svc->employeeOptions($r->user(), (string) $r->query('q', '')));
    }

    public function resolve(Request $r): JsonResponse
    {
        return response()->json($this->svc->resolve($r->user(), (int) $r->query('employee_id'), (string) $r->query('date')));
    }
}
