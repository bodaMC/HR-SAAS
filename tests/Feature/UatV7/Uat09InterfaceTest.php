<?php

use App\Models\BalanceMovement;
use App\Models\BalancePolicy;
use App\Models\CompensatoryBalance;
use App\Models\CompensatoryConversion;
use App\Models\LeaveAllocation;
use App\Models\LeaveType;
use App\Models\PolicyPreset;
use App\Services\Compensatory\CompensatoryConversionService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

require_once __DIR__.'/../AccountLifecycle/Support.php';

uses(RefreshDatabase::class);

function u09_world(string $email, string $hours = '20'): array
{
    $w = lc_world($email);
    app(TenantContext::class)->set($w['c']);
    LeaveType::firstOrCreate(['code' => 'annual'], ['name' => 'Annual leave', 'is_active' => true]);
    CompensatoryBalance::create(['employee_id' => $w['eEmp']->id, 'total_earned_hours' => $hours, 'used_as_permission_hours' => 0,
        'converted_to_leave_hours' => 0, 'pending_permission_hours' => 0]);
    app(TenantContext::class)->clear();

    return $w;
}


/**
 * An active Misrconsult-style policy with the tenant conversion ratio set. This is the policy the owner means by
 * "an active Misrconsult-style policy": the ratio is a tenant value, not the scheduled workday.
 */
function u09_active_policy(int $companyId, int $minutes): BalancePolicy
{
    $rules = config('balance_presets.templates.misrconsult.rules');
    $rules['compensatory_conversion_minutes'] = $minutes;
    // The conversion needs an effective work schedule as well as a policy, exactly like a real tenant.
    \Illuminate\Support\Facades\DB::table('work_schedules')->insert([
        'uuid' => (string) Str::uuid(), 'company_id' => $companyId, 'name' => 'Misrconsult synthetic shift', 'kind' => 'standard',
        'is_default' => true, 'is_active' => true, 'working_days' => '[0,1,2,3,4]', 'daily_minutes' => 540, 'start_time' => '08:30',
        'effective_from' => '2026-01-01', 'created_by' => \App\Models\User::where('company_id', $companyId)->first()->id,
    ]);
    $preset = PolicyPreset::factory()->create(['key' => 'misrconsult', 'template_key' => 'misrconsult', 'rules' => $rules]);

    return BalancePolicy::factory()->create([
        'company_id' => $companyId, 'policy_preset_id' => $preset->id,
        'effective_from' => now()->startOfYear()->toDateString(), 'effective_to' => null, 'rules' => $rules,
    ]);
}

test('UAT-09: the interface reads the ratio in force and says where it comes from', function () {
    $w = u09_world('u09ratio.test');
    app(TenantContext::class)->set($w['c']);
    $ratio = app(CompensatoryConversionService::class)->ratio($w['eEmp']);
    app(TenantContext::class)->clear();

    // Without a tenant policy value the ratio is the effective scheduled workday, and it says so.
    expect($ratio['source'])->toBe('schedule');
    expect($ratio['hours'])->toBeGreaterThan(0);
    expect($ratio['minutes'])->toBe((int) round($ratio['hours'] * 60));
});

test('UAT-09: the preview states the hours needed and the annual impact before anything is written', function () {
    $w = u09_world('u09preview.test');
    app(TenantContext::class)->set($w['c']);
    $service = app(CompensatoryConversionService::class);
    $preview = $service->previewConversion($w['eEmp'], (int) now()->year, 2);
    app(TenantContext::class)->clear();

    expect($preview['blocked'])->toBe([]);
    expect(bccomp($preview['hours_needed'], bcmul((string) $preview['ratio']['hours'], '2', 12), 12))->toBe(0);
    expect(bccomp($preview['annual_after'], bcadd($preview['annual_before'], '2', 12), 12))->toBe(0);
    // Nothing was written by the preview.
    expect(CompensatoryConversion::count())->toBe(0);
});

