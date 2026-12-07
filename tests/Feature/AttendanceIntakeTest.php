<?php

use App\Models\Company;
use App\Models\Department;
use App\Tenancy\TenantContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xls;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

require_once __DIR__.'/AccountLifecycle/Support.php';

uses(RefreshDatabase::class);

function attendanceFile(array $rows, string $type = 'xlsx'): UploadedFile
{
    $book = new Spreadsheet;
    $book->getActiveSheet()->fromArray($rows);
    ob_start();
    try {
        ($type === 'xls' ? new Xls($book) : new Xlsx($book))->save('php://output');
        $content = ob_get_contents();
    } finally {
        ob_end_clean();
        $book->disconnectWorksheets();
    }

    return UploadedFile::fake()->createWithContent("report.$type", $content);
}

function attendancePreview($test, string $token, UploadedFile $file, string $date = '2026-12-05')
{
    app('auth')->forgetGuards();

    return $test->withToken($token)->withHeader('Accept', 'application/json')->post('/api/v1/attendance/previews', [
        'file' => $file, 'date' => $date, 'date_confirmed' => 1, 'full_company' => 1,
    ]);
}

function attendancePlan($test, string $token, array $preview, array $decisions = [], bool $partial = false): array
{
    $body = ['token' => $preview['token'], 'decisions' => $decisions];
    $path = '/api/v1/attendance/previews/'.$preview['id'];
    $plan = lc_call($test, $token, 'POST', $path.'/plan', $body + ['groups_confirmed' => true])->assertOk()->json('data');

    return [$path.'/apply', $body + ['plan_token' => $plan['token'], 'request_key' => (string) Str::uuid(), 'partial' => $partial], $plan];
}

