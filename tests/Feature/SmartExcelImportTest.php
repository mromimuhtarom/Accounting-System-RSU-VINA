<?php

namespace Tests\Feature;

use App\Models\ChartAccount;
use App\Models\Expense;

use App\Models\JournalEntry;
use App\Models\Receipt;
use App\Services\SmartExcelImport;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

class SmartExcelImportTest extends ExpenseAccessTest
{
    private function accounting(): void
    {
        $role = DB::table('roles')->insertGetId(['application_id' => DB::table('applications')->value('id'), 'code' => 'ACCOUNTING', 'name' => 'Accounting']);
        auth()->user()->roles()->attach($role);
        auth()->user()->unsetRelation('roles');
    }

    private function upload(array $rows, string $module = 'expenses', string $format = 'Xlsx', string $route = 'accounting.excel-import', array $query = [])
    {
        $book = new Spreadsheet;
        $book->getActiveSheet()->fromArray($rows);
        $path = tempnam(sys_get_temp_dir(), 'import-test');
        try {
            IOFactory::createWriter($book, $format)->save($path);

            return $this->post(route($route, ($route === 'insurance.receipts.excel-import' ? [] : ['module' => $module]) + $query), [
                'action' => 'upload', 'file' => new UploadedFile($path, 'test.'.strtolower($format), null, null, true),
            ]);
        } finally {
            if (is_file($path)) {
                unlink($path);
            } $book->disconnectWorksheets();
        }
    }

    private function expenseRows(): array
    {
        return [['Nominal', 'Keterangan', 'Kas Bank', 'Metode Pembayaran', 'Kategori', 'Tanggal Transaksi'], ['150.000,50', 'Import uji', 'KAS', 'CASH', '5001', '25/10/2026']];
    }

    public function test_import_returns_to_filtered_list_after_preview_pagination_and_confirmation(): void
    {
        ChartAccount::create(['code' => '4001', 'name' => 'Pendapatan', 'type' => 'REVENUE', 'normal_balance' => 'CREDIT']);
        $filters = ['date_from' => '2026-08-01', 'date_to' => '2026-08-31',
            'sort_table' => 'receipts', 'sort' => 'amount', 'direction' => 'asc', 'page' => '2'];
        $list = route('cashier.receipts.index', $filters);
        $query = ['_list' => ['route' => 'cashier.receipts.index', 'query' => $filters]];
        $entry = route('cashier.excel-import', ['module' => 'receipts'] + $query);
        $this->get($list)->assertOk()->assertSee($entry);
        $this->get($entry)->assertOk()->assertSee($list);

        $rows = [['Tanggal', 'COA', 'Keterangan', 'Nominal']];
        for ($i = 1; $i <= 21; $i++) {
            $rows[] = ['2026-08-03', '4001', 'Penerimaan '.$i, 100 + $i];
        }
        $firstPage = $this->upload($rows, 'receipts', route: 'cashier.excel-import', query: $query)->assertOk()
            ->assertSee(route('cashier.excel-import', ['module' => 'receipts', 'preview_page' => 2] + $query).'#import-preview');
        $payload = ['token' => $firstPage->viewData('token'), 'mapping' => $firstPage->viewData('mapping')];
        $plainEntry = route('cashier.excel-import', ['module' => 'receipts']);
        $secondPage = $this->post($plainEntry.'?preview_page=2', $payload + ['action' => 'page', 'preview_from' => 1])
            ->assertOk()->assertSee($entry)->assertSee($list);
        $this->assertSame(2, $secondPage->viewData('previewPage'));
        $this->post($plainEntry, $payload + ['action' => 'confirm', 'preview_from' => 2])
            ->assertRedirect($list)->assertSessionHas('success', 'Impor selesai. 21 tersimpan, 0 gagal validasi, 0 dilewati atau duplikat.');
        $this->assertDatabaseCount('receipts', 21);
    }

    public function test_smart_excel_cashier_can_import_both_modules(): void
    {
        $this->get(route('cashier.expenses.index'))->assertOk()->assertSee(route('cashier.excel-import',['module'=>'expenses']));
        $this->get(route('cashier.receipts.index'))->assertOk()->assertSee(route('cashier.excel-import',['module'=>'receipts']));
        ChartAccount::create(['code'=>'4001','name'=>'Pendapatan','type'=>'REVENUE','normal_balance'=>'CREDIT']);
        foreach (['expenses'=>$this->expenseRows(), 'receipts'=>[['Tanggal','COA','Keterangan','Nominal'],['2026-10-25','4001','Kasir impor',10000]]] as $module=>$rows) {
            $response = $this->upload($rows,$module,'Xlsx','cashier.excel-import')->assertOk();
            $this->assertSame($module === 'receipts' ? 'cashier.receipts.index' : 'cashier.expenses.index',$response->viewData('returnRoute'));
            $this->post(route('cashier.excel-import',['module'=>$module]),['action'=>'confirm','token'=>$response->viewData('token'),'mapping'=>$response->viewData('mapping')])->assertOk();
        }
        $this->assertSame(auth()->id(),Expense::firstOrFail()->created_by);
        $this->assertSame(auth()->id(),Receipt::firstOrFail()->cashier_id);
    }

