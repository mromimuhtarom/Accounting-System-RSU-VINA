<?php

namespace App\Services;

use App\Http\Controllers\Accounting\ExpenseController;
use App\Http\Controllers\Accounting\ReceiptController;
use App\Models\CashBankAccount;
use App\Models\ChartAccount;
use App\Models\Expense;

use App\Models\Guarantor;
use App\Models\Receipt;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Carbon\CarbonImmutable;

class SmartExcelImport
{
    public const MAX_ROWS = 5000;

    public function fields(string $module): array
    {
        if ($module === 'referrals') return [
            'expense_date'=>'Tanggal|Tanggal Transaksi|Date', 'referral_recipient_id'=>'Penerima Referral|Nama Penerima|Penerima Referal',
            'referral_patient_name'=>'Nama Pasien|Pasien', 'referral_medical_record_no'=>'No RM|Nomor RM',
            'referral_procedure'=>'Tindakan|Jenis Tindakan|SC RI', 'amount'=>'Nominal|Nominal Referral|Jumlah',
            'description'=>'Keterangan|Deskripsi',
            'payment_method'=>'Metode Pembayaran|Metode', 'cash_bank_account_id'=>'Kas Bank|Kas/Bank', 'expense_no'=>'Nomor Transaksi|No Transaksi',
        ];
        $common = ['amount' => 'Nominal|Jumlah|Total|Nilai|Jumlah Bayar', 'payment_method' => 'Metode Pembayaran|Payment Method', 'cash_bank_account_id' => 'Kas Bank|Rekening|Akun Kas|Cash Bank Account', 'guarantor_id' => 'Penjamin|Guarantor', 'service_type' => 'Jenis Layanan|Service Type'];

        return $module === 'receipts'
            ? array_merge(['transaction_date' => 'Tanggal|Tanggal Transaksi|Date', 'chart_account_id' => 'Akun|Kode COA|COA|Akun Pendapatan|Kode', 'notes' => 'Keterangan|Deskripsi|Description', 'doctor_name' => 'Dokter|N.Dokter|Nama Dokter', 'hd' => 'HD', 'rs' => 'RS', 'transaction_no' => 'Nomor Transaksi|No Transaksi|Transaction No'], $common)
            : array_merge(['expense_date' => 'Tanggal|Tanggal Transaksi|Date', 'chart_account_id' => 'COA|Kode COA|Kode|Akun|Kategori|Kategori Pengeluaran|Category', 'description' => 'Keterangan|Deskripsi|Description', 'reference_no' => 'Referensi|No Referensi', 'expense_no' => 'Nomor Transaksi|No Transaksi|Expense No'], array_diff_key($common, array_flip(['guarantor_id', 'service_type'])));
    }

    public function read(string $path, bool $multiple = false, ?string $sheet = null): array
    {
        try {
            $type = IOFactory::identify($path, [IOFactory::READER_XLS, IOFactory::READER_XLSX]);
            if ($type === IOFactory::READER_XLSX) {
                $zip = new \ZipArchive;
                if ($zip->open($path) !== true) {
                    throw new \RuntimeException('Arsip Excel rusak.');
                }
                try {
                    $size = 0;
                    for ($i = 0; $i < $zip->numFiles; $i++) {
                        $size += $zip->statIndex($i)['size'];
                    }
                    if ($size > 64 * 1024 * 1024) {
                        throw new \RuntimeException('Ukuran Excel setelah ekstraksi melebihi 64 MB.');
                    }
                } finally {
                    $zip->close();
                }
            }
            $reader = IOFactory::createReader($type);
            $info = $reader->listWorksheetInfo($path);
            $selected = $sheet !== null
                ? array_filter($info, fn ($tab) => strcasecmp($tab['worksheetName'], $sheet) === 0)
                : ($multiple ? $info : array_slice($info, 0, 1));
            if (!$selected) {
                throw new \RuntimeException('Worksheet yang dipilih tidak ditemukan.');
            }
            if (array_sum(array_column($selected, 'totalRows')) > 20000
                || max(array_column($selected, 'totalRows')) > self::MAX_ROWS + 30
                || max(array_column($selected, 'totalColumns')) > 80) {
                throw new \RuntimeException('Worksheet terlalu besar. Unggah satu worksheet, maksimal 5.000 baris data dan 80 kolom.');
            }
            $reader->setLoadSheetsOnly(array_column($selected, 'worksheetName'));
            $reader->setReadDataOnly(true);
            $book = $reader->load($path);
            // Read literal values only: never evaluate formulas or external links.
            $rows = [];
            foreach ($book->getAllSheets() as $tab) {
                $rows[$tab->getTitle()] = $tab->toArray(null, false, false, false);
            }
            $book->disconnectWorksheets();

            return $multiple ? $rows : reset($rows);
        } catch (\Throwable $e) {
            throw ValidationException::withMessages(['file' => 'File tidak dapat dibaca sebagai Excel .xlsx/.xls. '.$e->getMessage()]);
        }
    }