test('actual legacy file is reviewed and applied with exact groups, two-punch and no-punch counts', function () {
    $path = getenv('CONURE_ATTENDANCE_FIXTURE');
    if (! $path || ! is_file($path)) {
        $this->markTestSkipped('Set CONURE_ATTENDANCE_FIXTURE to the supplied synthetic legacy XLS.');
    }
    $this->travelTo(now()->setDate(2026, 12, 6));
    $company = Company::factory()->create(['timezone' => 'Africa/Cairo']);
    [$actor, $token] = lc_user($company, 'hr');
    $before = collect(['leave_allocations', 'balance_movements', 'permission_monthly_balances', 'compensatory_balances', 'approval_routes', 'balance_policies', 'notifications'])
        ->mapWithKeys(fn ($table) => [$table => DB::table($table)->get()->toArray()]);
    for ($number = 1; $number <= 117; $number++) {
        lc_emp($company, ['first_name' => 'Employee', 'last_name' => sprintf('%03d', $number), 'hire_date' => '2020-01-01', 'department_id' => null, 'user_id' => null]);
    }
    $start = hrtime(true);
    $preview = attendancePreview($this, $token, new UploadedFile($path, 'fixture.xls', null, null, true))
        ->assertOk()->assertJsonPath('data.format', 'legacy_xls')->assertJsonCount(117, 'data.rows')
        ->assertJsonCount(17, 'data.groups')->assertJsonPath('data.blank', 34)->json('data');
    $previewMs = (hrtime(true) - $start) / 1e6;
    expect(collect($preview['rows'])->whereNotNull('clock_in')->whereNotNull('clock_out'))->toHaveCount(95)
        ->and(collect($preview['rows'])->whereNull('clock_in')->whereNull('clock_out'))->toHaveCount(22);
    $this->assertDatabaseCount('attendance_imports', 0);
    $this->assertDatabaseCount('attendance_days', 0);
    $this->assertDatabaseCount('attendance_mappings', 0);
    $decisions = collect($preview['rows'])->map(fn ($row) => ['row' => $row['row'], 'employee_id' => $row['suggestion']['id']])->all();
    [$url, $body] = attendancePlan($this, $token, $preview, $decisions);
    $start = hrtime(true);
    $batch = lc_call($this, $token, 'POST', $url, $body)->assertOk()->assertJsonPath('data.batch.mapped_count', 117)
        ->assertJsonPath('data.batch.unresolved_count', 0)->assertJsonPath('data.replayed', false)->json('data.batch.id');
    $applyMs = (hrtime(true) - $start) / 1e6;
    $this->assertDatabaseCount('attendance_days', 117);
    $this->assertDatabaseCount('attendance_import_rows', 117);
    $this->assertDatabaseCount('attendance_mappings', 117);
    expect(Carbon::parse(DB::table('attendance_imports')->where('id', $batch)->value('created_at'))->timestamp)->toBe(now()->timestamp);
    $auditCount = DB::table('audit_logs')->where('action', 'like', 'attendance.%')->count();
    expect($auditCount)->toBe(118);
    lc_call($this, $token, 'POST', $url, $body)->assertOk()->assertJsonPath('data.replayed', true);
    lc_call($this, $token, 'POST', $url, array_replace($body, ['partial' => true]))->assertConflict()->assertJsonPath('code', 'idempotency_conflict');
    expect(DB::table('audit_logs')->where('action', 'like', 'attendance.%')->count())->toBe($auditCount);
    lc_call($this, $token, 'GET', '/api/v1/attendance/daily?date=2026-12-05')->assertOk()->assertJsonPath('data.counts.complete', 95)
        ->assertJsonPath('data.counts.missing', 22)->assertJsonPath('data.rows.total', 117)->assertJsonCount(30, 'data.rows.data');
    lc_call($this, $token, 'GET', '/api/v1/attendance/roster?date=2026-12-05&q=Employee%20117')->assertOk()->assertJsonPath('data.total', 1);
    lc_call($this, $token, 'GET', "/api/v1/attendance/imports/$batch")->assertOk()->assertJsonPath('data.rows.total', 117);
    [, $other] = lc_user(Company::factory()->create(), 'hr');
    [, $sameTenantOtherActor] = lc_user($company, 'hr');
    [, $ordinary] = lc_user($company);
    lc_call($this, $other, 'GET', "/api/v1/attendance/imports/$batch")->assertNotFound();
    lc_call($this, $other, 'POST', $url, $body)->assertNotFound();
    lc_call($this, $other, 'GET', '/api/v1/attendance/mappings')->assertOk()->assertJsonPath('data.total', 0);
    lc_call($this, $sameTenantOtherActor, 'GET', '/api/v1/attendance/previews/'.$preview['id'])->assertNotFound();
    lc_call($this, $ordinary, 'GET', '/api/v1/attendance/daily')->assertForbidden();
    attendancePreview($this, $ordinary, new UploadedFile($path, 'fixture.xls', null, null, true))->assertForbidden();
    $next = attendancePreview($this, $token, new UploadedFile($path, 'fixture.xls', null, null, true), '2026-12-06')->assertOk()->json('data');
    expect(collect($next['rows'])->whereNotNull('mapped'))->toHaveCount(117);
    [$nextUrl, $nextBody] = attendancePlan($this, $token, $next);
    lc_call($this, $token, 'POST', $nextUrl, $nextBody)->assertOk();
    $this->assertDatabaseCount('attendance_days', 234);
    $this->assertDatabaseCount('attendance_mappings', 117);
    foreach ($before as $table => $rows) {
        expect(DB::table($table)->get()->toArray())->toEqual($rows);
    }
    fwrite(STDOUT, sprintf("\nSynthetic 117-row upload/preview %.1f ms, apply %.1f ms (PHP test client)\n", $previewMs, $applyMs));
});