    public function test_smart_excel_insurance_only_imports_insurance_receipts(): void
    {
        $user = \App\Models\User::factory()->create();
        $role = DB::table('roles')->insertGetId(['application_id'=>DB::table('applications')->value('id'),'code'=>'ASURANSI','name'=>'Asuransi']);
        $user->roles()->attach($role); $this->actingAs($user);
        $general = \App\Models\Guarantor::create(['code'=>'SELF','name'=>'Umum','category'=>'SELF_PAY']);
        $insurance = \App\Models\Guarantor::create(['code'=>'BPJS','name'=>'BPJS','category'=>'BPJS']);
        ChartAccount::create(['code'=>'4001','name'=>'Pendapatan','type'=>'REVENUE','normal_balance'=>'CREDIT']);
        $this->get(route('insurance.receipts.index'))->assertOk()->assertSee(route('insurance.receipts.excel-import'));
        $this->get(route('cashier.excel-import',['module'=>'expenses']))->assertForbidden();
        $this->get(route('accounting.excel-import',['module'=>'expenses']))->assertForbidden();
        $rows = [['Tanggal','COA','Keterangan','Nominal','Penjamin'],['2026-10-25','4001','Asuransi impor',10000,$general->code]];
        $this->upload($rows,'receipts','Xlsx','insurance.receipts.excel-import')->assertOk()->assertSee('Error');
        $rows[1][4] = '';
        $this->upload($rows,'receipts','Xlsx','insurance.receipts.excel-import')->assertOk()->assertSee('Error');
        $rows[1][4] = $insurance->code;
        $response = $this->upload($rows,'receipts','Xlsx','insurance.receipts.excel-import')->assertOk();
        $this->assertCount(1,$response->viewData('masters')['guarantor_id']);
        $this->assertSame('Warning',$response->viewData('preview')[1]['status']);
        $this->post(route('insurance.receipts.excel-import'),['action'=>'confirm','token'=>$response->viewData('token'),'mapping'=>$response->viewData('mapping')])->assertOk();
        $this->assertSame($insurance->id,Receipt::firstOrFail()->guarantor_id);
        $this->assertSame($user->id,Receipt::first()->cashier_id);
    }

    public function test_smart_excel_expense_preview_confirm_and_duplicate(): void
    {
        $this->accounting();
        $response = $this->upload($this->expenseRows())->assertOk()->assertSee('Valid');
        $this->assertSame(0, Expense::count());
        $payload = ['action' => 'confirm', 'token' => $response->viewData('token'), 'mapping' => $response->viewData('mapping')];
        $this->post(route('accounting.excel-import', ['module' => 'expenses']), $payload)->assertOk()->assertSee('Hasil Import');
        $this->assertSame('150000.50', Expense::firstOrFail()->amount);
        $this->assertNotNull(Expense::first()->journal);
        $this->upload($this->expenseRows())->assertOk()->assertSee('Duplicate');
        $this->post(route('accounting.excel-import', ['module' => 'expenses']), $payload)->assertStatus(419)
            ->assertSee('Lanjutkan Draf Impor');
    }

    public function test_smart_excel_xls_receipts_manual_mapping_and_skip(): void
    {
        $this->accounting();
        ChartAccount::create(['code' => '4001', 'name' => 'Pendapatan', 'type' => 'REVENUE', 'normal_balance' => 'CREDIT']);
        $response = $this->upload([['Date', 'COA', 'Description', 'Unknown'], ['2026-10-25', '4001', 'Pendapatan uji', 1200], ['2026-10-25', '4001', 'Dilewati', 2000]], 'receipts', 'Xls')->assertOk();
        $mapping = $response->viewData('mapping');
        $mapping[3] = 'amount';
        $payload = ['action' => 'preview', 'token' => $response->viewData('token'), 'mapping' => $mapping];
        $this->post(route('accounting.excel-import', ['module' => 'receipts']), $payload)->assertOk()->assertSee('Warning');
        $payload['action'] = 'confirm';
        $payload['skip'] = [2];
        $this->post(route('accounting.excel-import', ['module' => 'receipts']), $payload)->assertOk();
        $this->assertSame(1, Receipt::count());
        $this->assertSame('1200.00', Receipt::first()->amount);
    }

    public function test_smart_excel_invalid_unknown_master_and_corrupt_file(): void
    {
        $this->accounting();
        $rows = $this->expenseRows();
        $rows[1][4] = 'Tidak ada';
        $response = $this->upload($rows)->assertOk()->assertSee('tidak ditemukan');
        $this->post(route('accounting.excel-import', ['module' => 'expenses']), ['action' => 'confirm', 'token' => $response->viewData('token'), 'mapping' => $response->viewData('mapping')])->assertOk();
        $this->assertSame(0, Expense::count());
        $this->post(route('accounting.excel-import', ['module' => 'expenses']), ['action' => 'upload', 'file' => UploadedFile::fake()->createWithContent('broken.xlsx', 'broken')])->assertSessionHasErrors('file');
        $rows[1][0] = '-100';
        $this->upload($rows)->assertOk()->assertSee('Nominal tidak valid');
        $rows[1][5] = '31/02/2026';
        $this->upload($rows)->assertOk()->assertSee('Tanggal tidak valid');
    }

