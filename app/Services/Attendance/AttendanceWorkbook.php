<?php

namespace App\Services\Attendance;

use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Reader\Xls;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\Shared\OLERead;
use ZipArchive;

final class AttendanceWorkbook
{
    public const MAX_ROWS = 2000;

    public const MAX_BYTES = 2097152;

    public function parse(UploadedFile $file): array
    {
        $path = $file->getRealPath();
        $extension = strtolower($file->getClientOriginalExtension());
        self::check($file->isValid() && $path && in_array($extension, ['xls', 'xlsx'], true), 'unsupported_workbook');
        self::check($file->getSize() > 0 && $file->getSize() <= self::MAX_BYTES, 'workbook_limit');
        $data = @file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
        self::check(is_string($data) && $data !== '' && strlen($data) <= self::MAX_BYTES, 'invalid_workbook');

        if ($extension === 'xls' && str_starts_with($data, "\x09\x08\x06\x00")) {
            $cells = $this->legacy($data);
            $format = 'legacy_xls';
        } else {
            $cells = $this->standard($path, $data, $extension);
            $format = $extension;
        }

        self::check(array_map(self::key(...), $cells[0] ?? []) === ['name', 'clock in', 'clock out'], 'attendance_headers');

        $rows = [];
        $department = null;
        $blank = 0;
        $groups = [];
        $afterBreak = true;
        $lastObservation = 0;
        foreach ($cells as $index => [$name, $rawIn, $rawOut]) {
            if ((string) $rawIn !== '' || (string) $rawOut !== '' || (self::key((string) $name) !== '' && ! self::numbered((string) $name))) {
                $lastObservation = $index;
            }
        }
        foreach (array_slice($cells, 1) as $index => [$name, $rawIn, $rawOut]) {
            $name = (string) $name;
            $key = self::key($name);
            $noTimes = trim((string) $rawIn) === '' && trim((string) $rawOut) === '';
            if ($key === '' && $noTimes) {
                $blank++;
                $afterBreak = true;

                continue;
            }
            $numbered = self::numbered($name);
            if ($noTimes && $numbered && $afterBreak && $index + 1 < $lastObservation && ! isset($groups[$key])) {
                $department = $name;
                $groups[$key] = ['row' => $index + 2, 'name' => $name];
                $afterBreak = false;

                continue;
            }

            $in = self::time($rawIn);
            $out = self::time($rawOut);
            $issue = match (true) {
                $key === '', $noTimes && $numbered, in_array($key, ['name', 'clock in', 'clock out'], true) => 'classification',
                trim((string) $rawIn) !== '' && $in === null, trim((string) $rawOut) !== '' && $out === null => 'invalid_time',
                $in !== null && $out !== null && $out < $in => 'reversed_time',
                default => null,
            };
            $identity = hash('sha256', json_encode([$key, self::key($department ?? '')], JSON_THROW_ON_ERROR));
            $rows[] = [
                'row' => $index + 2, 'name' => $name, 'department' => $department, 'identity' => $identity,
                'raw_in' => (string) $rawIn, 'raw_out' => (string) $rawOut, 'clock_in' => $in, 'clock_out' => $out, 'issue' => $issue,
            ];
            $afterBreak = false;
        }
        self::check($rows !== [], 'attendance_empty');

        return [
            'format' => $format, 'hash' => hash('sha256', $data), 'rows' => $rows,
            'groups' => array_values($groups), 'blank' => $blank,
            'fingerprint' => self::fingerprint($rows),
        ];
    }

    public static function fingerprint(array $rows): string
    {
        $normalized = array_map(fn ($row) => [
            $row['identity'], $row['clock_in'], $row['clock_out'], $row['issue'],
            $row['issue'] ? [$row['raw_in'], $row['raw_out']] : null,
        ], $rows);
        sort($normalized);

        return hash('sha256', json_encode($normalized, JSON_THROW_ON_ERROR));
    }

