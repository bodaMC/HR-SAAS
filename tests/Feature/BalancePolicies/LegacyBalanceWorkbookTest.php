<?php

use App\Models\BalanceImportRow;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Services\Leave\LegacyBalanceWorkbook;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xls;
use Symfony\Component\HttpKernel\Exception\HttpException;

require_once __DIR__.'/../AccountLifecycle/Support.php';
uses(RefreshDatabase::class);
beforeEach(function () {
    $this->w = lc_world();
    app(TenantContext::class)->set($this->w['c']);
    $this->reader = app(LegacyBalanceWorkbook::class);
    $this->paths = [];
});
afterEach(function () {
    foreach ($this->paths as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }
});

function lw_file($test, ?callable $change = null): UploadedFile
{
    $book = new Spreadsheet;
    $sheet = $book->getActiveSheet();
    $sheet->setTitle('DBSUMMARY');
    foreach (['A3' => 2026, 'B5' => 'Name', 'C5' => 'Name (Arabic)', 'J5' => 'Contract Date', 'L5' => 'Sick Leave', 'Q5' => 'Annual Leave', 'U6' => '31/12/2026', 'N6' => 'Total', 'Q6' => 'Normal', 'R6' => 'Accid.', 'S6' => 'Total', 'T5' => 'Balance from 2025', 'U5' => 'Total in', 'Y5' => 'Balance till 31/12/2026',
        'B7' => 'Synthetic Person', 'C7' => 'موظف تجريبي', 'J7' => '15/07/2026', 'N7' => 9, 'Q7' => 3.5, 'R7' => 2, 'S7' => 5.5, 'T7' => 1.25, 'U7' => 8.19, 'Y7' => 2.69] as $cell => $value) {
        $sheet->setCellValue($cell, $value);
    }
    if ($change) {
        $change($sheet);
    }$path = tempnam(sys_get_temp_dir(), 'conure_xls_');
    $test->paths[] = $path;
    (new Xls($book))->setPreCalculateFormulas(false)->save($path);
    $book->disconnectWorksheets();

    return new UploadedFile($path, 'synthetic.xls', null, null, true);
}
function lw_settings(array $preview): array
{
    return ['file_sha256' => $preview['file_sha256'], 'year' => $preview['year'], 'as_of' => '2026-12-02', 'covered_from' => '2026-01-01', 'covered_to' => '2026-12-31', 'mode' => 'opening', 'current_values_confirmed' => true, 'reason' => 'Reviewed current values independently of projection',
        'reviewed_rows' => array_map(fn ($row) => ['source_row' => $row['source_row'], 'usage_semantics_confirmed' => true, 'amounts' => ['annual_available' => '1.125', 'annual_used' => '3', 'annual_pending' => '0', 'annual_carried' => '0', 'casual_used' => '2']], $preview['rows'])];
}

test('D26 Misrconsult two-header adapter reads dates and projection separately and stages only explicitly reviewed current amounts', function () {
    $file = lw_file($this);
    $hash = hash_file('sha256', $file->getRealPath());
    $preview = $this->reader->misrconsultPreview($this->w['hr'], $file);
    expect($preview['rows'])->toHaveCount(1)->and($preview['rows'][0]['hire_date'])->toBe('2026-07-15')->and($preview['rows'][0]['source_values']['projected_available'])->toBe('2.69');
    $batch = $this->reader->stageMisrconsult($this->w['hr'], $file, lw_settings($preview));
    $row = BalanceImportRow::where('batch_id', $batch->id)->sole();
    expect($row->amounts['annual_available'])->toBe('1.125000000000')->and($row->status)->toBe('pending')->and(LeaveRequest::count())->toBe(0)
        ->and($batch->metadata['workbook']['projection_not_used_automatically'])->toBeTrue()->and(hash_file('sha256', $file->getRealPath()))->toBe($hash);
    expect($this->reader->stageMisrconsult($this->w['hr'], $file, lw_settings($preview))->id)->toBe($batch->id);
});

test('D26 workbook change missing semantics and malformed or foreign uploads are rejected without employee creation', function () {
    $file = lw_file($this);
    $preview = $this->reader->misrconsultPreview($this->w['hr'], $file);
    $settings = lw_settings($preview);
    $before = Employee::count();
    $settings['file_sha256'] = str_repeat('0', 64);
    expect(fn () => $this->reader->stageMisrconsult($this->w['hr'], $file, $settings))->toThrow(ValidationException::class);
    $settings = lw_settings($preview);
    unset($settings['reviewed_rows'][0]['usage_semantics_confirmed']);
    expect(fn () => $this->reader->stageMisrconsult($this->w['hr'], $file, $settings))->toThrow(ValidationException::class);
    $changed = lw_file($this, fn ($s) => $s->setCellValue('S6', 'Changed meaning'));
    expect(fn () => $this->reader->misrconsultPreview($this->w['hr'], $changed))->toThrow(HttpException::class);
    expect(fn () => $this->reader->misrconsultPreview($this->w['emp'], $file))->toThrow(HttpException::class);
    expect(fn () => $this->reader->misrconsultPreview($this->w['hr'], UploadedFile::fake()->createWithContent('fake.xls', '<html>not XLS</html>')))->toThrow(HttpException::class);
    expect(Employee::count())->toBe($before);
});