    public function test_smart_excel_authorization_and_template(): void
    {
        $this->get(route('accounting.excel-import', ['module' => 'expenses']))->assertForbidden();
        $this->accounting();
        $response = $this->get(route('accounting.excel-import', ['module' => 'receipts', 'template' => 1, 'flat' => 1]))->assertOk();
        $path = $response->baseResponse->getFile()->getPathname();
        try {
            $rows = app(SmartExcelImport::class)->read($path);
            $this->assertSame('transaction_date', $rows[3][0]);
        } finally {
            unlink($path);
        }
    }

    public function test_grouped_income_import_skips_balances_and_subtotals_across_sheets(): void
    {
        ChartAccount::create(['code'=>'1.1.A','name'=>'Pendapatan','type'=>'REVENUE','normal_balance'=>'CREDIT']);
        $book = new Spreadsheet;
        foreach (['September' => 'Selasa 01 September 2026', 'Oktober' => 'Kamis, 01 Oktober 2026'] as $month => $date) {
            $sheet = $month === 'September' ? $book->getActiveSheet() : $book->createSheet();
            $sheet->setTitle($month.' 2026')->fromArray([
                [$date],
                [$month === 'September' ? 'Kode' : 'No.', 'Keterangan', 'N.Dokter', 'HD', 'RS', 'Jumlah'],
                [null, 'Saldo Awal', null, null, null, 1000],
                ['1.1.A', 'Pemasukan '.$month, 'Dokter Uji', 'HD Uji', 'RS Uji', 125.50],
                [null, 'Subtotal Harian', null, null, null, '=SUM(F3:F4)'],
                [null, 'Saldo', null, null, null, 9999],
            ]);
            if ($month === 'Oktober') {
                $sheet->setCellValue('G2', 'Jenis Pelayanan');
                $sheet->setCellValue('G4', 'Rawat Jalan');
            }
        }
        $path = tempnam(sys_get_temp_dir(), 'monthly-import');
        try {
            IOFactory::createWriter($book, 'Xlsx')->save($path);
            $url = route('cashier.excel-import', ['module' => 'receipts']);
            $preview = $this->post($url, ['action' => 'upload',
                'file' => new UploadedFile($path, 'pemasukan.xlsx', null, null, true),
            ])->assertOk();
            $this->assertCount(2, $preview->viewData('preview'));
            $this->assertSame(['September 2026 · 4', 'Oktober 2026 · 4'], $preview->viewData('sources'));
            $preview->assertSee('name="overrides[0][service_type]"', false)
                ->assertSee('name="overrides[1][service_type]"', false);
            $payload = ['token' => $preview->viewData('token'), 'mapping' => $preview->viewData('mapping')];
            $choices = ['overrides_json' => json_encode([0 => ['service_type' => 'RAWAT_INAP']])];
            $this->post($url, $payload + $choices + ['action' => 'confirm'])->assertStatus(422);
            $this->post($url, $payload + ['action' => 'preview', 'overrides' => [0 => ['service_type' => 'SALAH']]])
                ->assertSessionHasErrors('overrides.0.service_type');
            $updated = $this->post($url, $payload + $choices + ['action' => 'preview'])->assertOk();
            $this->assertSame('RAWAT_INAP', $updated->viewData('preview')[0]['data']['service_type']);
            $this->assertSame('RAWAT_JALAN', $updated->viewData('preview')[1]['data']['service_type']);
            $this->post($url, $payload + $choices + ['action' => 'confirm'])
                ->assertOk()->assertViewHas('result', ['success' => 2, 'failed' => 0, 'skipped' => 0]);
            $this->assertSame(['2026-09-01', '2026-10-01'], Receipt::orderBy('id')->get()
                ->map(fn ($receipt) => $receipt->transaction_date->toDateString())->all());
            $this->assertSame('Dokter Uji', Receipt::first()->doctor_name);
            $this->assertSame(['RAWAT_INAP', 'RAWAT_JALAN'], Receipt::orderBy('id')->pluck('service_type')->all());
        } finally {
            $book->disconnectWorksheets();
            unlink($path);
        }
    }

    public function test_default_expense_template_imports_without_payment_columns(): void
    {
        $url = route('cashier.excel-import', ['module' => 'expenses']);
        $response = $this->get($url.'?template=1')->assertDownload('Template_Pengeluaran.xlsx');
        $path = tempnam(sys_get_temp_dir(), 'expense-template');
        try {
            file_put_contents($path, $response->streamedContent());
            $book = IOFactory::load($path);
            $sheet = $book->getActiveSheet();
            $this->assertSame(['Kode', 'Keterangan', 'Jumlah'], $sheet->rangeToArray('A5:C5')[0]);
            $sheet->fromArray([['5001', 'Pembelian', 150000], [null, null, '=SUM(C6:C6)'], ['5001', 'Pembelian', 150000]], null, 'A6');
            IOFactory::createWriter($book, 'Xlsx')->save($path);
            $preview = $this->post($url, ['action' => 'upload', 'worksheet' => $sheet->getTitle(),
                'file' => new UploadedFile($path, 'pengeluaran.xlsx', null, null, true),
            ])->assertOk();
            $this->assertCount(2, $preview->viewData('preview'));
            $preview->assertSee('Cocok dengan baris Excel '.$sheet->getTitle().' · 6 dalam file ini.');
            $this->post($url, ['action' => 'confirm', 'token' => $preview->viewData('token'),
                'mapping' => $preview->viewData('mapping'),
            ])->assertOk()->assertViewHas('result', ['success' => 1, 'failed' => 0, 'skipped' => 1]);
            $expense = Expense::firstOrFail();
            $this->assertSame('150000.00', $expense->amount);
            $this->assertSame('CASH', $expense->payment_method);
            $this->assertSame('Kas utama', $expense->cashBankAccount->name);
            $this->assertNull($expense->reference_no);
            $this->assertNull($expense->attachment_path);
            $book->disconnectWorksheets();
        } finally {
            unlink($path);
        }
    }