test('reviewed revisions fill and change punches while omissions, incomplete coverage and stale reviews stay visible', function () {
    $this->travelTo(now()->setDate(2026, 12, 6));
    $company = Company::factory()->create();
    [, $token] = lc_user($company, 'hr');
    $first = lc_emp($company, ['first_name' => 'Sample', 'last_name' => 'Person', 'hire_date' => '2020-01-01', 'department_id' => null]);
    lc_emp($company, ['first_name' => 'Missing', 'last_name' => 'Roster', 'hire_date' => '2020-01-01']);
    $header = ['Name', 'Clock In', 'Clock Out'];
    $initial = attendancePreview($this, $token, attendanceFile([$header, ['Sample Person', '08:35', null]], 'xls'))->assertOk()->json('data');
    [$url, $body, $plan] = attendancePlan($this, $token, $initial, [['row' => 2, 'employee_id' => $first->id]]);
    expect($plan['gap'])->toBe(1);
    lc_call($this, $token, 'POST', $url, $body)->assertUnprocessable()->assertJsonPath('code', 'partial_required');
    lc_call($this, $token, 'POST', $url, array_replace($body, ['partial' => true]))->assertOk();
    $base = DB::table('attendance_import_rows')->first();
    $stale = attendancePreview($this, $token, attendanceFile([$header, ['Sample Person', '08:35', '17:10']]))->assertOk()->json('data');
    [$staleUrl, $staleBody] = attendancePlan($this, $token, $stale, [], true);
    $fill = attendancePreview($this, $token, attendanceFile([$header, ['Sample Person', '08:35', '17:15']]))->assertOk()->json('data');
    [$fillUrl, $fillBody, $fillPlan] = attendancePlan($this, $token, $fill, [], true);
    expect($fillPlan['rows'][0]['outcome'])->toBe('filled');
    lc_call($this, $token, 'POST', $fillUrl, $fillBody)->assertOk();
    lc_call($this, $token, 'POST', $staleUrl, $staleBody)->assertConflict()->assertJsonPath('code', 'preview_stale');
    $blank = attendancePreview($this, $token, attendanceFile([$header, ['Sample Person', null, null]]))->assertOk()->json('data');
    [$blankUrl, $blankBody, $blankPlan] = attendancePlan($this, $token, $blank, [], true);
    expect($blankPlan['rows'][0]['outcome'])->toBe('omitted_value');
    lc_call($this, $token, 'POST', $blankUrl, $blankBody)->assertOk();
    $this->assertDatabaseHas('attendance_days', ['employee_id' => $first->id, 'clock_in' => '08:35', 'clock_out' => '17:15']);
    $change = attendancePreview($this, $token, attendanceFile([$header, ['Sample Person', '08:40', '17:15']]))->assertOk()->json('data');
    [, , $hold] = attendancePlan($this, $token, $change);
    expect($hold['rows'][0]['outcome'])->toBe('conflict')->and($hold['rows'][0]['effective_in'])->toBe('08:35');
    [$changeUrl, $changeBody, $allowed] = attendancePlan($this, $token, $change, [['row' => 2, 'replace' => true]], true);
    expect($allowed['rows'][0]['outcome'])->toBe('revised');
    lc_call($this, $token, 'POST', $changeUrl, array_replace($changeBody, ['decisions' => []]))->assertConflict();
    lc_call($this, $token, 'POST', $changeUrl, $changeBody)->assertOk();
    $this->assertDatabaseHas('attendance_days', ['employee_id' => $first->id, 'clock_in' => '08:40', 'clock_out' => '17:15']);
    expect(DB::table('attendance_import_rows')->where('id', $base->id)->first())->toEqual($base);
    $this->assertDatabaseCount('attendance_days', 1);
    lc_call($this, $token, 'GET', '/api/v1/attendance/daily?date=2026-12-05&status=gap')->assertOk()
        ->assertJsonPath('data.counts.gap', 1)->assertJsonPath('data.rows.total', 1)->assertJsonPath('data.rows.data.0.status', 'gap');
});

test('format and identity checks fail closed and import rollback includes audit, mapping, raw and effective rows', function () {
    $this->travelTo(now()->setDate(2026, 12, 6));
    $company = Company::factory()->create();
    [, $token] = lc_user($company, 'hr');
    $employee = lc_emp($company, ['first_name' => 'Fixture', 'last_name' => 'Person', 'hire_date' => '2020-01-01', 'department_id' => null]);
    $twin = lc_emp($company, ['first_name' => 'Fixture', 'last_name' => 'Person', 'hire_date' => '2020-01-01', 'department_id' => null]);
    $header = ['Name', 'Clock In', 'Clock Out'];
    attendancePreview($this, $token, UploadedFile::fake()->createWithContent('bad.xls', "\x09\x08\x06\x00broken"))->assertUnprocessable();
    attendancePreview($this, $token, UploadedFile::fake()->createWithContent('fake.xlsx', 'not a workbook'))->assertUnprocessable();
    attendancePreview($this, $token, attendanceFile([['Unexpected', 'Clock In', 'Clock Out'], ['Fixture Person', '08:00', '17:00']]))
        ->assertUnprocessable()->assertJsonPath('code', 'attendance_headers');
    attendancePreview($this, $token, attendanceFile([$header, ['Fixture Person', '=NOW()', '17:00']]))
        ->assertUnprocessable()->assertJsonPath('code', 'workbook_formula');
    attendancePreview($this, $token, attendanceFile([$header, ['Fixture Person', '=NOW()', '17:00']], 'xls'))
        ->assertUnprocessable()->assertJsonPath('code', 'workbook_formula');
    attendancePreview($this, $token, attendanceFile([$header, ['Fixture Person', '08:00', '17:00']]), '2026-12-31')
        ->assertUnprocessable()->assertJsonPath('code', 'attendance_date_future');

    $bad = attendancePreview($this, $token, attendanceFile([$header, ['Fixture Person', '99:00', '17:00'],
        ['Another Person', '19:00', '17:00'], ['Third Person', '08:00', null], ['99 Ambiguous', '', ''],
        ['Duplicate Person', '08:00', '17:00'], ['Duplicate Person', '08:01', '17:00']]))->assertOk()->json('data');
    expect(array_column($bad['rows'], 'issue'))->toBe(['invalid_time', 'reversed_time', null, 'classification', 'duplicate_identity', 'duplicate_identity']);
    $preview = attendancePreview($this, $token, attendanceFile([$header, ['Fixture Person', '08:00', '17:00']]))
        ->assertOk()->assertJsonPath('data.rows.0.suggestion', null)->assertJsonCount(2, 'data.rows.0.candidates')->json('data');
    [$url, $body] = attendancePlan($this, $token, $preview, [['row' => 2, 'employee_id' => $employee->id]], true);
    DB::listen(function ($query) {
        if (str_starts_with(strtolower($query->sql), 'insert into') && str_contains($query->sql, 'audit_logs')
            && in_array('attendance.import_applied', $query->bindings, true)) {
            throw new RuntimeException('Injected commit failure after audit insert');
        }
    });
    lc_call($this, $token, 'POST', $url, $body)->assertInternalServerError();
    foreach (['attendance_imports', 'attendance_import_rows', 'attendance_days', 'attendance_mappings', 'attendance_apply_receipts'] as $table) {
        $this->assertDatabaseCount($table, 0);
    }
    $this->assertDatabaseMissing('audit_logs', ['action' => 'attendance.import_applied']);
    $this->assertDatabaseMissing('audit_logs', ['action' => 'attendance.mapping_confirmed']);
    expect($twin->id)->not->toBe($employee->id);
});