    public static function key(string $value): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $value) ?? ''));
    }

    private static function numbered(string $name): bool
    {
        return preg_match('/^\p{Nd}+\s+[\p{L}].*$/u', self::key($name)) === 1;
    }

    private static function time(string|int|float $value): ?string
    {
        if (is_int($value) || is_float($value)) {
            $minutes = (int) round($value * 1440);

            return $value >= 0 && $minutes < 1440 && abs($value * 1440 - $minutes) < 0.00001
                ? sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60) : null;
        }

        return preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/D', trim($value), $parts)
            ? str_pad($parts[1], 2, '0', STR_PAD_LEFT).':'.$parts[2] : null;
    }

    private function legacy(string $bytes): array
    {
        $offset = 0;
        $cells = [];
        $metadata = [0x0809 => [6], 0x0200 => [10], 0x0031 => [10], 0x0015 => [14], 0x001E => [8, 10, 11, 13, 22], 0x0043 => [4], 0x0024 => [4]];
        $trailer = 0;
        while ($offset + 4 <= strlen($bytes)) {
            $record = unpack('vtype/vsize', $bytes, $offset);
            $start = $offset;
            $offset += 4 + $record['size'];
            self::check($offset <= strlen($bytes), 'invalid_workbook');
            $payload = substr($bytes, $start + 4, $record['size']);
            $type = $record['type'];
            if ($type === 0x000A) {
                self::check($payload === '' && $offset === strlen($bytes) && $trailer === 3, 'invalid_workbook');

                return $cells;
            }
            if ($type !== 0x0004) {
                self::check(in_array($record['size'], $metadata[$type] ?? [], true), 'unsupported_workbook');
                if ($type === 0x0809) {
                    self::check($start === 0 && $payload === "\x00\x00\x10\x00\x00\x00", 'unsupported_workbook');
                } elseif ($type === 0x0024) {
                    self::check($cells !== [] && count(end($cells)) === 3 && $trailer < 3 && unpack('v', $payload)[1] === $trailer, 'invalid_workbook');
                    $trailer++;
                } else {
                    self::check($cells === [], 'invalid_workbook');
                }

                continue;
            }

            self::check($trailer === 0 && $record['size'] >= 8, 'invalid_workbook');
            $cell = unpack('vrow/vcolumn/Cattributes/Cformat/Cfont/Clength', $payload);
            $row = $cell['row'];
            $column = $cell['column'];
            self::check($row < self::MAX_ROWS && $column < 3, 'workbook_limit');
            $position = $row * 3 + $column;
            $expected = count($cells) * 3;
            if ($column === 0) {
                self::check($cells === [] || count(end($cells)) === 3, 'invalid_workbook');
            } else {
                $expected -= 3 - count($cells[$row] ?? []);
            }
            self::check($position === $expected && $record['size'] === 8 + $cell['length']
                && in_array($cell['attributes'], [0x40, 0x41], true) && $cell['format'] === 0 && $cell['font'] === 0, 'invalid_workbook');
            $value = iconv('CP1256', 'UTF-8', substr($payload, 8));
            self::check(is_string($value) && ! preg_match('/[\p{Cc}\x{FFFD}]/u', $value), 'invalid_workbook');
            $cells[$row][$column] = $value;
        }

        self::check(false, 'invalid_workbook');

        return [];
    }

    private function standard(string $path, string $bytes, string $extension): array
    {
        if ($extension === 'xlsx') {
            self::check(str_starts_with($bytes, "PK\x03\x04"), 'unsupported_workbook');
            $this->validateZip($path);
            $reader = new Xlsx;
        } else {
            self::check(str_starts_with($bytes, "\xd0\xcf\x11\xe0\xa1\xb1\x1a\xe1"), 'unsupported_workbook');
            $reader = new Xls;
        }
        try {
            if ($extension === 'xls') {
                $this->validateOleWorkbook($path, $bytes);
            }
            self::check($reader->canRead($path), 'unsupported_workbook');
            $info = $reader->listWorksheetInfo($path);
            self::check(count($info) === 1 && $info[0]['totalColumns'] <= 3 && $info[0]['totalRows'] <= self::MAX_ROWS, 'workbook_limit');
            $book = $reader->setReadDataOnly(true)->load($path);
            try {
                $sheet = $book->getSheet(0);
                self::check($sheet->getHighestDataRow() <= self::MAX_ROWS && in_array($sheet->getHighestDataColumn(), ['A', 'B', 'C'], true), 'workbook_limit');
                $rows = [];
                $last = $sheet->getHighestDataRow();
                for ($row = 1; $row <= $last; $row++) {
                    foreach (['A', 'B', 'C'] as $col) {
                        $cell = $sheet->getCell($col.$row);
                        self::check($cell->getDataType() !== DataType::TYPE_FORMULA, 'workbook_formula');
                        $value = $cell->getValue();
                        $value = is_int($value) || is_float($value) ? $value : (string) $value;
                        self::check(mb_strlen((string) $value) <= 255 && ! preg_match('/\p{Cc}/u', (string) $value), 'workbook_limit');
                        $rows[$row - 1][] = $value;
                    }
                }

                return $rows;
            } finally {
                $book->disconnectWorksheets();
            }
        } catch (HttpResponseException $exception) {
            throw $exception;
        } catch (\Throwable) {
            self::check(false, 'invalid_workbook');
        }

        return [];
    }

    private function validateZip(string $path): void
    {
        $zip = new ZipArchive;
        self::check($zip->open($path, ZipArchive::CHECKCONS) === true, 'invalid_workbook');
        try {
            self::check($zip->numFiles <= 128, 'workbook_limit');
            $bytes = 0;
            $seen = [];
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $entry = $zip->statIndex($index);
                self::check(is_array($entry), 'invalid_workbook');
                $name = strtolower($entry['name']);
                $bytes += $entry['size'];
                self::check(! isset($seen[$name]) && ! preg_match('~(?:^/|(?:^|/)\.{1,2}(?:/|$)|[\\\\:\x00])~', $name)
                    && ! preg_match('~(?:externallinks/|vbaproject|embeddings/)~', $name)
                    && $entry['encryption_method'] === ZipArchive::EM_NONE, 'unsupported_workbook');
                self::check($bytes <= 8 * 1024 * 1024 && $entry['size'] <= 4 * 1024 * 1024, 'workbook_limit');
                $seen[$name] = true;
            }
        } finally {
            $zip->close();
        }
    }

    private function validateOleWorkbook(string $path, string $bytes): void
    {
        self::check(strlen($bytes) >= 1024 && strlen($bytes) % 512 === 0
            && substr($bytes, 30, 4) === "\x09\x00\x06\x00", 'unsupported_workbook');
        $sectors = intdiv(strlen($bytes), 512);
        self::check(unpack('V', $bytes, 44)[1] < $sectors && unpack('V', $bytes, 72)[1] < $sectors, 'invalid_workbook');
        $ole = new OLERead;
        $ole->read($path);
        $stream = $ole->getStream($ole->wrkbook);
        self::check(is_string($stream) && str_starts_with($stream, "\x09\x08\x10\x00\x00\x06\x05\x00"), 'unsupported_workbook');
        $length = strlen($stream);
        for ($offset = 0; $offset + 4 <= $length; $offset = $end) {
            $record = unpack('vtype/vsize', $stream, $offset);
            $end = $offset + 4 + $record['size'];
            self::check($end <= $length, 'invalid_workbook');
            self::check(! in_array($record['type'], [0x0006, 0x0206, 0x0406, 0x0221, 0x04BC], true), 'workbook_formula');
            self::check($record['type'] !== 0x002F, 'unsupported_workbook');
            if ($record['type'] === 0x0085) {
                self::check($record['size'] >= 8 && $stream[$offset + 9] === "\x00", 'unsupported_workbook');
            }
        }
    }

    public static function check(bool $condition, string $code, int $status = 422): void
    {
        if (! $condition) {
            throw new HttpResponseException(response()->json(['code' => $code], $status));
        }
    }
}