    public function test_flat_expense_import_defaults_empty_cells_and_keeps_explicit_values(): void
    {
        $this->accounting();
        $bank = \App\Models\CashBankAccount::create([
            'code' => 'BANK-UJI', 'name' => 'Bank Uji', 'type' => 'BANK',
            'chart_account_id' => DB::table('cash_bank_accounts')->value('chart_account_id'),
        ]);
        $preview = $this->upload([
            ['Tanggal', 'COA', 'Keterangan', 'Jumlah', 'Metode Pembayaran', 'Kas Bank', 'Nomor Referensi'],
            ['2026-10-25', '5001', 'Tanpa data opsional', 100, null, null, '  '],
            ['2026-10-25', '5001', 'Bank dari Excel', 200, 'TRANSFER', 'BANK-UJI', 'REF-001'],
        ])->assertOk();
        $this->post(route('accounting.excel-import', ['module' => 'expenses']), [
            'action' => 'confirm', 'token' => $preview->viewData('token'), 'mapping' => $preview->viewData('mapping'),
        ])->assertOk()->assertViewHas('result', ['success' => 2, 'failed' => 0, 'skipped' => 0]);

        [$default, $explicit] = Expense::orderBy('id')->get();
        $this->assertSame('CASH', $default->payment_method);
        $this->assertSame('Kas utama', $default->cashBankAccount->name);
        $this->assertNull($default->reference_no);
        $this->assertNull($default->attachment_path);
        $this->assertSame('TRANSFER', $explicit->payment_method);
        $this->assertEquals($bank->id, $explicit->cash_bank_account_id);
        $this->assertSame('REF-001', $explicit->reference_no);
    }

    public function test_expense_import_without_active_main_cash_requires_a_bank_choice(): void
    {
        $this->accounting();
        DB::table('cash_bank_accounts')->where('code', 'KAS')->update(['name' => 'Kas lain']);
        $preview = $this->upload([
            ['Tanggal', 'COA', 'Keterangan', 'Jumlah'],
            ['2026-10-25', '5001', 'Kas belum dipilih', 100],
        ])->assertOk();
        $this->assertSame('Error', $preview->viewData('preview')[1]['status']);
        $this->assertStringContainsString('Kas Utama aktif tidak ditemukan', $preview->viewData('preview')[1]['messages'][0]);
    }

    public function test_expense_import_edits_typed_fields_and_keeps_changes_and_skips_across_pages(): void
    {
        $this->accounting();
        $coa = ChartAccount::create(['code' => '5002', 'name' => 'COA Koreksi', 'type' => 'EXPENSE', 'normal_balance' => 'DEBIT']);
        $bank = \App\Models\CashBankAccount::create([
            'code' => 'BANK-KOREKSI', 'name' => 'Bank Koreksi', 'type' => 'BANK',
            'chart_account_id' => DB::table('cash_bank_accounts')->value('chart_account_id'),
        ]);
        $rows = [['Tanggal', 'COA', 'Keterangan', 'Jumlah', 'Nomor Referensi']];
        for ($i = 1; $i <= 22; $i++) {
            $rows[] = ['2026-10-25', '5001', "Baris pengeluaran {$i}", 100, 'REFERENSI-LAMA'];
        }
        DB::enableQueryLog();
        try {
            $preview = $this->upload($rows);
            $queries = array_column(DB::getQueryLog(), 'query');
        } finally {
            DB::disableQueryLog();
        }
        $this->assertCount(1, array_filter($queries, fn ($query) => str_contains($query, 'from "cash_bank_accounts"')));
        $preview->assertOk()->assertSee('Halaman 1 dari 2')
            ->assertSee('<dialog id="expense-import-editor"', false)
            ->assertSee('<template id="expense-edit-template-1">', false)
            ->assertDontSee('id="expense-edit-template-21"', false)
            ->assertSee('type="date" name="overrides[1][expense_date]"', false)
            ->assertSee('type="number" name="overrides[1][amount]"', false)
            ->assertDontSee('Baris pengeluaran 21');
        $this->assertCount(20, $preview->viewData('visiblePreview'));
        $url = route('accounting.excel-import', ['module' => 'expenses']);
        $payload = ['token' => $preview->viewData('token'), 'mapping' => $preview->viewData('mapping')];
        $firstPageEdits = [
            'preview_from' => 1, 'overrides_json' => json_encode([1 => [
                'expense_date' => '2026-10-26', 'chart_account_id' => (string) $coa->id,
                'description' => 'Keterangan dikoreksi', 'amount' => '1.234.567,89',
                'payment_method' => 'TRANSFER', 'cash_bank_account_id' => (string) $bank->id,
                'reference_no' => '', 'expense_no' => 'EXP-KOREKSI',
            ]]), 'skip_json' => '[2]',
        ];
        $this->post($url, $payload + $firstPageEdits + ['action' => 'confirm'])->assertStatus(422);
        $pageTwo = $this->post($url.'?preview_page=2', $payload + $firstPageEdits + ['action' => 'page'])
            ->assertOk()->assertSee('Halaman 2 dari 2')->assertSee('Baris pengeluaran 21')->assertDontSee('Keterangan dikoreksi');
        $this->assertSame([21, 22], array_keys($pageTwo->viewData('visiblePreview')));

        $user = auth()->user();
        $this->travel(45)->minutes();
        auth()->logout();
        $this->flushSession();
        $this->get($url.'?resume=1')->assertRedirect(route('login'));
        $this->actingAs($user)->get($url)->assertOk()->assertSee('Lanjutkan Draf Impor');
        $resumed = $this->get($url.'?resume=1')->assertOk()->assertSee('Halaman 2 dari 2');
        $this->assertSame($payload['token'], $resumed->viewData('token'));
        $this->assertSame('Keterangan dikoreksi', $resumed->viewData('preview')[1]['data']['description']);
        $this->assertEquals([2], $resumed->viewData('skipped'));
        $this->assertDatabaseCount('expenses', 0);

        $this->post($url.'?preview_page=1', $payload + [
            'action' => 'page', 'preview_from' => 2, 'overrides_json' => json_encode([21 => ['amount' => '2.500,75']]), 'skip_json' => '[]',
        ])->assertOk()->assertSee('Keterangan dikoreksi')->assertSee('1234567.89');
        $this->post($url, $payload + ['action' => 'confirm', 'preview_from' => 1, 'skip_json' => '[2]'])
            ->assertOk()->assertViewHas('result', ['success' => 21, 'failed' => 0, 'skipped' => 1]);
        $this->assertDatabaseHas('expenses', [
            'expense_no' => 'EXP-KOREKSI', 'chart_account_id' => $coa->id, 'description' => 'Keterangan dikoreksi',
            'amount' => 1234567.89, 'payment_method' => 'TRANSFER', 'cash_bank_account_id' => $bank->id, 'reference_no' => null,
        ]);
        $this->assertSame('2026-10-26', Expense::where('expense_no', 'EXP-KOREKSI')->firstOrFail()->expense_date->toDateString());
        $this->assertDatabaseHas('expenses', ['description' => 'Baris pengeluaran 21', 'amount' => 2500.75]);
        $this->assertDatabaseMissing('expenses', ['description' => 'Baris pengeluaran 2']);
        $this->get($url.'?resume=1')->assertRedirect($url)->assertSessionHas('import_notice');
    }