test('partial retry resolves a preserved source row without duplicating its raw payload', function () {
    $this->travelTo(Carbon::parse('2026-12-05 22:30:00', 'UTC'));
    $company = Company::factory()->create(['timezone' => 'Africa/Cairo']);
    [, $token] = lc_user($company, 'hr');
    $date = '2026-12-06';
    lc_call($this, $token, 'GET', '/api/v1/attendance/daily')->assertOk()->assertJsonPath('data.today', $date);
    $worker = lc_emp($company, ['first_name' => 'Fixture', 'last_name' => 'One', 'hire_date' => '2020-01-01', 'department_id' => null]);
    $file = attendanceFile([['Name', 'Clock In', 'Clock Out'], ['Fixture One', '08:00', '17:00'], ['Fixture Two', '08:05', '17:05']]);
    $preview = attendancePreview($this, $token, $file, $date)->assertOk()->json('data');
    [$apply, $body] = attendancePlan($this, $token, $preview, [['row' => 2, 'employee_id' => $worker->id]], true);
    lc_call($this, $token, 'POST', $apply, $body)->assertOk()->assertJsonPath('data.batch.unresolved_count', 1);
    $raw = DB::table('attendance_import_rows')->where('source_row', 3)->first();
    $second = lc_emp($company, ['first_name' => 'Fixture', 'last_name' => 'Two', 'hire_date' => '2020-01-01', 'department_id' => null]);
    $same = attendancePreview($this, $token, $file, $date)->assertOk()->json('data');
    [$retry, $retryBody] = attendancePlan($this, $token, $same, [['row' => 3, 'employee_id' => $second->id]]);
    $batch = lc_call($this, $token, 'POST', $retry, $retryBody)->assertOk()->assertJsonPath('data.batch.unresolved_count', 0)
        ->assertJsonPath('data.batch.revision', 2)->json('data.batch.id');
    $this->assertDatabaseHas('attendance_import_rows', ['import_id' => $batch, 'source_row' => 3, 'original_row_id' => $raw->id, 'observation' => null]);
    expect(DB::table('attendance_import_rows')->where('id', $raw->id)->first())->toEqual($raw);
    lc_call($this, $token, 'GET', "/api/v1/attendance/imports/$batch")->assertOk()->assertJsonPath('data.rows.data.1.raw_in', '08:05');
    $this->assertDatabaseCount('attendance_days', 2);

    $duplicate = lc_emp($company, ['first_name' => 'Fixture', 'last_name' => 'Two', 'hire_date' => '2020-01-01', 'department_id' => null]);
    $newDay = attendancePreview($this, $token, $file, '2026-12-05')->assertOk()->assertJsonPath('data.rows.1.mapped', null)
        ->assertJsonCount(2, 'data.rows.1.candidates')->json('data');
    [$newApply, $newBody] = attendancePlan($this, $token, $newDay, [['row' => 3, 'employee_id' => $duplicate->id]], true);
    lc_call($this, $token, 'POST', $newApply, $newBody)->assertOk();
    $this->assertDatabaseHas('attendance_mappings', ['employee_id' => $duplicate->id, 'version' => 2]);
    $this->assertDatabaseHas('attendance_days', ['attendance_date' => $date, 'employee_id' => $second->id]);
    $this->assertDatabaseHas('audit_logs', ['company_id' => $company->id, 'action' => 'attendance.mapping_confirmed']);
});