    public function groupedRows(array $sheets, string $module, array $defaults): ?array
    {
        $fields = $this->fields($module);
        $dateField = $module === 'receipts' ? 'transaction_date' : 'expense_date';
        $description = $module === 'receipts' ? 'notes' : 'description';
        $columns = [$dateField, 'chart_account_id', $description, ...($module === 'receipts'
            ? ['doctor_name', 'hd', 'rs', 'amount', 'guarantor_id', 'service_type', 'payment_method', 'cash_bank_account_id', 'transaction_no']
            : ['amount', 'payment_method', 'cash_bank_account_id', 'reference_no', 'expense_no'])];
        $headers = array_map(fn ($field) => explode('|', $fields[$field])[0], $columns);
        $rows = $sources = $ignoredSheets = [];
        $grouped = false;
        foreach ($sheets as $name => $sheetRows) {
            $date = null;
            preg_match('/(?:^|\D)(\d{4})$/', $name, $sheetYear);
            $mapping = [];
            $recognized = false;
            $numberHeader = false;
            foreach ($sheetRows as $index => $raw) {
                $label = trim((string) ($raw[0] ?? ''));
                if ($heading = $this->groupedDate($label)) {
                    $date = $heading;
                    continue;
                }
                if ($date === null) {
                    continue;
                }
                $first = $this->normalize($label);
                if (in_array($first, ['kode', 'coa', 'kodecoa', 'akun', 'no'], true)) {
                    $header = $this->mapping($raw, $module);
                    if (!in_array($dateField, $header, true) && !array_diff([$description, 'amount'], $header)) {
                        $numberHeader = $first === 'no' && !in_array('chart_account_id', $header, true);
                        $mapping = $header;
                        $recognized = $grouped = true;
                    }
                    continue;
                }
                if (!$mapping) {
                    continue;
                }
                $sourceDate = isset($sheetYear[1]) && !str_starts_with($date, $sheetYear[1].'-')
                    ? $date.' (tahun berbeda dari worksheet)'
                    : $date;
                $data = array_replace($defaults, [$dateField => $sourceDate]);
                foreach ($mapping as $column => $field) {
                    if (filled($raw[$column] ?? null)) {
                        $data[$field] = $raw[$column];
                    }
                }
                if ($numberHeader && preg_match('/^\d+(?:\.[\da-z]+)+$/i', $label)) {
                    $data['chart_account_id'] = $label;
                }
                $note = trim((string) ($data[$description] ?? ''));
                if (($note === '' && ($data['chart_account_id'] ?? '') === '')
                    || $this->isSummary($note, $module) || $this->isSummary($label, $module)) {
                    continue;
                }
                if (count($rows) >= self::MAX_ROWS) {
                    throw ValidationException::withMessages(['file' => 'Lebih dari 5.000 transaksi. Isi nama Worksheet, misalnya nama tab bulan, lalu impor per worksheet.']);
                }
                $rows[] = array_map(fn ($field) => $data[$field] ?? null, $columns);
                $sources[] = $name.' · '.($index + 1);
            }
            if (!$recognized) {
                $ignoredSheets[] = $name;
            }
        }

        return $grouped ? compact('headers', 'rows', 'sources', 'ignoredSheets') : null;
    }

    private function groupedDate(string $label): ?string
    {
        if (!preg_match('/^(?:(?:senin|selasa|rabu|kamis|jumat|jum.at|sabtu|minggu)\s*,?\s*)?(\d{1,2})\s+([a-z]+)\s+(\d{4})$/i', $label, $parts)) {
            return null;
        }
        $month = str_ireplace('Pebruari', 'Februari', $parts[2]);
        try {
            $date = CarbonImmutable::createFromLocaleFormat('!j F Y', 'id', ((int) $parts[1])." {$month} {$parts[3]}");
            return $date && $date->day === (int) $parts[1] ? $date->toDateString() : null;
        } catch (\Exception) {
            return null;
        }
    }