    public function test_smart_excel_atomic_rollback_and_mapping_change_guard(): void
    {
        $this->accounting();
        $rows = $this->expenseRows();
        $rows[] = $rows[1];
        $rows[2][1] = 'Baris kedua';
        $rows[2][5] = '26/10/2026';
        $response = $this->upload($rows)->assertOk();
        $payload = ['action' => 'confirm', 'token' => $response->viewData('token'), 'mapping' => $response->viewData('mapping')];
        $changed = $payload;
        $changed['mapping'][0] = 'reference_no';
        $this->post(route('accounting.excel-import', ['module' => 'expenses']), $changed)->assertStatus(422);
        $event = 'eloquent.creating: '.Expense::class;
        $count = 0;
        Event::listen($event, function () use (&$count) {
            if (++$count === 2) {
                throw new \RuntimeException('Failure');
            }
        });
        try {
            $this->post(route('accounting.excel-import', ['module' => 'expenses']), $payload)->assertSessionHasErrors('import');
        } finally {
            Event::forget($event);
        }
        $this->assertSame(0, Expense::count());
        $this->assertSame(0, JournalEntry::count());
    }

    public function test_expense_confirmation_busy_keeps_draft_and_can_retry_after_lock_release(): void
    {
        $this->accounting();
        $preview = $this->upload($this->expenseRows())->assertOk();
        $payload = ['action' => 'confirm', 'token' => $preview->viewData('token'), 'mapping' => $preview->viewData('mapping')];
        $url = route('accounting.excel-import', ['module' => 'expenses']);
        $handle = fopen(storage_path('framework/cache/excel-import-write.lock'), 'c');
        $this->assertTrue(flock($handle, LOCK_EX | LOCK_NB));
        try {
            $this->post($url, $payload)->assertStatus(409)->assertSee('Konfirmasi belum bisa dimulai');
            $this->assertDatabaseCount('expenses', 0);
        } finally {
            fclose($handle);
        }

        $this->get($url.'?resume=1')->assertOk()->assertViewHas('token', $payload['token']);
        $oldLock = \Illuminate\Support\Facades\Cache::store('file')->lock('excel-import-write', 1800);
        $this->assertTrue($oldLock->get());
        try {
            $this->post($url, $payload)->assertOk()->assertViewHas('result', ['success' => 1, 'failed' => 0, 'skipped' => 0]);
            $this->assertNotNull(Expense::firstOrFail()->journal);
            $this->post($url, $payload)->assertStatus(419);
            $this->assertDatabaseCount('expenses', 1);
        } finally {
            $oldLock->release();
        }
    }