test('complementary fill retains the earlier punch and equivalent files leave effective provenance unchanged', function () {
    $this->travelTo(Carbon::parse('2026-12-06 12:00:00', 'UTC'));
    $company = Company::factory()->create();
    [, $token] = lc_user($company, 'hr');
    $worker = lc_emp($company, ['first_name' => 'Fixture', 'last_name' => 'Worker', 'hire_date' => '2020-01-01', 'department_id' => null]);
    $header = ['Name', 'Clock In', 'Clock Out'];
    $first = attendancePreview($this, $token, attendanceFile([$header, ['Fixture Worker', '08:00', null]]))->assertOk()->json('data');
    [$url, $body] = attendancePlan($this, $token, $first, [['row' => 2, 'employee_id' => $worker->id]]);
    lc_call($this, $token, 'POST', $url, $body)->assertOk();
    $original = DB::table('attendance_days')->first();
    $fill = attendancePreview($this, $token, attendanceFile([$header, ['Fixture Worker', null, '17:00']]))->assertOk()->json('data');
    [$fillUrl, $fillBody, $plan] = attendancePlan($this, $token, $fill, [], true);
    expect($plan['rows'][0]['outcome'])->toBe('filled_retained')->and($plan['rows'][0]['effective_in'])->toBe('08:00');
    lc_call($this, $token, 'POST', $fillUrl, $fillBody)->assertOk()->assertJsonPath('data.batch.unresolved_count', 1);
    $effective = DB::table('attendance_days')->first();
    expect($effective->clock_in_row_id)->toBe($original->clock_in_row_id)->and($effective->clock_out)->toBe('17:00');
    foreach (['xls', 'xlsx'] as $format) {
        $complete = attendancePreview($this, $token, attendanceFile([$header, ['Fixture Worker', '08:00', '17:00']], $format))->assertOk()->json('data');
        [$apply, $completeBody, $completePlan] = attendancePlan($this, $token, $complete);
        expect($completePlan['rows'][0]['outcome'])->toBe('unchanged');
        lc_call($this, $token, 'POST', $apply, $completeBody)->assertOk();
    }
    expect(DB::table('attendance_days')->first())->toEqual($effective);
    $batches = DB::table('attendance_imports')->orderByDesc('revision')->limit(2)->get();
    expect($batches[0]->file_hash)->not->toBe($batches[1]->file_hash)
        ->and($batches[0]->row_fingerprint)->toBe($batches[1]->row_fingerprint);
    $this->assertDatabaseCount('attendance_days', 1);
});

function r1Plan($test, string $token, array $input): array
{
    return lc_call($test, $token, 'POST', '/api/v1/attendance/corrections/preview', $input)->assertOk()->json('data');
}

function r1Apply($test, string $token, array $input, array $plan, array $extra = [])
{
    return lc_call($test, $token, 'POST', '/api/v1/attendance/corrections/apply', $input + $extra + [
        'token' => $plan['token'], 'state' => $plan['state'], 'reason' => 'Confirmed on synthetic verification', 'request_key' => (string) Str::uuid(),
    ]);
}

function r1File($test, string $token, array $rows, string $date, array $choices = [], bool $partial = false): array
{
    $preview = attendancePreview($test, $token, attendanceFile([['Name', 'Clock In', 'Clock Out'], ...$rows]), $date)->assertOk()->json('data');
    [$url, $body] = attendancePlan($test, $token, $preview, $choices, $partial);

    return lc_call($test, $token, 'POST', $url, $body)->assertOk()->json('data.batch');
}