test('UAT-09: converting days writes history and a reversal restores both balances', function () {
    $w = u09_world('u09convert.test');
    app(TenantContext::class)->set($w['c']);
    $service = app(CompensatoryConversionService::class);
    $conversions = $service->convertDays($w['eEmp'], (int) now()->year, $w['hr'], 2, (string) Str::uuid(), 'Synthetic conversion from the HR screen');
    $history = $service->history($w['eEmp'], (int) now()->year);
    $balanceAfter = CompensatoryBalance::where('employee_id', $w['eEmp']->id)->first();
    $annualAfter = LeaveAllocation::where('employee_id', $w['eEmp']->id)->first();
    $convertedHours = (string) $balanceAfter->converted_to_leave_hours;
    $convertedDays = (string) $annualAfter->converted_from_compensatory_days;

    $reversal = $service->reverseConversion($w['eEmp'], (int) $conversions[0]->id, $w['hr'], 'Synthetic reversal of one conversion');
    app(TenantContext::class)->clear();

    expect(count($conversions))->toBe(2);
    expect($history)->toHaveCount(2);
    expect($history[0]['can_reverse'])->toBeTrue();
    expect($reversal['reversed'])->toBeTrue();
    expect(bccomp((string) CompensatoryBalance::where('employee_id', $w['eEmp']->id)->first()->converted_to_leave_hours,
        bcsub($convertedHours, (string) $conversions[0]->hours_converted, 12), 12))->toBe(0);
    expect(bccomp((string) LeaveAllocation::where('employee_id', $w['eEmp']->id)->first()->converted_from_compensatory_days,
        bcsub($convertedDays, '1', 12), 12))->toBe(0);
    expect(CompensatoryConversion::find($conversions[0]->id)->reversed_at)->not->toBeNull();
});

test('UAT-09: a conversion cannot be reversed twice, and not once its days are used', function () {
    $w = u09_world('u09guard.test');
    app(TenantContext::class)->set($w['c']);
    $service = app(CompensatoryConversionService::class);
    $conversions = $service->convertDays($w['eEmp'], (int) now()->year, $w['hr'], 1, (string) Str::uuid(), 'Synthetic conversion for the reversal guards');
    $service->reverseConversion($w['eEmp'], (int) $conversions[0]->id, $w['hr'], 'Synthetic first reversal');

    $twice = null;
    try {
        $service->reverseConversion($w['eEmp'], (int) $conversions[0]->id, $w['hr'], 'Synthetic second reversal attempt');
    } catch (Symfony\Component\HttpKernel\Exception\HttpException $e) {
        $twice = $e->getStatusCode();
    }

    // A fresh conversion whose day has already been used cannot be reversed either.
    $second = $service->convertDays($w['eEmp'], (int) now()->year, $w['hr'], 1, (string) Str::uuid(), 'Synthetic conversion whose day will be used');
    $allocation = LeaveAllocation::where('employee_id', $w['eEmp']->id)->first();
    // The converted day has been consumed: nothing is left to give back.
    $allocation->update(['used_days' => bcadd((string) $allocation->allocated_days, (string) $allocation->converted_from_compensatory_days, 12)]);
    $used = null;
    try {
        $service->reverseConversion($w['eEmp'], (int) $second[0]->id, $w['hr'], 'Synthetic attempt to reverse a used day');
    } catch (Symfony\Component\HttpKernel\Exception\HttpException $e) {
        $used = $e->getStatusCode();
    }
    app(TenantContext::class)->clear();

    expect($twice)->toBe(409);
    expect($used)->toBe(409);
});

// ---- Findings 1-4 and the authorization decision (owner, 5 Dec 2026) ----

test('UAT-09 finding 1: the preview compares hours with hours, so a balance short by minutes is refused', function () {
    // 0.5 available hours against a 9-hour day: the old minutes-against-hours comparison passed this.
    $w = u09_world('u09minutes.test', '0.5');
    app(TenantContext::class)->set($w['c']);
    $preview = app(CompensatoryConversionService::class)->previewConversion($w['eEmp'], (int) now()->year, 1);
    app(TenantContext::class)->clear();

    expect(array_column($preview['blocked'], 'code'))->toContain('compensatory_balance_insufficient');
    expect(bccomp($preview['hours_needed'], (string) $preview['ratio']['hours'], 12))->toBe(0);
});