    public function test_smart_excel_type_inference_master_override_and_repeated_rows(): void
    {
        $this->accounting();
        $rows = $this->expenseRows();
        $rows[0][0] = 'Kolom nominal tidak dikenal';
        $rows[1][4] = 'Kategori belum cocok';
        $response = $this->upload($rows)->assertOk()->assertSee('Error');
        $this->assertSame('amount', $response->viewData('mapping')[0]);
        $payload = ['action' => 'preview', 'token' => $response->viewData('token'), 'mapping' => $response->viewData('mapping'), 'overrides' => [1 => ['chart_account_id' => (string) ChartAccount::where('code', '5001')->value('id')]]];
        $this->post(route('accounting.excel-import', ['module' => 'expenses']), $payload)->assertOk()->assertSee('Valid');
        $payload['action'] = 'confirm';
        $this->post(route('accounting.excel-import', ['module' => 'expenses']), $payload)->assertOk();
        $this->assertSame(1, Expense::count());
        $rows = $this->expenseRows();
        $rows[] = $rows[1];
        $this->upload($rows)->assertOk()->assertSee('Duplicate');
    }

    public function test_import_matches_transaction_amount_for_duplicates(): void
    {
        $this->accounting();
        foreach (['4001' => 'REVENUE', '4002' => 'REVENUE', '5002' => 'EXPENSE'] as $code => $type) {
            ChartAccount::create(['code' => $code, 'name' => 'Akun '.$code, 'type' => $type,
                'normal_balance' => $type === 'REVENUE' ? 'CREDIT' : 'DEBIT']);
        }

        foreach (['receipts' => ['4001', '4002'], 'expenses' => ['5001', '5002']] as $module => [$first, $second]) {
            $url = route('accounting.excel-import', ['module' => $module]);
            $header = ['Tanggal', 'COA', 'Keterangan', 'Jumlah', 'Metode Pembayaran', 'Kas Bank'];
            $existing = ['2026-10-25', $first, 'Transaksi lama', 100, 'CASH', 'KAS'];
            $seed = $this->upload([$header, $existing], $module)->assertOk();
            $this->post($url, ['action' => 'confirm', 'token' => $seed->viewData('token'),
                'mapping' => $seed->viewData('mapping'),
            ])->assertOk()->assertViewHas('result', ['success' => 1, 'failed' => 0, 'skipped' => 0]);

            $rows = [
                $header,
                ['2026-10-25', $first, 'Sedikit berbeda', 150, 'CASH', 'KAS'],
                ['2026-10-25', $second, 'Transaksi lama', 200, 'CASH', 'KAS'],
                ['2026-10-25', $second, 'Transaksi lama', $module === 'expenses' ? '200,00' : 300, 'CASH', 'KAS'],
                ['2026-10-26', $first, 'Transaksi lama', 400, 'CASH', 'KAS'],
                ['2026-10-26', $first, 'Keterangan lain pada tanggal yang sama', 500, 'CASH', 'KAS'],
                ['2026-10-26', $second, 'Transaksi lama', 600, 'CASH', 'KAS'],
                ['2026-10-27', $first, 'Masuk setelah pratinjau', 700, 'CASH', 'KAS'],
                ['2026-10-25', $first, 'Transaksi lama', $module === 'expenses' ? '100,00' : 800, 'CASH', 'KAS'],
            ];
            if ($module === 'expenses') {
                $rows[] = ['2026-10-25', $first, 'Transaksi lama', '100,01', 'CASH', 'KAS'];
                $rows[] = ['2026-10-25', $first, 'Transaksi lama a/n Pasien A', 100, 'CASH', 'KAS'];
                $rows[] = ['2026-10-25', $first, 'Transaksi lama a/n Pasien B', 100, 'CASH', 'KAS'];
                $rows[] = ['2026-10-25', $first, 'Transaksi lama a/n Pasien B', 100, 'CASH', 'KAS'];
            }
            $preview = $this->upload($rows, $module)->assertOk();
            $expected = array_fill(0, 8, 'Valid');
            $reason = 'Tanggal, COA, keterangan, dan nominal sama.';
            if ($module === 'expenses') {
                $expected[2] = $expected[7] = 'Duplicate';
                $expected = [...$expected, 'Valid', 'Valid', 'Valid', 'Duplicate'];
                $this->assertContains('Cocok dengan baris Excel 3 dalam file ini.', $preview->viewData('preview')[3]['messages']);
                $this->assertContains('Cocok dengan baris Excel 12 dalam file ini.', $preview->viewData('preview')[12]['messages']);
                $this->assertContains('Cocok dengan transaksi yang sudah tersimpan.', $preview->viewData('preview')[8]['messages']);
            }
            $this->assertSame($expected, array_values(array_column($preview->viewData('preview'), 'status')));
            if ($module === 'expenses') {
                $this->assertContains($reason, $preview->viewData('preview')[3]['messages']);
                $this->assertContains($reason, $preview->viewData('preview')[8]['messages']);
            }

            $intervening = $this->upload([$header, $rows[7]], $module)->assertOk();
            $this->post($url, ['action' => 'confirm', 'token' => $intervening->viewData('token'),
                'mapping' => $intervening->viewData('mapping'),
            ])->assertOk()->assertViewHas('result', ['success' => 1, 'failed' => 0, 'skipped' => 0]);
            $this->post($url, ['action' => 'confirm', 'token' => $preview->viewData('token'),
                'mapping' => $preview->viewData('mapping'),
            ])->assertOk()->assertViewHas('result', ['success' => $module === 'expenses' ? 8 : 7, 'failed' => 0, 'skipped' => $module === 'expenses' ? 4 : 1]);
            $this->assertDatabaseCount($module, $module === 'expenses' ? 10 : 9);
            if ($module === 'expenses') {
                $this->assertDatabaseHas('expenses', ['description' => 'Transaksi lama', 'amount' => 100.01]);
            }
        }
    }