    private function isSummary(string $label, string $module): bool
    {
        return ($module === 'receipts' && in_array($this->normalize($label), ['saldo', 'saldoawal', 'saldoakhir'], true))
            || preg_match('/^(?:(?:sub\s*)?total|jumlah|saldo\s+(?:harian|tercatat|terakhir))(?:\s+(?:harian|bulanan|pemasukan|pendapatan|penerimaan|pengeluaran|bulan|per).*)?$/i', $label);
    }

    public function groupedTemplate(string $module)
    {
        $income = $module === 'receipts';
        $name = $income ? 'Pemasukan' : 'Pengeluaran';
        $date = CarbonImmutable::today('Asia/Jakarta')->locale('id');
        $month = $date->isoFormat('MMMM YYYY');
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet()->setTitle($month);
        $last = $income ? 'F' : 'C';
        $sheet->mergeCells("A1:{$last}2")->setCellValue('A1', strtoupper("{$name} {$month}"));
        $sheet->getStyle("A1:{$last}2")->applyFromArray([
            'font' => ['bold' => true, 'size' => 18, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => '163451']],
        ]);
        $sheet->setCellValue('A4', $date->isoFormat('dddd, DD MMMM YYYY'));
        $sheet->fromArray($income ? ['Kode', 'Keterangan', 'N.Dokter', 'HD', 'RS', 'Jumlah']
            : ['Kode', 'Keterangan', 'Jumlah'], null, 'A5');
        $sheet->getStyle("A5:{$last}5")->getFont()->setBold(true);
        $sheet->getColumnDimension('B')->setWidth(78);
        $sheet->getColumnDimension($last)->setWidth(22);
        $sheet->getStyle("A6:A30")->getNumberFormat()->setFormatCode('@');
        $sheet->getStyle("{$last}6:{$last}30")->getNumberFormat()->setFormatCode('#,##0.00');