test('R1 explicit alias, named department filter, numerical proposal, manual fill, restoration and stale protection', function () {
    $company = Company::factory()->create(['timezone' => 'Africa/Cairo']);
    [$actor, $token] = lc_user($company, 'hr');
    [, $viewer] = lc_user($company);
    [, $other] = lc_user(Company::factory()->create(), 'hr');
    app(TenantContext::class)->set($company);
    $department = Department::factory()->create(['name' => 'Synthetic Design']);
    $employee = lc_emp($company, ['first_name' => 'Alexandra', 'last_name' => 'Example', 'employee_number' => 'R1-001',
        'department_id' => $department->id, 'hire_date' => '2020-01-01']);
    $date = '2026-12-03';
    $batch = r1File($this, $token, [['A. Sample', '07:53', null]], $date, [['row' => 2, 'employee_id' => $employee->id, 'manual' => true]]);
    $raw = DB::table('attendance_import_rows')->where('import_id', $batch['id'])->first();
    $base = '/api/v1/attendance';
    $day = "$base/days/{$employee->id}?date=$date";
    $daily = lc_call($this, $token, 'GET', "$base/daily?date=$date&department_id={$department->id}&q=R1-001&status=missing")
        ->assertOk()->assertJsonPath('data.departments.0.name', 'Synthetic Design')->assertJsonPath('data.rows.total', 1)->json('data');

    $input = ['action' => 'edit', 'employee' => $employee->id, 'date' => $date, 'field' => 'clock_out', 'current' => null, 'value' => '18:00'];
    $body = $input + ['state' => $daily['state'], 'reason' => 'Recovered synthetic time', 'request_key' => (string) Str::uuid()];
    lc_call($this, $viewer, 'POST', "$base/corrections/apply", $body)->assertForbidden();
    lc_call($this, $other, 'POST', "$base/corrections/preview", $input)->assertUnprocessable();
    $saved = lc_call($this, $token, 'POST', "$base/corrections/apply", $body)->assertOk()->assertJsonPath('data.replayed', false)->json('data.id');
    lc_call($this, $token, 'POST', "$base/corrections/apply", $body)->assertOk()->assertJsonPath('data.replayed', true);
    lc_call($this, $token, 'POST', "$base/corrections/apply", array_replace($body, ['value' => '18:10']))->assertConflict();
    lc_call($this, $token, 'POST', "$base/corrections/apply", array_replace($body, ['request_key' => (string) Str::uuid()]))->assertConflict();

    foreach ([1095 / 1440, '18:15'] as $numeric) {
        r1File($this, $token, [['A. Sample', '07:53', $numeric]], $date, [], true);
    }
    $details = lc_call($this, $token, 'GET', $day)->assertOk()->assertJsonPath('data.effective.clock_out', '18:00')
        ->assertJsonPath('data.proposals.0.clock_out', '18:15')->assertJsonPath('data.proposals.0.equivalent', 2)->json('data');
    expect($details['rows']['data'][1]['raw_out'])->toStartWith('0.760416');
    $approve = ['action' => 'approve', 'employee' => $employee->id, 'date' => $date, 'proposal' => $details['proposals'][0]['id']];
    $approved = r1Plan($this, $token, $approve);
    r1Apply($this, $token, $approve, $approved)->assertOk();
    r1Apply($this, $token, $approve, $approved)->assertConflict();
    lc_call($this, $token, 'GET', $day)->assertOk()->assertJsonPath('data.effective.clock_out', '18:15')->assertJsonCount(0, 'data.proposals');
    $restore = ['action' => 'restore', 'employee' => $employee->id, 'date' => $date, 'field' => 'clock_out', 'previous' => $saved];
    $restorePlan = r1Plan($this, $token, $restore);
    r1Apply($this, $token, $restore, $restorePlan)->assertOk();
    lc_call($this, $token, 'GET', $day)->assertOk()->assertJsonPath('data.effective.clock_out', null)
        ->assertJsonPath('data.corrections.0.impact.before.clock_out', '18:15')->assertJsonPath('data.corrections.2.reason', 'Recovered synthetic time');
    expect(DB::table('attendance_import_rows')->where('id', $raw->id)->first())->toEqual($raw);
    $this->assertDatabaseCount('attendance_days', 1);
    $this->assertDatabaseHas('attendance_corrections', ['actor_id' => $actor->id, 'action' => 'edit']);
});