    public function test_receipt_import_matches_all_five_fields_in_database_and_workbook(): void
    {
        $this->accounting();
        foreach (['4001', '4002'] as $code) {
            ChartAccount::create(['code' => $code, 'name' => 'Akun '.$code, 'type' => 'REVENUE', 'normal_balance' => 'CREDIT']);
        }
        $url = route('accounting.excel-import', ['module' => 'receipts']);
        $header = ['Tanggal', 'COA', 'Keterangan', 'Dokter', 'Nominal', 'Nomor Transaksi'];
        $original = ['2026-10-25', '4001', 'Pemeriksaan', 'Dokter A', 100, 'TEST-001'];
        $seed = $this->upload([$header, $original], 'receipts')->assertOk();
        $this->post($url, ['action' => 'confirm', 'token' => $seed->viewData('token'),
            'mapping' => $seed->viewData('mapping'),
        ])->assertOk()->assertViewHas('result', ['success' => 1, 'failed' => 0, 'skipped' => 0]);

        $rows = [
            $header,
            [...array_slice($original, 0, 4), '100,00', 'TEST-002'],
            ['2026-10-26', '4001', 'Pemeriksaan', 'Dokter A', 100],
            ['2026-10-25', '4002', 'Pemeriksaan', 'Dokter A', 100],
            ['2026-10-25', '4001', 'Konsultasi', 'Dokter A', 100],
            ['2026-10-25', '4001', 'Pemeriksaan', 'Dokter B', 100],
            ['2026-10-25', '4001', 'Pemeriksaan', 'Dokter A', '100,01'],
            ['2026-10-25', '4001', 'Pemeriksaan', 'Dokter B', '100,00'],
            ['2026-10-25', '4001', 'Pemeriksaan tanpa dokter', null, 100],
            ['2026-10-25', '4001', 'Pemeriksaan tanpa dokter', '', 100],
            ['2026-10-25', '4001', 'Pemeriksaan lain', 'Dokter A', 100, 'TEST-001'],
            ['2026-10-25', '4001', 'Kunjungan tambahan', 'Dokter A', 100, 'TEST-003'],
            ['2026-10-25', '4001', 'Kunjungan tambahan', 'Dokter A', 100, 'TEST-004'],
        ];
        $preview = $this->upload($rows, 'receipts')->assertOk();
        $this->assertSame(['Duplicate', 'Warning', 'Warning', 'Warning', 'Warning', 'Warning', 'Duplicate',
            'Warning', 'Duplicate', 'Error', 'Warning', 'Duplicate'], array_values(array_column($preview->viewData('preview'), 'status')));
        $this->post($url, ['action' => 'confirm', 'token' => $preview->viewData('token'),
            'mapping' => $preview->viewData('mapping'), 'skip' => [11],
        ])->assertOk()->assertViewHas('result', ['success' => 7, 'failed' => 1, 'skipped' => 4]);
        $this->assertDatabaseCount('receipts', 8);
        $this->assertDatabaseHas('receipts', ['transaction_no' => 'TEST-004']);
        $this->assertDatabaseMissing('receipts', ['transaction_no' => 'TEST-003']);
    }

    public function test_receipt_import_skips_existing_matches_with_missing_doctor_and_preserves_warnings(): void
    {
        $this->accounting();
        ChartAccount::create(['code' => '4001', 'name' => 'Pendapatan', 'type' => 'REVENUE', 'normal_balance' => 'CREDIT']);
        $url = route('accounting.excel-import', ['module' => 'receipts']);
        $header = ['Tanggal', 'COA', 'Keterangan', 'Dokter', 'Nominal', 'Metode Pembayaran'];
        $seed = $this->upload([$header,
            ['2026-08-01', '4001', 'Perawatan A', null, 11000000],
            ['2026-08-01', '4001', 'Perawatan B', 'Dokter A', 11000000],
        ], 'receipts')->assertOk();
        $this->post($url, ['action' => 'confirm', 'token' => $seed->viewData('token'),
            'mapping' => $seed->viewData('mapping'),
        ])->assertOk()->assertViewHas('result', ['success' => 2, 'failed' => 0, 'skipped' => 0]);

        $preview = $this->upload([$header,
            ['2026-08-01', '4001', 'Perawatan A', 'Utama', 11000000, 'TRANSFER'],
            ['2026-08-01', '4001', 'Perawatan B', null, 11000000],
            ['2026-08-01', '4001', 'Perawatan B', 'Dokter B', 11000000],
            ['2026-08-01', '4001', 'Perawatan A', 'Utama', '11000000,01'],
        ], 'receipts')->assertOk()->assertSee('Duplicate + Warning')
            ->assertSee('nama dokter di database kosong')->assertSee('nama dokter di Excel kosong')
            ->assertSee('Kas/Bank kosong')->assertSee('Metode pembayaran kosong');
        $this->assertSame(['Duplicate', 'Duplicate', 'Warning', 'Warning'],
            array_values(array_column($preview->viewData('preview'), 'status')));
        $this->post($url, ['action' => 'confirm', 'token' => $preview->viewData('token'),
            'mapping' => $preview->viewData('mapping'),
        ])->assertOk()->assertViewHas('result', ['success' => 2, 'failed' => 0, 'skipped' => 2]);
        $this->assertDatabaseCount('receipts', 4);
    }