        return response()->streamDownload(function () use ($book) {
            try {
                (new Xlsx($book))->save('php://output');
            } finally {
                $book->disconnectWorksheets();
            }
        }, "Template_{$name}.xlsx", ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    public function normalize($value): string
    {
        return preg_replace('/[^a-z0-9]/', '', strtolower(trim((string) $value)));
    }

    public function mapping(array $headers, string $module): array
    {
        $mapping = [];
        $used = [];
        $aliasesByHeader = [];
        foreach ($this->fields($module) as $field => $aliases) {
            foreach ([$field, ...explode('|', $aliases)] as $alias) {
                $aliasesByHeader[$this->normalize($alias)] ??= $field;
            }
        }
        $normalized = array_map($this->normalize(...), $headers);
        if ($module === 'expenses') {
            foreach ($normalized as $i => $header) {
                if (in_array($header, ['coa', 'kodecoa', 'chartaccountid'], true)) {
                    $mapping[$i] = 'chart_account_id';
                    $used['chart_account_id'] = true;
                    break;
                }
            }
        }
        foreach ($normalized as $i => $header) {
            $field = $aliasesByHeader[$header] ?? null;
            if ($field !== null && !isset($used[$field])) {
                $mapping[$i] = $field;
                $used[$field] = true;
            }
        }
        ksort($mapping);
        return $mapping;
    }

    public function masters(string $module): array
    {
        if ($module === 'referrals') return [
            'referral_recipient_id'=>\App\Models\ReferralRecipient::where('is_active', true)->get(),
            'cash_bank_account_id'=>CashBankAccount::where('is_active', true)->get(),
        ];
        return $module === 'receipts' ? [
            'chart_account_id' => ChartAccount::where('is_active', true)->where('type', 'REVENUE')->get(),
            'cash_bank_account_id' => CashBankAccount::where('is_active', true)->get(),
            'guarantor_id' => request()->routeIs('insurance.receipts.*')
                ? Guarantor::whereIn('category', Guarantor::INSURANCE_CATEGORIES)->get()
                : Guarantor::all(),
        ] : [
            'chart_account_id' => ChartAccount::where('is_active', true)->where('type', 'EXPENSE')->where('is_referral', false)->get(['id', 'code', 'name']),
            'cash_bank_account_id' => CashBankAccount::where('is_active', true)->get(),
        ];
    }

    public function infer(array $headers, array $rows, string $module): array
    {
        $mapping = $this->mapping($headers, $module);
        $dateField = $module === 'receipts' ? 'transaction_date' : 'expense_date';
        $candidates = [$dateField => [], 'amount' => []];
        foreach ($headers as $column => $header) {
            if (isset($mapping[$column])) {
                continue;
            }
            $values = array_values(array_filter(array_column(array_slice($rows, 0, 20), $column), fn ($v) => $v !== null && $v !== ''));
            if (! $values) {
                continue;
            }
            $dates = $amounts = 0;
            foreach ($values as $value) {
                // Plain numbers can be IDs or Excel dates; do not infer dates from numbers.
                try {
                    if (! is_numeric($value)) {
                        $this->date($value);
                        $dates++;
                    }
                } catch (\Throwable) {
                }
                try {
                    $this->amount($value);
                    $amounts++;
                } catch (\Throwable) {
                }
            }
            if ($dates === count($values)) {
                $candidates[$dateField][] = $column;
            } elseif ($amounts === count($values)) {
                $candidates['amount'][] = $column;
            }
        }
        foreach ($candidates as $field => $columns) {
            if (! in_array($field, $mapping, true) && count($columns) === 1) {
                $mapping[$columns[0]] = $field;
            }
        }

        return $mapping;
    }

    public function date($value): string
    {
        if (is_numeric($value) && $value > 0 && $value < 100000) {
            return Date::excelToDateTimeObject((float) $value)->format('Y-m-d');
        }
        foreach (['Y-m-d', 'd/m/Y', 'd-m-Y', 'Y/m/d', 'd.m.Y'] as $format) {
            $date = \DateTimeImmutable::createFromFormat('!'.$format, (string) $value);
            if ($date && $date->format($format) === (string) $value) {
                return $date->format('Y-m-d');
            }
        }
        throw new \RuntimeException('Tanggal tidak valid; gunakan YYYY-MM-DD atau DD/MM/YYYY.');
    }

    public function amount($value): string
    {
        if (is_int($value) || is_float($value)) {
            $value = number_format($value, 2, '.', '');
        }
        $value = trim(preg_replace('/^(Rp\.?|IDR)\s*/i', '', trim((string) $value)));
        $value = str_replace(' ', '', $value);
        if (preg_match('/^\d{1,3}(\.\d{3})+(,\d{1,2})?$/', $value)) {
            $value = str_replace(',', '.', str_replace('.', '', $value));
        } elseif (preg_match('/^\d{1,3}(,\d{3})+(\.\d{1,2})?$/', $value)) {
            $value = str_replace(',', '', $value);
        } elseif (preg_match('/^\d+,\d{1,2}$/', $value)) {
            $value = str_replace(',', '.', $value);
        }
        if (! preg_match('/^\d+(\.\d{1,2})?$/', $value) || (float) $value <= 0 || (float) $value > 999999999999.99) {
            throw new \RuntimeException('Nominal tidak valid atau melebihi batas.');
        }

        return number_format((float) $value, 2, '.', '');
    }

    public function preview(array $rows, array $mapping, string $module, Request $request, array $overrides = []): array
    {
        $fields = $this->fields($module);
        $masters = $this->masters($module);
        $lookup = [];
        foreach ($masters as $field => $records) {
            $lookup[$field] = [
                $records->keyBy('id'),
                $records->groupBy(fn ($record) => $this->normalize($record->code)),
                $records->groupBy(fn ($record) => $this->masterName($field, $record->name)),
            ];
        }
        $controller = match ($module) {
            'expenses' => app(ExpenseController::class),
            'referrals' => app(\App\Http\Controllers\Accounting\ReferralExpenseController::class),
            default => $request->routeIs('cashier.*', 'insurance.receipts.*')
                ? app(\App\Http\Controllers\Cashier\ReceiptController::class) : app(ReceiptController::class),
        };
        $result = [];
        $seen = [];
        $mapped = array_filter($mapping, fn ($v) => $v !== null && $v !== '');
        if (count($mapped) !== count(array_unique($mapped)) || array_diff($mapped, array_keys($fields))) {
            throw ValidationException::withMessages(['mapping' => 'Setiap field hanya boleh dipetakan satu kali.']);
        }
        foreach ($rows as $index => $raw) {
            if (! array_filter($raw, fn ($v) => $v !== null && trim((string) $v) !== '')) {
                continue;
            }
            $data = [];
            $errors = [];
            $warnings = [];
            foreach ($mapped as $column => $field) {
                $value = trim((string) ($raw[$column] ?? ''));
                $data[$field] = $value === '' ? null : $value;
            }
            if ($module === 'receipts' && $this->isSummary($data['notes'] ?? '', $module)) {
                continue;
            }
            try {
                $dateField = $module === 'receipts' ? 'transaction_date' : 'expense_date';
                $data[$dateField] = $this->date($data[$dateField] ?? '');
                $data['amount'] = $this->amount($data['amount'] ?? '');
                foreach ($lookup as $field => [$ids, $codes, $names]) {
                    if (($data[$field] ?? '') === '' && empty($overrides[$index][$field])) {
                        continue;
                    }
                    $value = $overrides[$index][$field] ?? $data[$field];
                    // IDs and unique codes take precedence; normalized names require one match.
                    $match = $ids->get((string) $value);
                    $matches = $codes->get($this->normalize($value)) ?? $names->get($this->masterName($field, (string) $value));
                    if (!$match && $matches?->count() !== 1) {
                        throw new \RuntimeException($field.': tidak ditemukan atau ambigu; pilih data master pada baris ini.');
                    }
                    $data[$field] = ($match ?? $matches->first())->id;
                }
                if (isset($data['payment_method'])) {
                    $data['payment_method'] = strtoupper($data['payment_method']);
                }
                $rowRequest = Request::create($request->path(), 'POST', $data);
                $rowRequest->setUserResolver(fn () => $request->user());
                $rowRequest->setRouteResolver(fn () => $request->route());
                if ($module === 'referrals') $data['referral_procedure'] = strtoupper($data['referral_procedure'] ?? '');
                $validated = in_array($module, ['expenses', 'referrals'], true) ? $controller->validated($rowRequest) : $controller->validatedData($rowRequest);
                $extra = Validator::make($data, [
                    'payment_method' => ['nullable', 'in:CASH,TRANSFER,QRIS,CARD,GUARANTOR'],
                    'cash_bank_account_id' => ['nullable', 'exists:cash_bank_accounts,id'],
                    'guarantor_id' => ['nullable', 'exists:guarantors,id'],
                    'service_type' => ['nullable', 'in:RAWAT_JALAN,RAWAT_INAP,MCU,LAINNYA'],
                    'transaction_no' => ['nullable', 'string', 'max:100'], 'expense_no' => ['nullable', 'string', 'max:100'],
                ])->validate();
                $data = array_merge($validated, $extra);
                if ($module === 'receipts' && empty($data['payment_method'])) {
                    $warnings[] = 'Metode pembayaran kosong; jurnal menunggu kelengkapan.';
                }
            } catch (ValidationException $e) {
                $errors = $e->validator->errors()->all();
            } catch (\Throwable $e) {
                $errors[] = $e->getMessage();
            }
            $key = hash('sha256', json_encode($data));
            $duplicate = ! $errors && (isset($seen[$key]) || $this->duplicate($data, $module));
            if (! $errors) {
                $seen[$key] = true;
            }
            $result[$index] = ['raw' => $raw, 'data' => $data, 'status' => $errors ? 'Error' : ($duplicate ? 'Duplicate' : ($warnings ? 'Warning' : 'Valid')), 'messages' => array_merge($errors, $warnings)];
        }

        return $result;
    }

    private function masterName(string $field, string $name): string
    {
        return $field === 'referral_recipient_id' ? \App\Models\ReferralRecipient::normalizeName($name) : $this->normalize($name);
    }

    public function duplicate(array $data, string $module): bool
    {
        $receipt = $module === 'receipts';
        $model = $receipt ? Receipt::query() : Expense::query();
        $number = $receipt ? 'transaction_no' : 'expense_no';
        if (! empty($data[$number]) && (clone $model)->where($number, $data[$number])->exists()) {
            return true;
        }
        if ($module === 'referrals') {
            foreach (['expense_date','referral_recipient_id','referral_medical_record_no','referral_procedure','amount','cash_bank_account_id'] as $key) $model->where($key, $data[$key] ?? null);
            return $model->where('expense_type', 'REFERRAL')->exists();
        }
        $keys = $receipt ? ['transaction_date', 'chart_account_id', 'notes', 'amount'] : ['expense_date', 'chart_account_id', 'description', 'amount', 'cash_bank_account_id'];
        foreach ($keys as $key) {
            if (in_array($key, ['transaction_date', 'expense_date'], true) && isset($data[$key])) {
                $model->whereBetween($key, [$data[$key], $data[$key].' 23:59:59.999999']);
            } else {
                $model->where($key, $data[$key] ?? null);
            }
        }

        return $model->exists();
    }
}