test('R1 report move, destination conflict, replacement, historical reassign and rejection preserve contributions', function () {
    $company = Company::factory()->create(['timezone' => 'Africa/Cairo']);
    [, $token] = lc_user($company, 'hr');
    $employee = lc_emp($company, ['first_name' => 'Sample', 'last_name' => 'Worker', 'department_id' => null, 'hire_date' => '2020-01-01']);
    $second = lc_emp($company, ['first_name' => 'Second', 'last_name' => 'Worker', 'department_id' => null, 'hire_date' => '2020-01-01']);
    $date = '2026-12-03';
    $targetDate = '2026-12-04';
    $first = r1File($this, $token, [['Sample Worker', '08:00', '17:00']], $date, [['row' => 2, 'employee_id' => $employee->id]], true);
    $move = ['action' => 'move', 'report' => $first['id'], 'new_date' => $targetDate, 'date_confirmed' => true];
    $plan = r1Plan($this, $token, $move);
    expect($plan['impact'])->toHaveCount(2);
    r1Apply($this, $token, $move, $plan)->assertOk();
    $this->assertDatabaseHas('attendance_days', ['employee_id' => $employee->id, 'attendance_date' => $date, 'clock_out' => null]);
    $this->assertDatabaseHas('attendance_days', ['employee_id' => $employee->id, 'attendance_date' => $targetDate, 'clock_out' => '17:00']);
    $incoming = r1File($this, $token, [['Sample Worker', '08:30', '18:00']], $date, [], true);
    $conflict = ['action' => 'move', 'report' => $incoming['id'], 'new_date' => $targetDate, 'date_confirmed' => true];
    $plan = r1Plan($this, $token, $conflict);
    expect($plan['conflicts'])->toHaveCount(1)->and($plan['ready'])->toBeFalse();
    r1Apply($this, $token, $conflict, $plan)->assertUnprocessable();
    $conflict['resolution'] = 'incoming';
    r1Apply($this, $token, $conflict, r1Plan($this, $token, $conflict))->assertOk();
    $this->assertDatabaseHas('attendance_days', ['employee_id' => $employee->id, 'attendance_date' => $targetDate, 'clock_out' => '18:00']);
    $replace = ['action' => 'replace', 'report' => $incoming['id'], 'replacement' => $first['id']];
    r1Apply($this, $token, $replace, r1Plan($this, $token, $replace))->assertOk();
    $this->assertDatabaseHas('attendance_days', ['employee_id' => $employee->id, 'attendance_date' => $targetDate, 'clock_out' => '17:00']);
    $next = r1File($this, $token, [['Sample Worker', '08:00', '18:00']], $targetDate, [], true);
    $pending = lc_call($this, $token, 'GET', "/api/v1/attendance/days/{$employee->id}?date=$targetDate")->assertOk()->json('data.proposals.0.id');
    $reject = ['action' => 'reject', 'employee' => $employee->id, 'date' => $targetDate, 'proposal' => $pending];
    r1Apply($this, $token, $reject, r1Plan($this, $token, $reject))->assertOk();
    $this->assertDatabaseHas('attendance_days', ['employee_id' => $employee->id, 'attendance_date' => $targetDate, 'clock_out' => '17:00']);
    $repeat = r1File($this, $token, [['Sample Worker', '8:00', '18:00']], $targetDate, [], true);
    lc_call($this, $token, 'GET', "/api/v1/attendance/days/{$employee->id}?date=$targetDate")->assertOk()->assertJsonCount(0, 'data.proposals');
    $this->assertDatabaseHas('attendance_import_rows', ['import_id' => $repeat['id'], 'outcome' => 'rejected']);
    $mapping = ['action' => 'prospective', 'report' => $first['id'], 'source_row' => 2, 'target' => $second->id];
    r1Apply($this, $token, $mapping, r1Plan($this, $token, $mapping))->assertOk();
    $this->assertDatabaseHas('attendance_days', ['employee_id' => $employee->id, 'attendance_date' => $targetDate, 'clock_out' => '17:00']);
    $mapping['action'] = 'historical';
    r1Apply($this, $token, $mapping, r1Plan($this, $token, $mapping))->assertOk();
    $this->assertDatabaseHas('attendance_days', ['employee_id' => $second->id, 'attendance_date' => $targetDate, 'clock_out' => '17:00']);
    $this->assertDatabaseHas('attendance_days', ['employee_id' => $employee->id, 'attendance_date' => $targetDate, 'clock_out' => null]);
    $this->assertDatabaseHas('attendance_import_rows', ['import_id' => $next['id'], 'outcome' => 'conflict']);
});