test('D26 static adapter rejects formula links and profile reader uses only explicitly confirmed cached values', function () {
    $file = lw_file($this, fn ($s) => $s->setCellValue('Y7', '=1+1')->getCell('Y7')->setCalculatedValue(99));
    expect(fn () => $this->reader->misrconsultPreview($this->w['hr'], $file))->toThrow(HttpException::class);
    $columns = ['source_name' => ['column' => 'B', 'header' => 'Name', 'header_row' => 5], 'annual_available' => ['column' => 'Y', 'header' => 'Balance till 31/12/2026', 'header_row' => 5],
        'annual_used' => ['column' => 'S', 'header' => 'Total', 'header_row' => 6], 'annual_pending' => ['column' => 'P', 'header' => 'Pending', 'header_row' => 5]];
    $file = lw_file($this, function ($s) {
        $s->setCellValue('P5', 'Pending')->setCellValue('P7', 0)->setCellValue('Y7', '=1+1')->getCell('Y7')->setCalculatedValue(99);
    });
    $profile = ['name' => 'Reviewed synthetic profile', 'reason' => 'Verified every column meaning and cached value', 'semantics_confirmed' => true, 'mapping' => ['header_row' => 5, 'first_row' => 7, 'last_row' => 7, 'date_encoding' => 'dmy', 'formula_mode' => 'reject', 'columns' => $columns]];
    $id = $this->reader->saveProfile($this->w['hr'], $profile);
    $settings = lw_settings(['year' => 2026, 'file_sha256' => '', 'rows' => []]);
    expect(fn () => $this->reader->stage($this->w['hr'], $file, $id, $settings))->toThrow(HttpException::class);
    $profile['mapping']['formula_mode'] = 'confirmed_cached_values';
    $id = $this->reader->saveProfile($this->w['hr'], $profile);
    $batch = $this->reader->stage($this->w['hr'], $file, $id, $settings);
    // The XLS writer stores zero when formula pre-calculation is disabled. The reader must not evaluate =1+1.
    expect(BalanceImportRow::where('batch_id', $batch->id)->sole()->amounts['annual_available'])->toBe('0.000000000000');
});

test('private authorized workbook passes real layout and source arithmetic checks without publishing personal fixtures', function () {
    $path = getenv('CONURE_PRIVATE_XLS');
    if (! $path || ! is_file($path)) {
        $this->markTestSkipped('Optional private workbook must be supplied outside source.');
    }
    $hash = hash_file('sha256', $path);
    $file = new UploadedFile($path, 'private.xls', null, null, true);
    $preview = $this->reader->misrconsultPreview($this->w['hr'], $file);
    expect($preview['rows'])->not->toBeEmpty();
    foreach ($preview['rows'] as $row) {
        $v = $row['source_values'];
        $difference = bcsub($v['projected_total'], $v['annual_used_summary'], 10);
        expect(bccomp($difference, $v['projected_available'], 8))->toBe(0);
    }
    $batch = $this->reader->stageMisrconsult($this->w['hr'], $file, lw_settings($preview));
    expect(BalanceImportRow::where('batch_id', $batch->id)->count())->toBe(count($preview['rows']))->and(hash_file('sha256', $path))->toBe($hash);
});

test('D26 parser accepts unpadded day-month dates but rejects overflow missing sheets and silent row truncation while omitting unrelated private columns', function () {
    $file = lw_file($this, fn ($sheet) => $sheet->setCellValue('J7', '3/1/2026')->setCellValue('E7', 'SYNTHETIC-UNRELATED-PRIVATE-COLUMN'));
    $preview = $this->reader->misrconsultPreview($this->w['hr'], $file);
    expect($preview['rows'][0]['hire_date'])->toBe('2026-01-03')->and(json_encode($preview))->not->toContain('SYNTHETIC-UNRELATED-PRIVATE-COLUMN');
    foreach ([fn ($s) => $s->setCellValue('J7', '31/2/2026'), fn ($s) => $s->setTitle('Other'), fn ($s) => $s->setCellValue('B507', 'Outside bounded range')] as $change) {
        $invalid = lw_file($this, $change);
        expect(fn () => $this->reader->misrconsultPreview($this->w['hr'], $invalid))->toThrow(HttpException::class);
    }
    expect(fn () => $this->reader->misrconsultPreview($this->w['hr'], UploadedFile::fake()->create('oversized.xls', 5121)))->toThrow(HttpException::class);
});