test('UAT-09 finding 2: a multi-day conversion passes its per-day source key through the policy UUID validation', function () {
    $w = u09_world('u09uuid.test', '40');
    app(TenantContext::class)->set($w['c']);
    // An active policy is what makes the key get validated as a UUID inside the conversion.
    u09_active_policy($w['c']->id, 540);
    $service = app(CompensatoryConversionService::class);
    $conversions = $service->convertDays($w['eEmp'], (int) now()->year, $w['hr'], 2, (string) Str::uuid(), 'Synthetic multi-day conversion under an active policy');
    $keys = App\Models\BalanceMovement::where('kind', 'compensatory_conversion')->pluck('source_key')->all();
    app(TenantContext::class)->clear();

    expect($conversions)->toHaveCount(2);
    foreach ($keys as $key) {
        // "conversion:<uuid>:annual" is the ledger key; the UUID part has to be a real UUID.
        $uuid = explode(':', $key)[1];
        expect(Illuminate\Support\Str::isUuid($uuid))->toBeTrue();
    }
});

test('UAT-09 finding 3: a multi-day conversion is one operation, and a retry does not convert twice', function () {
    $w = u09_world('u09atomic.test', '40');
    app(TenantContext::class)->set($w['c']);
    $service = app(CompensatoryConversionService::class);
    $key = (string) Str::uuid();
    $first = $service->convertDays($w['eEmp'], (int) now()->year, $w['hr'], 3, $key, 'Synthetic multi-day conversion');
    $afterFirst = (string) CompensatoryBalance::where('employee_id', $w['eEmp']->id)->first()->converted_to_leave_hours;
    $second = $service->convertDays($w['eEmp'], (int) now()->year, $w['hr'], 3, $key, 'Synthetic multi-day conversion');
    $afterSecond = (string) CompensatoryBalance::where('employee_id', $w['eEmp']->id)->first()->converted_to_leave_hours;
    app(TenantContext::class)->clear();

    expect($first)->toHaveCount(3);
    expect($second)->toHaveCount(3);
    expect($second[0]->id)->toBe($first[0]->id);
    expect(bccomp($afterFirst, $afterSecond, 12))->toBe(0);
    expect(CompensatoryConversion::count())->toBe(3);
});

test('UAT-09 finding 3: when the balance cannot cover every day, nothing is posted at all', function () {
    $w = u09_world('u09allornone.test', '10');
    app(TenantContext::class)->set($w['c']);
    $service = app(CompensatoryConversionService::class);
    $posted = null;
    try {
        $service->convertDays($w['eEmp'], (int) now()->year, $w['hr'], 3, (string) Str::uuid(), 'Synthetic conversion that cannot be covered');
    } catch (Illuminate\Validation\ValidationException $e) {
        $posted = $e->errors();
    }
    $conversions = CompensatoryConversion::count();
    $hours = (string) CompensatoryBalance::where('employee_id', $w['eEmp']->id)->first()->converted_to_leave_hours;
    app(TenantContext::class)->clear();

    expect($posted)->not->toBeNull();
    expect($conversions)->toBe(0);
    expect(bccomp($hours, '0', 12))->toBe(0);
});

test('UAT-09 finding 4: reading the preview or the history never creates an annual allocation', function () {
    $w = u09_world('u09readonly.test', '20');
    app(TenantContext::class)->set($w['c']);
    $service = app(CompensatoryConversionService::class);
    LeaveAllocation::query()->delete();
    $service->previewConversion($w['eEmp'], (int) now()->year, 1);
    $service->history($w['eEmp'], (int) now()->year);
    $count = LeaveAllocation::count();
    app(TenantContext::class)->clear();

    expect($count)->toBe(0);
});

test('UAT-09 finding 4: a confirmation is bound to the preview state it was given', function () {
    $w = u09_world('u09fingerprint.test', '40');
    app(TenantContext::class)->set($w['c']);
    $service = app(CompensatoryConversionService::class);
    $preview = $service->previewConversion($w['eEmp'], (int) now()->year, 1);
    // The balance moves between the preview and the confirmation.
    CompensatoryBalance::where('employee_id', $w['eEmp']->id)->update(['total_earned_hours' => '41']);
    $stale = null;
    try {
        $service->convertDays($w['eEmp'], (int) now()->year, $w['hr'], 1, (string) Str::uuid(), 'Synthetic stale confirmation', $preview['fingerprint']);
    } catch (Symfony\Component\HttpKernel\Exception\HttpException $e) {
        $stale = $e->getStatusCode();
    }
    $posted = CompensatoryConversion::count();
    app(TenantContext::class)->clear();

    expect($stale)->toBe(409);
    expect($posted)->toBe(0);
});

