<?php

namespace App\Services\Leave;

use App\Models\BalanceImportBatch;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\WorkPolicies\BalancePolicyService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Exception;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Reader\Xls;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

class LegacyBalanceWorkbook
{
    public function __construct(private BalancePolicyService $policies, private BalanceImportService $imports, private AuditLogger $audit) {}

    private function hireDate(mixed $value, string $encoding): string
    {
        if ($encoding === 'excel_serial') {
            abort_unless(is_numeric($value) && is_finite((float) $value) && (float) $value > 0 && (float) $value < 74000, 422, 'Invalid Excel hire date.');

            return Date::excelToDateTimeObject((float) $value)->format('Y-m-d');
        }
        $value = trim((string) $value);
        if ($encoding === 'dmy') {
            abort_unless(preg_match('~^(\d{1,2})/(\d{1,2})/(\d{4})$~', $value, $parts) && checkdate((int) $parts[2], (int) $parts[1], (int) $parts[3]), 422, 'Invalid day/month/year hire date.');

            return sprintf('%04d-%02d-%02d', (int) $parts[3], (int) $parts[2], (int) $parts[1]);
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        abort_unless($date && $date->format('Y-m-d') === $value, 422, 'Invalid ISO hire date.');

        return $value;
    }

    private function load(UploadedFile $file, int $header, int $first, int $last, bool $allRows = false): Spreadsheet
    {
        abort_unless($file->isValid() && $file->getSize() <= 5 * 1024 * 1024, 422, 'Upload a valid binary XLS workbook up to 5 MB.');
        abort_unless($header > 0 && $header < $first && $last >= $first && $last - $first < 500 && $last <= 65536, 422);
        $handle = fopen($file->getRealPath(), 'rb');
        try {
            $magic = fread($handle, 8);
        } finally {
            fclose($handle);
        }
        $reader = new Xls;
        abort_unless($magic === hex2bin('D0CF11E0A1B11AE1') && $reader->canRead($file->getRealPath()), 422, 'Only genuine binary XLS is accepted.');
        $info = collect($reader->listWorksheetInfo($file->getRealPath()))->firstWhere('worksheetName', 'DBSUMMARY');
        abort_unless($info, 422, 'DBSUMMARY is missing.');
        abort_if($allRows && $info['totalRows'] > $last, 422, 'Split or review a workbook exceeding the 500-row limit; no rows were silently truncated.');
        $reader->setReadDataOnly(true)->setReadEmptyCells(false)->setLoadSheetsOnly('DBSUMMARY');
        $reader->setReadFilter(new class($header, $first, $last) implements IReadFilter
        {
            public function __construct(private int $header, private int $first, private int $last) {}

            public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
            {
                return $worksheetName === 'DBSUMMARY' && $row >= $this->header && $row <= $this->last;
            }
        });
        try {
            return $reader->load($file->getRealPath());
        } catch (Exception $e) {
            abort(422, 'Workbook could not be read safely.');
        }
    }

    public function inspect(User $actor, UploadedFile $file, int $header): array
    {
        $this->policies->authorize($actor, 'balances.import.manage');
        $book = $this->load($file, $header, $header + 1, $header + 1);
        try {
            $sheet = $book->getSheetByName('DBSUMMARY');
            $headers = [];
            for ($c = 1; $c <= Coordinate::columnIndexFromString($sheet->getHighestDataColumn($header)); $c++) {
                $cell = $sheet->getCell([$c, $header]);
                abort_if($cell->getDataType() === 'f', 422, 'Header formulae are not accepted.');
                if (trim((string) $cell->getValue()) !== '') {
                    $headers[Coordinate::stringFromColumnIndex($c)] = trim((string) $cell->getValue());
                }
            }

            return ['headers' => $headers, 'header_row' => $header, 'sheet' => 'DBSUMMARY', 'file_sha256' => hash_file('sha256', $file->getRealPath()),
                'profiles' => DB::table('balance_import_profiles')->where('company_id', $actor->company_id)->latest('id')->get(['id', 'name', 'mapping', 'mapping_hash'])];
        } finally {
            $book->disconnectWorksheets();
        }
    }

    /** The legacy summary reports projections, not a complete current opening contract. */
    public function misrconsultPreview(User $actor, UploadedFile $file): array
    {
        $this->policies->authorize($actor, 'balances.import.manage');
        $book = $this->load($file, 1, 7, 506, true);
        try {
            $sheet = $book->getSheetByName('DBSUMMARY');
            foreach (['B5' => 'Name', 'C5' => 'Name (Arabic)', 'J5' => 'Contract Date', 'L5' => 'Sick Leave', 'Q5' => 'Annual Leave', 'N6' => 'Total', 'Q6' => 'Normal', 'R6' => 'Accid.', 'S6' => 'Total', 'U5' => 'Total in'] as $address => $expected) {
                $cell = $sheet->getCell($address);
                abort_unless($cell->getDataType() !== 'f' && trim((string) $cell->getValue()) === $expected, 422, 'The Misrconsult workbook layout changed; review its adapter.');
            }
            $year = $sheet->getCell('A3')->getValue();
            abort_unless(is_numeric($year) && (int) $year >= 2000 && (int) $year <= 2100, 422);
            foreach (['T5' => 'Balance from '.((int) $year - 1), 'Y5' => 'Balance till 31/12/'.$year, 'U6' => '31/12/'.$year] as $address => $expected) {
                abort_unless(trim((string) $sheet->getCell($address)->getValue()) === $expected, 422, 'Summary year labels do not agree.');
            }
            $rows = [];
            for ($r = 7; $r <= 506; $r++) {
                abort_if($sheet->getCell('C'.$r)->getDataType() === 'f' || $sheet->getCell('B'.$r)->getDataType() === 'f', 422);
                $name = trim((string) $sheet->getCell('C'.$r)->getValue());
                if ($name === '') {
                    $name = trim((string) $sheet->getCell('B'.$r)->getValue());
                }if ($name === '') {
                    continue;
                }
                $values = [];
                foreach (['annual_used_summary' => 'S', 'casual_used' => 'R', 'annual_carried' => 'T', 'sick_used' => 'N', 'projected_available' => 'Y', 'projected_total' => 'U', 'normal_usage_summary' => 'Q'] as $field => $column) {
                    $cell = $sheet->getCell($column.$r);
                    abort_if($cell->getDataType() === 'f', 422, 'This adapter requires static values; formula workbooks need an explicitly reviewed profile.');
                    $value = $cell->getValue();
                    abort_unless(is_numeric($value) && is_finite((float) $value), 422, 'A summary balance is missing or invalid.');
                    $values[$field] = is_float($value) ? rtrim(rtrim(sprintf('%.12F', $value), '0'), '.') : (string) $value;
                }
                $hire = $sheet->getCell('J'.$r);
                abort_if($hire->getDataType() === 'f', 422);
                $value = $hire->getValue();
                $date = $this->hireDate($value, is_numeric($value) ? 'excel_serial' : 'dmy');
                foreach (['W', 'X'] as $column) {
                    $cell = $sheet->getCell($column.$r);
                    abort_if($cell->getDataType() === 'f', 422, 'Unlabelled formula components require a reviewed mapping profile.');
                    $value = $cell->getValue();
                    $values['unlabelled_'.$column] = is_numeric($value) && is_finite((float) $value) ? bcadd(sprintf('%.12F', (float) $value), '0', 12) : null;
                }
                $checks = ['usage_components_agree' => bccomp(bcadd($values['normal_usage_summary'], $values['casual_used'], 12), $values['annual_used_summary'], 8) === 0, 'projection_arithmetic_agrees' => bccomp(bcsub($values['projected_total'], $values['annual_used_summary'], 12), $values['projected_available'], 8) === 0, 'unlabelled_components_require_attribution' => $values['unlabelled_W'] !== null || $values['unlabelled_X'] !== null];
                $rows[] = ['source_row' => $r, 'source_name' => $name, 'hire_date' => $date, 'source_values' => $values, 'source_checks' => $checks,
                    'review_required' => ['current_available', 'pending_reservations', 'annual_usage_including_settled_sick', 'sick_allowance_and_already_settled_liability', 'covered_grant_interval']];
            }
            abort_unless(count($rows) > 0, 422, 'No employee summary rows were found.');

            return ['adapter' => 'misrconsult_dbsummary_xls_v1', 'year' => (int) $year, 'file_sha256' => hash_file('sha256', $file->getRealPath()), 'rows' => $rows,
                'semantics' => ['annual_available' => 'Y is a year-end projection; supply a reviewed current opening value.', 'annual_used' => 'S combines normal and accidental usage; confirm whether settled sick amounts are included.', 'annual_pending' => 'Not represented: explicitly supply reviewed pending reservations.', 'sick_settled_days' => 'Not represented: do not infer settled liability from annual usage.']];
        } finally {
            $book->disconnectWorksheets();
        }
    }

    public function stageMisrconsult(User $actor, UploadedFile $file, array $data): BalanceImportBatch
    {
        $preview = $this->misrconsultPreview($actor, $file);
        $review = validator($data, ['file_sha256' => ['required', 'in:'.$preview['file_sha256']], 'reviewed_rows' => ['required', 'array', 'min:1', 'max:500'],
            'reviewed_rows.*' => ['array:source_row,amounts,usage_semantics_confirmed'], 'reviewed_rows.*.source_row' => ['required', 'integer', 'distinct'],
            'reviewed_rows.*.amounts' => ['required', 'array'], 'reviewed_rows.*.usage_semantics_confirmed' => ['required', 'accepted']])->validate();
        $rows = [];
        $sources = [];
        foreach ($review['reviewed_rows'] as $row) {
            $source = collect($preview['rows'])->firstWhere('source_row', $row['source_row']);
            abort_unless($source, 422);
            $rows[] = ['source_name' => $source['source_name'], 'hire_date' => $source['hire_date'], 'amounts' => $row['amounts']];
            $sources[] = $row['source_row'];
        }
        abort_unless((int) ($data['year'] ?? 0) === $preview['year'], 422);

        return DB::transaction(function () use ($actor, $data, $rows, $sources, $preview) {
            $batch = $this->imports->stage($actor, array_merge($data, ['adapter' => 'normalized_opening_v1', 'rows' => $rows]));
            $metadata = $batch->metadata;
            if (! isset($metadata['workbook'])) {
                $metadata['workbook'] = ['adapter' => $preview['adapter'], 'file_sha256' => $preview['file_sha256'], 'source_rows' => $sources, 'projection_not_used_automatically' => true, 'usage_semantics_confirmed' => true];
                $batch->update(['metadata' => $metadata]);
            }

            return $batch;
        });
    }

    public function saveProfile(User $actor, array $data): int
    {
        $fields = 'source_name,hire_date,annual_available,annual_used,annual_pending,annual_carried,casual_used,sick_allowance,sick_used,sick_settled_days,compensatory_minutes,overtime_minutes,regular_used_minutes';
        $data = validator($data, ['name' => ['required', 'string', 'max:100'], 'reason' => ['required', 'string', 'min:5', 'max:1000'], 'semantics_confirmed' => ['required', 'accepted'],
            'mapping' => ['required', 'array:header_row,first_row,last_row,date_encoding,formula_mode,columns'], 'mapping.header_row' => ['required', 'integer', 'min:1'],
            'mapping.first_row' => ['required', 'integer', 'gt:mapping.header_row'], 'mapping.last_row' => ['required', 'integer', 'gte:mapping.first_row', 'max:65536'],
            'mapping.date_encoding' => ['required', 'in:iso,dmy,excel_serial'], 'mapping.formula_mode' => ['required', 'in:reject,confirmed_cached_values'],
            'mapping.columns' => ['required', 'array:'.$fields], 'mapping.columns.*' => ['array:column,header,header_row'], 'mapping.columns.*.header_row' => ['sometimes', 'integer', 'gte:mapping.header_row', 'lt:mapping.first_row'], 'mapping.columns.*.column' => ['required', 'regex:/^[A-Z]{1,2}$/'],
            'mapping.columns.*.header' => ['required', 'string', 'max:200'], 'mapping.columns.source_name' => ['required', 'array'], 'mapping.columns.annual_available' => ['required', 'array'],
            'mapping.columns.annual_used' => ['required', 'array'], 'mapping.columns.annual_pending' => ['required', 'array']])->validate();
        abort_unless($data['mapping']['last_row'] - $data['mapping']['first_row'] < 500, 422);
        $columns = array_column($data['mapping']['columns'], 'column');
        abort_unless(count(array_unique($columns)) === count($columns), 422);
        foreach ($columns as $column) {
            abort_if(Coordinate::columnIndexFromString($column) > 256, 422);
        }
        ksort($data['mapping']['columns']);
        $hash = hash('sha256', json_encode($data['mapping'], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($actor, $data, $hash) {
            $actor = $this->policies->authorize($actor, 'balances.import.manage', true);
            if ($old = DB::table('balance_import_profiles')->where('company_id', $actor->company_id)->where('mapping_hash', $hash)->value('id')) {
                return $old;
            }
            $id = DB::table('balance_import_profiles')->insertGetId(['company_id' => $actor->company_id, 'name' => $data['name'], 'mapping' => json_encode($data['mapping'], JSON_THROW_ON_ERROR),
                'mapping_hash' => $hash, 'created_by' => $actor->id, 'reason' => $data['reason'], 'created_at' => now(), 'updated_at' => now()]);
            $this->audit->log('balance.import_profile_approved', null, null, ['profile_id' => $id, 'mapping_hash' => $hash], $actor, $data['reason']) ?? throw new \RuntimeException('A mapping approval requires audit history.');

            return $id;
        });
    }

    public function stage(User $actor, UploadedFile $file, int $profileId, array $data): BalanceImportBatch
    {
        $this->policies->authorize($actor, 'balances.import.manage');
        $profile = DB::table('balance_import_profiles')->where('company_id', $actor->company_id)->where('id', $profileId)->first();
        abort_unless($profile, 404);
        $mapping = json_decode($profile->mapping, true, flags: JSON_THROW_ON_ERROR);
        $book = $this->load($file, $mapping['header_row'], $mapping['first_row'], $mapping['last_row']);
        try {
            $sheet = $book->getSheetByName('DBSUMMARY');
            foreach ($mapping['columns'] as $binding) {
                $cell = $sheet->getCell($binding['column'].($binding['header_row'] ?? $mapping['header_row']));
                abort_unless($cell->getDataType() !== 'f' && trim((string) $cell->getValue()) === $binding['header'], 422, 'Headers changed; approve a new mapping.');
            }
            $rows = [];
            for ($r = $mapping['first_row']; $r <= $mapping['last_row']; $r++) {
                $name = $sheet->getCell($mapping['columns']['source_name']['column'].$r);
                if ($name->getDataType() !== 'f' && trim((string) $name->getValue()) === '') {
                    continue;
                }
                $row = ['amounts' => []];
                foreach ($mapping['columns'] as $field => $binding) {
                    $cell = $sheet->getCell($binding['column'].$r);
                    $value = $cell->getValue();
                    if ($cell->getDataType() === 'f') {
                        abort_unless($mapping['formula_mode'] === 'confirmed_cached_values', 422, 'Formulae require explicit cached-value confirmation.');
                        $value = $cell->getOldCalculatedValue();
                        abort_if($value === null || is_array($value) || is_bool($value) || (is_string($value) && str_starts_with($value, '#')), 422, 'Missing or invalid cached value.');
                    }
                    if ($field === 'source_name') {
                        $row[$field] = trim((string) $value);
                    } elseif ($field === 'hire_date' && $value !== null && $value !== '') {
                        $row[$field] = $this->hireDate($value, $mapping['date_encoding']);
                    } elseif ($field !== 'hire_date') {
                        abort_unless(is_numeric($value) && is_finite((float) $value), 422, 'Mapped balance cells need explicit numeric values.');
                        $row['amounts'][$field] = is_float($value) ? rtrim(rtrim(sprintf('%.12F', $value), '0'), '.') : (string) $value;
                    }
                }
                if (($row['source_name'] ?? '') !== '') {
                    $rows[] = $row;
                }
            }

            return DB::transaction(function () use ($actor, $data, $rows, $profile, $file) {
                $batch = $this->imports->stage($actor, array_merge($data, ['adapter' => 'normalized_opening_v1', 'rows' => $rows]));
                $metadata = $batch->metadata;
                if (! isset($metadata['workbook'])) {
                    $metadata['workbook'] = ['adapter' => 'misrconsult_dbsummary_xls_v1', 'profile_id' => $profile->id, 'mapping_hash' => $profile->mapping_hash, 'file_sha256' => hash_file('sha256', $file->getRealPath())];
                    $batch->update(['metadata' => $metadata]);
                }

                return $batch;
            });
        } finally {
            $book->disconnectWorksheets();
        }
    }
}