    public function test_receipt_editor_preserves_corrections_and_skips_across_preview_pages(): void
    {
        $this->accounting();
        ChartAccount::create(['code' => '4001', 'name' => 'Pendapatan', 'type' => 'REVENUE', 'normal_balance' => 'CREDIT']);
        $rows = [['Tanggal', 'COA', 'Keterangan', 'Dokter', 'Nominal']];
        for ($i = 1; $i <= 21; $i++) {
            $rows[] = ['2026-10-25', '4001', 'Pasien '.$i, 'Dokter A', 100];
        }
        $upload = $this->upload($rows, 'receipts')->assertOk()->assertSee('Edit Pemasukan');
        $this->assertCount(20, $upload->viewData('visiblePreview'));
        $upload->assertDontSee('name="overrides[21][notes]"', false);
        $url = route('accounting.excel-import', ['module' => 'receipts']);
        $payload = ['token' => $upload->viewData('token'), 'mapping' => $upload->viewData('mapping')];
        $page = $this->post($url.'?preview_page=2', $payload + [
            'action' => 'page', 'preview_from' => 1, 'skip_json' => '[2]',
            'overrides_json' => json_encode([1 => ['notes' => 'Koreksi', 'amount' => '200.25', 'doctor_name' => '']]),
        ])->assertOk()->assertSee('name="overrides[21][notes]"', false);
        $this->assertCount(1, $page->viewData('visiblePreview'));
        $this->assertNull($page->viewData('preview')[1]['data']['doctor_name']);

        $this->post($url, $payload + ['action' => 'confirm', 'preview_from' => 2,
            'overrides_json' => json_encode([21 => ['doctor_name' => 'Dokter B']]),
        ])->assertStatus(422);
        $this->post($url, $payload + ['action' => 'confirm', 'preview_from' => 2])
            ->assertOk()->assertViewHas('result', ['success' => 20, 'failed' => 0, 'skipped' => 1]);
        $this->assertDatabaseHas('receipts', ['notes' => 'Koreksi', 'amount' => 200.25, 'doctor_name' => null]);
        $this->assertDatabaseMissing('receipts', ['notes' => 'Pasien 2']);
    }

    public function test_receipt_import_without_bank_skips_journal_queries_and_keeps_audit_logs(): void
    {
        $this->accounting();
        ChartAccount::create(['code' => '4001', 'name' => 'Pendapatan', 'type' => 'REVENUE', 'normal_balance' => 'CREDIT']);
        $preview = $this->upload([
            ['Tanggal', 'COA', 'Keterangan', 'Nominal', 'Metode Pembayaran'],
            ['2026-10-25', '4001', 'Kas belum lengkap', 100, 'CASH'],
            ['2026-10-25', '4001', 'Transfer belum lengkap', 200, 'TRANSFER'],
        ], 'receipts')->assertOk();

        DB::enableQueryLog();
        try {
            $this->post(route('accounting.excel-import', ['module' => 'receipts']), [
                'action' => 'confirm', 'token' => $preview->viewData('token'), 'mapping' => $preview->viewData('mapping'),
            ])->assertOk()->assertViewHas('result', ['success' => 2, 'failed' => 0, 'skipped' => 0]);
            $journalQueries = collect(DB::getQueryLog())->filter(fn ($query) => str_contains($query['query'], 'journal_entries'));
            $receiptReads = collect(DB::getQueryLog())->filter(fn ($query) =>
                str_starts_with($query['query'], 'select') && str_contains($query['query'], 'from "receipts"'));
            $this->assertCount(0, $journalQueries);
            $this->assertCount(1, $receiptReads);
        } finally {
            DB::disableQueryLog();
        }

        $this->assertDatabaseCount('receipts', 2);
        $this->assertSame(2, DB::table('activity_logs')->where('subject_type', Receipt::class)
            ->where('action', 'created')->count());
    }

    public function test_smart_excel_large_file_and_empty_rows(): void
    {
        $service = app(SmartExcelImport::class);
        $rows = [['Tanggal', 'Nominal']];
        for ($i = 0; $i < 5000; $i++) {
            $rows[] = ['2026-10-25', 1000 + $i];
        }
        $book = new Spreadsheet;
        $book->getActiveSheet()->fromArray($rows);
        $path = tempnam(sys_get_temp_dir(), 'large-import');
        try {
            IOFactory::createWriter($book, 'Xlsx')->save($path);
            $this->assertCount(5001, $service->read($path));
            $book->getActiveSheet()->setCellValue('A5032', 'exceeds limit');
            IOFactory::createWriter($book, 'Xlsx')->save($path);
            try {
                $service->read($path);
                $this->fail('Expected row limit');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('file', $e->errors());
            }
        } finally {
            unlink($path);
            $book->disconnectWorksheets();
        }
        $this->accounting();
        $rows = $this->expenseRows();
        $rows[1] = ['', '', '', '', '', ''];
        $this->upload($rows)->assertSessionHasErrors('file');
    }
}