test('UAT-09 authorization: balances.manage is the permission, not the legacy account type', function () {
    $w = u09_world('u09auth.test', '40');
    app(TenantContext::class)->set($w['c']);

    // The tenant system super admin and the authorized HR administrator hold the capability.
    expect(Gate::forUser($w['sa'])->allows('manage', CompensatoryBalance::class))->toBeTrue();
    expect(Gate::forUser($w['hr'])->allows('manage', CompensatoryBalance::class))->toBeTrue();
    // An ordinary employee does not.
    expect(Gate::forUser($w['emp'])->allows('manage', CompensatoryBalance::class))->toBeFalse();
    app(TenantContext::class)->clear();
});

test('UAT-09 authorization: the HTTP endpoints refuse a caller without balances.manage', function () {
    $w = u09_world('u09httpauth.test', '40');
    app(TenantContext::class)->set($w['c']);
    u09_active_policy($w['c']->id, 540);
    app(TenantContext::class)->clear();
    $year = (int) now()->year;

    $this->withToken($w['empT'])->postJson('/api/v1/compensatory-conversions/preview', ['employee_id' => $w['eEmp']->id, 'year' => $year, 'days' => 1])->assertStatus(403);
    $this->withToken($w['empT'])->postJson('/api/v1/compensatory-conversions', ['employee_id' => $w['eEmp']->id, 'year' => $year, 'days' => 1,
        'source_key' => (string) Str::uuid(), 'reason' => 'Synthetic unauthorized conversion attempt', 'confirm' => true,
        'preview_fingerprint' => str_repeat('a', 64)])->assertStatus(403);
    expect(CompensatoryConversion::count())->toBe(0);
});

test('UAT-09 authorization: a holder of balances.manage converts and reverses through the real endpoints', function () {
    $w = u09_world('u09httpauth2.test', '40');
    app(TenantContext::class)->set($w['c']);
    u09_active_policy($w['c']->id, 540);
    app(TenantContext::class)->clear();
    $year = (int) now()->year;

    $preview = $this->withToken($w['hrT'])->postJson('/api/v1/compensatory-conversions/preview', ['employee_id' => $w['eEmp']->id, 'year' => $year, 'days' => 2]);
    $preview->assertOk();
    $body = $preview->json('data');
    expect($body['blocked'])->toBe([]);
    expect($body['ratio']['source'])->toBe('policy');
    expect($body['ratio']['minutes'])->toBe(540);

    $converted = $this->withToken($w['hrT'])->postJson('/api/v1/compensatory-conversions', [
        'employee_id' => $w['eEmp']->id, 'year' => $year, 'days' => 2, 'source_key' => (string) Str::uuid(),
        'reason' => 'Synthetic HTTP conversion through the real endpoint', 'confirm' => true,
        'preview_fingerprint' => $body['fingerprint'],
    ]);
    $converted->assertOk();
    expect($converted->json('converted'))->toBe(2);

    $conversionId = (int) CompensatoryConversion::orderByDesc('id')->first()->id;
    $reversed = $this->withToken($w['hrT'])->postJson("/api/v1/compensatory-conversions/{$conversionId}/reverse", [
        'employee_id' => $w['eEmp']->id, 'reason' => 'Synthetic HTTP reversal through the real endpoint', 'confirm' => true,
    ]);
    $reversed->assertOk();
    expect($reversed->json('data.reversed'))->toBeTrue();
});

test('UAT-09 authorization: insufficient balance is refused over HTTP and posts nothing', function () {
    $w = u09_world('u09httpbalance.test', '2');
    app(TenantContext::class)->set($w['c']);
    u09_active_policy($w['c']->id, 540);
    $year = (int) now()->year;

    $preview = $this->withToken($w['hrT'])->postJson('/api/v1/compensatory-conversions/preview', ['employee_id' => $w['eEmp']->id, 'year' => $year, 'days' => 1]);
    $preview->assertOk();
    $body = $preview->json('data');
    expect(array_column($body['blocked'], 'code'))->toContain('compensatory_balance_insufficient');

    $converted = $this->withToken($w['hrT'])->postJson('/api/v1/compensatory-conversions', [
        'employee_id' => $w['eEmp']->id, 'year' => $year, 'days' => 1, 'source_key' => (string) Str::uuid(),
        'reason' => 'Synthetic HTTP conversion with an insufficient balance', 'confirm' => true,
        'preview_fingerprint' => $body['fingerprint'],
    ]);
    $converted->assertStatus(422);
    expect(CompensatoryConversion::count())->toBe(0);
    app(TenantContext::class)->clear();
});