test('R1 reversing approved source restores independent manual value and pending replacement is refused', function () {
    $company = Company::factory()->create(['timezone' => 'Africa/Cairo']);
    [, $token] = lc_user($company, 'hr');
    $employee = lc_emp($company, ['first_name' => 'Sample', 'last_name' => 'Worker', 'department_id' => null, 'hire_date' => '2020-01-01']);
    $date = '2026-12-03';
    $old = r1File($this, $token, [['Sample Worker', '08:00', '17:00']], $date, [['row' => 2, 'employee_id' => $employee->id]]);
    $edit = ['action' => 'edit', 'employee' => $employee->id, 'date' => $date, 'field' => 'clock_out', 'current' => '17:00', 'value' => '18:00'];
    r1Apply($this, $token, $edit, r1Plan($this, $token, $edit))->assertOk();
    $next = r1File($this, $token, [['Sample Worker', '08:00', '18:15']], $date, [], true);
    $replace = ['action' => 'replace', 'report' => $old['id'], 'replacement' => $next['id']];
    lc_call($this, $token, 'POST', '/api/v1/attendance/corrections/preview', $replace)->assertUnprocessable()->assertJsonPath('code', 'replacement_pending');
    $url = "/api/v1/attendance/days/{$employee->id}?date=$date";
    $pending = lc_call($this, $token, 'GET', $url)->assertOk()->json('data.proposals.0.id');
    $approve = ['action' => 'approve', 'employee' => $employee->id, 'date' => $date, 'proposal' => $pending];
    r1Apply($this, $token, $approve, r1Plan($this, $token, $approve))->assertOk();
    lc_call($this, $token, 'GET', $url)->assertOk()->assertJsonPath('data.effective.clock_out', '18:15');
    $reverse = ['action' => 'reverse', 'report' => $next['id']];
    r1Apply($this, $token, $reverse, r1Plan($this, $token, $reverse))->assertOk();
    lc_call($this, $token, 'GET', $url)->assertOk()->assertJsonPath('data.effective.clock_out', '18:00')
        ->assertJsonPath('data.corrections.0.action', 'reverse')->assertJsonPath('data.corrections.0.impact.before.clock_out', '18:15');
    $this->assertDatabaseHas('attendance_import_rows', ['import_id' => $next['id'], 'outcome' => 'manual_conflict']);
});

test('R1 source classification recovery and withdrawal retain immutable original evidence', function () {
    $company = Company::factory()->create(['timezone' => 'Africa/Cairo']);
    [, $token] = lc_user($company, 'hr');
    $employee = lc_emp($company, ['first_name' => 'Sample', 'last_name' => 'Worker', 'department_id' => null, 'hire_date' => '2020-01-01']);
    $other = lc_emp($company, ['first_name' => 'Fictional', 'last_name' => 'Employee', 'department_id' => null, 'hire_date' => '2020-01-01']);
    $date = '2026-12-02';
    $batch = r1File($this, $token, [['01 Person Classified', null, null], ['Sample Worker', '08:00', '17:00']], $date,
        [['row' => 3, 'employee_id' => $employee->id]], true);
    $original = DB::table('attendance_imports')->where('id', $batch['id'])->first();
    $recover = ['action' => 'recover', 'report' => $batch['id'], 'source_row' => 2, 'target' => $other->id];
    r1Apply($this, $token, $recover, r1Plan($this, $token, $recover))->assertOk();
    $this->assertDatabaseHas('attendance_days', ['employee_id' => $other->id, 'attendance_date' => $date, 'clock_in' => null, 'clock_out' => null]);
    $row = DB::table('attendance_import_rows')->where('import_id', $batch['id'])->where('source_row', 2)->first();
    expect($row->observation)->toContain('01 Person Classified');
    $withdraw = ['action' => 'withdraw', 'report' => $batch['id'], 'source_row' => 2];
    r1Apply($this, $token, $withdraw, r1Plan($this, $token, $withdraw))->assertOk();
    expect(DB::table('attendance_imports')->where('id', $batch['id'])->first())->toEqual($original);
    expect(DB::table('attendance_import_rows')->where('id', $row->id)->first())->toEqual($row);
    $this->assertDatabaseHas('attendance_days', ['employee_id' => $employee->id, 'attendance_date' => $date, 'clock_out' => '17:00']);
    $this->assertDatabaseHas('attendance_row_overrides', ['row_id' => $row->id, 'employee_id' => null, 'disposition' => 'superseded']);
});

test('R1 reversal with a newly invalid residual pair refuses to discard the remaining contribution', function () {
    $company = Company::factory()->create(['timezone' => 'Africa/Cairo']);
    [, $token] = lc_user($company, 'hr');
    $employee = lc_emp($company, ['first_name' => 'Sample', 'last_name' => 'Worker', 'department_id' => null, 'hire_date' => '2020-01-01']);
    $date = '2026-12-02';
    r1File($this, $token, [['Sample Worker', '08:00', '18:00']], $date, [['row' => 2, 'employee_id' => $employee->id]]);
    $early = r1File($this, $token, [['Sample Worker', '07:00', null]], $date, [['row' => 2, 'replace' => true]], true);
    r1File($this, $token, [['Sample Worker', null, '07:30']], $date, [['row' => 2, 'replace' => true]], true);
    lc_call($this, $token, 'POST', '/api/v1/attendance/corrections/preview', ['action' => 'reverse', 'report' => $early['id']])
        ->assertUnprocessable()->assertJsonPath('code', 'correction_pair');
    $this->assertDatabaseCount('attendance_corrections', 0);
    $this->assertDatabaseHas('attendance_days', ['employee_id' => $employee->id, 'attendance_date' => $date, 'clock_in' => '07:00', 'clock_out' => '07:30']);
});
