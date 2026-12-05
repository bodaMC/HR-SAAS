<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Compensatory\AccrueCompensatoryTimeRequest;
use App\Http\Requests\Api\V1\Compensatory\ConvertCompensatoryTimeRequest;
use App\Http\Resources\Api\V1\CompensatoryBalanceResource;
use App\Http\Resources\Api\V1\CompensatoryConversionResource;
use App\Models\Company;
use App\Models\CompensatoryBalance;
use App\Models\CompensatoryLog;
use App\Models\Employee;
use App\Organization\OrgService;
use App\Services\Audit\AuditLogger;
use App\Services\Compensatory\CompensatoryConversionService;
use App\Services\Leave\WorkedTimeCreditService;
use App\WorkPolicies\BalancePolicyService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class CompensatoryTimeController extends Controller
{
    public function __construct(
        protected CompensatoryConversionService $conversionService,
        protected AuditLogger $auditLogger
    ) {}

    /**
     * Get compensatory balance and history for an employee.
     */
    public function getBalance(Request $request): JsonResponse
    {
        $user = $request->user();
        $employeeId = $request->integer('employee_id', $user->employee?->id ?? 0);
        $employee = Employee::findOrFail($employeeId);

        $this->authorize('view', [CompensatoryBalance::class, $employee]);

        $balance = CompensatoryBalance::firstOrCreate(
            ['company_id' => $employee->company_id, 'employee_id' => $employee->id],
            [
                'total_earned_hours' => 0.00,
                'used_as_permission_hours' => 0.00,
                'converted_to_leave_hours' => 0.00,
            ]
        );

        $balance->load(['employee']);

        return response()->json([
            'balance' => new CompensatoryBalanceResource($balance),
        ]);
    }

    /**
     * Accrue compensatory overtime hours for an employee (HR/Admin only).
     */
    public function accrue(AccrueCompensatoryTimeRequest $request): JsonResponse
    {
        $this->authorize('manage', CompensatoryBalance::class);

        $employee = Employee::findOrFail($request->integer('employee_id'));
        $hours = (float) $request->input('hours');
        $overtimeDate = $request->filled('overtime_date') ? Carbon::parse($request->string('overtime_date')) : null;
        $reason = $request->string('reason')->toString();
        $user = $request->user();

        $date = $overtimeDate?->toDateString() ?? OrgService::today($employee->company_id);
        $policies = app(BalancePolicyService::class);
        if ($policies->requiresPolicy($employee->company_id, $date) || $policies->requiresPolicy($employee->company_id, OrgService::today($employee->company_id))) {
            $data = $request->validate(['source_reference' => ['required', 'string'], 'evidence' => ['required', 'string'], 'confirmed_unpaid' => ['required', 'accepted']]);
            abort_unless(abs($hours * 60 - round($hours * 60)) < 0.000001, 422);
            $result = app(WorkedTimeCreditService::class)->credit($employee, $user, $data + ['target' => 'compensatory', 'worked_minutes' => (int) round($hours * 60), 'effective_date' => $date, 'reason' => $reason, 'confirm' => true]);

            return response()->json(['data' => $result], 201);
        }
        $balance = DB::transaction(function () use ($employee, $hours, $reason, $user, $request, $policies, $date) {
            Company::withoutGlobalScopes()->whereKey($employee->company_id)->lockForUpdate()->firstOrFail();
            Employee::where('company_id', $employee->company_id)->whereKey($employee->id)->lockForUpdate()->firstOrFail();
            abort_if($policies->requiresPolicy($employee->company_id, $date)
                || $policies->requiresPolicy($employee->company_id, OrgService::today($employee->company_id)),
                409, 'An effective balance policy now requires reviewed worked-time credit.');
            $compBalance = CompensatoryBalance::firstOrCreate(
                ['company_id' => $employee->company_id, 'employee_id' => $employee->id],
                [
                    'total_earned_hours' => 0.00,
                    'used_as_permission_hours' => 0.00,
                    'converted_to_leave_hours' => 0.00,
                ]
            );

            $compBalance->total_earned_hours = bcadd((string) $compBalance->total_earned_hours, bcadd((string) $request->input('hours'), '0', 12), 12);
            $compBalance->save();

            CompensatoryLog::create([
                'company_id' => $employee->company_id,
                'employee_id' => $employee->id,
                'type' => 'accrual',
                'hours' => $hours,
                'notes' => $reason,
                'recorded_by_user_id' => $user->id,
            ]);

            $this->auditLogger->log('accrue_compensatory_time', $compBalance, null, [
                'employee_id' => $employee->id,
                'hours' => $hours,
                'reason' => $reason,
            ]);

            return $compBalance;
        });

        return (new CompensatoryBalanceResource($balance->load('employee')))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * Convert compensatory hours into Annual Leave Days (HR/Admin only).
     * Conversion rule: standard daily hours (default 9h) → 1 Annual Leave Day.
     * This is NEVER automated; always a manual HR action.
     */
    public function convert(ConvertCompensatoryTimeRequest $request): JsonResponse
    {
        $this->authorize('manage', CompensatoryBalance::class);

        $employee = Employee::findOrFail($request->integer('employee_id'));
        $year = $request->integer('year', (int) date('Y'));
        $user = $request->user();

        $customThreshold = $request->filled('custom_hours_threshold')
            ? (float) $request->input('custom_hours_threshold')
            : null;

        // Call the service once per standard-day threshold (default 9h per day)
        $conversion = $this->conversionService->convertHoursToLeaveDay($employee, $year, $user, $customThreshold, $request->input('source_key'), $request->input('notes'));

        $this->auditLogger->log('convert_compensatory_to_leave', $conversion, null, $conversion->toArray());

        return response()->json([
            'message' => "Successfully converted {$conversion->hours_converted}h compensatory time into {$conversion->leave_days_added} Annual Leave day(s).",
            'conversion' => new CompensatoryConversionResource($conversion->load('actionedBy')),
            'balance' => new CompensatoryBalanceResource($employee->fresh()->compensatoryBalance->load('employee')),
        ]);
    }

    /**
     * UAT-09 (owner decision): the HR conversion screen reads the ratio in force, the balance, the annual impact and
     * the history in one place.
     */
    public function conversions(Request $request): JsonResponse
    {
        $user = $request->user();
        $canManage = $user->can('manage', CompensatoryBalance::class);
        if (! $request->filled('employee_id') && ! $user->employee) {
            return response()->json(['employee_id' => null, 'can_manage' => $canManage, 'history' => []]);
        }
        $employee = $this->resolveEmployee($request);
        $this->authorize('view', [CompensatoryBalance::class, $employee]);
        $year = $request->integer('year', (int) date('Y'));
        $ratio = $this->conversionService->ratio($employee);
        $preview = $this->conversionService->previewConversion($employee, $year, 1);

        return response()->json(['employee_id' => $employee->id, 'year' => $year, 'ratio' => $ratio,
            'available_hours' => $preview['available_hours'], 'annual_before' => $preview['annual_before'],
            'history' => $this->conversionService->history($employee, $year),
            'can_manage' => $user->can('manage', CompensatoryBalance::class)]);
    }

    /** UAT-09: the impact of converting this many days, before anything is written. */
    public function previewConversion(Request $request): JsonResponse
    {
        $employee = $this->resolveEmployee($request);
        $this->authorize('manage', CompensatoryBalance::class);
        $data = validator($request->all(), ['days' => ['required', 'integer', 'min:1', 'max:60'], 'year' => ['required', 'integer', 'between:2000,2100']])->validate();

        return response()->json(['data' => $this->conversionService->previewConversion($employee, (int) $data['year'], (int) $data['days'])]);
    }

    /** UAT-09: convert whole days into annual leave, after the preview was confirmed. */
    public function convertDays(Request $request): JsonResponse
    {
        $employee = $this->resolveEmployee($request);
        $this->authorize('manage', CompensatoryBalance::class);
        $data = validator($request->all(), ['days' => ['required', 'integer', 'min:1', 'max:60'], 'year' => ['required', 'integer', 'between:2000,2100'],
            'source_key' => ['required', 'uuid'], 'reason' => ['required', 'string', 'min:5', 'max:1000'], 'confirm' => ['accepted'],
            'preview_fingerprint' => ['required', 'string', 'size:64']])->validate();
        // The service owns the guard: it refuses what the balance cannot cover, and it returns the days an identical
        // request already posted instead of refusing a legitimate retry.
        $conversions = $this->conversionService->convertDays($employee, (int) $data['year'], $request->user(), (int) $data['days'], $data['source_key'], $data['reason'], $data['preview_fingerprint']);
        foreach ($conversions as $conversion) {
            $this->auditLogger->log('convert_compensatory_to_leave', $conversion, null, $conversion->toArray());
        }

        return response()->json(['converted' => count($conversions), 'days' => (string) $data['days'],
            'history' => $this->conversionService->history($employee, (int) $data['year'])]);
    }

    /** UAT-09: safe reversal of one conversion. */
    public function reverseConversion(Request $request, int $conversion): JsonResponse
    {
        $employee = $this->resolveEmployee($request);
        $this->authorize('manage', CompensatoryBalance::class);
        $data = validator($request->all(), ['reason' => ['required', 'string', 'min:5', 'max:1000'], 'confirm' => ['accepted']])->validate();
        $result = $this->conversionService->reverseConversion($employee, $conversion, $request->user(), $data['reason']);
        $this->auditLogger->log('reverse_compensatory_conversion', $employee, null, $result);

        return response()->json(['data' => $result, 'history' => $this->conversionService->history($employee, (int) date('Y'))]);
    }

    private function resolveEmployee(Request $request): Employee
    {
        $user = $request->user();
        $employeeId = $request->integer('employee_id', $user->employee?->id ?? 0);
        $employee = Employee::findOrFail($employeeId);
        abort_unless($employee->company_id === $user->company_id, 404);

        return $employee;
    }
}
