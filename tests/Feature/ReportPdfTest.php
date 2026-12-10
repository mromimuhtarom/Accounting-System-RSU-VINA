<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetCapitalization;
use App\Models\Expense;
use App\Models\JournalEntry;
use App\Models\Receipt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;

class ReportPdfTest extends ExpenseAccessTest
{
    public function test_income_excel_groups_receipts_and_applies_the_display_filters(): void
    {
        $this->prepareReport();
        $operator = auth()->id();
        $otherOperator = \App\Models\User::factory()->create()->id;
        $account = DB::table('chart_accounts')->where('code', '5001')->value('id');
        foreach ([
            ['2026-09-30', 'Klinik sebelum periode', 15, 'ACTIVE', $operator, $account],
            ['2026-10-01', 'Klinik A', 50.25, 'ACTIVE', $operator, $account],
            ['2026-10-01', 'Saldo Awal', 100.50, 'ACTIVE', $operator, null],
            ['2026-10-02', 'Layanan lain', 125, 'ACTIVE', $operator, $account],
            ['2026-10-02', 'Saldo', 200, 'ACTIVE', $operator, null],
            ['2026-11-01', 'Klinik B', 10, 'ACTIVE', $operator, $account],
            ['2026-11-01', 'Klinik operator lain', 20, 'ACTIVE', $otherOperator, $account],
            ['2026-12-01', 'Klinik batal', 1000, 'CANCELLED', $operator, $account],
        ] as $index => [$date, $notes, $amount, $status, $cashier, $coa]) {
            Receipt::create([
                'transaction_no' => 'INCOME-XLSX-'.$index, 'transaction_date' => $date, 'notes' => $notes,
                'amount' => $amount, 'status' => $status, 'cashier_id' => $cashier, 'chart_account_id' => $coa,
                'income_code' => '001', 'doctor_name' => 'Dokter Uji', 'hd' => '01', 'rs' => '02',
            ]);
        }

        $filters = [
            'date_from' => '2026-10-01', 'date_to' => '2026-11-01', 'search' => 'Klinik',
            'account_id' => $account, 'cashier_id' => $operator,
        ];
        $this->get(route('reports.income', $filters))->assertOk()->assertSee('Export Excel')
            ->assertViewHas('total', fn ($total) => (float) $total === 60.25);

        foreach ([
            ['reports.income.excel', [], ['September 2026', 'Oktober 2026', 'November 2026']],
            ['reports.income.excel', $filters, ['Oktober 2026', 'November 2026']],
            ['excel.receipts.monthly', $filters, ['Oktober 2026', 'November 2026']],
            ['excel.receipts', $filters, ['Oktober 2026', 'November 2026']],
            ['reports.income.excel', ['search' => 'tidak ditemukan'], ['Pemasukan']],
        ] as [$route, $query, $names]) {
            $response = $this->get(route($route, $query + ['page' => 2]))
                ->assertOk()->assertDownload('Laporan_Pemasukan.xlsx');
            $file = tempnam(sys_get_temp_dir(), 'income-report-');
            try {
                file_put_contents($file, $response->streamedContent());
                $book = IOFactory::load($file);
                $this->assertSame($names, $book->getSheetNames());
                if ($query === []) {
                    $october = $book->getSheet(1);
                    $this->assertSame('PEMASUKAN OKTOBER 2026', $october->getCell('A1')->getValue());
                    $this->assertArrayHasKey('A1:F2', $october->getMergeCells());
                    $this->assertSame('Kamis 01 Oktober 2026', $october->getCell('A4')->getValue());
                    $this->assertSame(['Kode', 'Keterangan', 'N.Dokter', 'HD', 'RS', 'Jumlah'], $october->rangeToArray('A5:F5')[0]);
                    $this->assertSame('Saldo Awal', $october->getCell('B6')->getValue());
                    $this->assertSame('001', $october->getCell('A6')->getValue());
                    $this->assertSame('FFF0C9', $october->getStyle('F8')->getFill()->getStartColor()->getRGB());
                    $this->assertEquals(150.75, $october->getCell('F8')->getCalculatedValue());
                    $this->assertEquals(325, $october->getCell('F14')->getCalculatedValue());
                    $this->assertEquals(175.25, $october->getCell('F16')->getCalculatedValue());
                    $this->assertSame('SALDO TERCATAT PER JUMAT 02 OKTOBER 2026', $october->getCell('A17')->getValue());
                    $this->assertEquals(325, $october->getCell('F17')->getCalculatedValue());
                } elseif ($query === $filters) {
                    $this->assertEquals(50.25, $book->getSheet(0)->getCell('F9')->getCalculatedValue());
                    $this->assertEquals(10, $book->getSheet(1)->getCell('F9')->getCalculatedValue());
                } else {
                    $this->assertSame('Belum ada data pemasukan.', $book->getSheet(0)->getCell('A4')->getValue());
                }
                $book->disconnectWorksheets();
            } finally {
                unlink($file);
            }
        }
    }

    public function test_expense_excel_groups_active_rows_by_month_and_uses_the_report_filters(): void
    {
        $this->prepareReport();
        $base = [
            'chart_account_id' => DB::table('chart_accounts')->where('code', '5001')->value('id'),
            'created_by' => auth()->id(), 'payment_method' => 'CASH',
            'cash_bank_account_id' => DB::table('cash_bank_accounts')->value('id'),
        ];
        foreach ([
            ['2026-09-30', 'Obat', 25, 'ACTIVE'],
            ['2026-10-01', 'Obat A', 50.25, 'ACTIVE'],
            ['2026-10-01', 'Obat B', 25.50, 'ACTIVE'],
            ['2026-10-02', 'Perlengkapan', 150, 'ACTIVE'],
            ['2026-11-01', 'Obat C', 10, 'ACTIVE'],
            ['2026-12-01', 'Obat batal', 1000, 'CANCELLED'],
        ] as $index => [$date, $description, $amount, $status]) {
            DB::table('expenses')->insert($base + [
                'expense_no' => 'XLSX-'.$index, 'expense_date' => $date,
                'description' => $description, 'amount' => $amount, 'status' => $status,
            ]);
        }
        DB::table('expenses')->insert($base + [
            'expense_no' => 'XLSX-REFERRAL', 'expense_date' => '2026-09-30', 'expense_type' => 'REFERRAL',
            'description' => 'Referal', 'amount' => 99, 'status' => 'ACTIVE',
        ]);

        $filters = ['date_from' => '2026-10-01', 'date_to' => '2026-11-01', 'q' => 'Obat'];
        $this->get(route('reports.expense', $filters))->assertOk()->assertSee('Export Excel')
            ->assertViewHas('total', fn ($total) => (float) $total === 85.75);

        foreach ([
            ['reports.expense.excel', $filters, ['Oktober 2026', 'November 2026']],
            ['reports.expense.excel', [], ['September 2026', 'Oktober 2026', 'November 2026']],
            ['reports.expense.excel', ['q' => 'tidak ditemukan'], ['Pengeluaran']],
            ['excel.expenses.monthly', ['q' => 'Beban', 'date_to' => '2026-09-30'], ['September 2026']],
            ['excel.expenses', ['q' => 'Beban', 'date_to' => '2026-09-30'], ['September 2026']],
        ] as [$route, $query, $sheetNames]) {
            $response = $this->get(route($route, $query + ['page' => 2]))
                ->assertOk()->assertDownload('Laporan_Pengeluaran.xlsx');
            $file = tempnam(sys_get_temp_dir(), 'expense-report-');
            try {
                file_put_contents($file, $response->streamedContent());
                $book = IOFactory::load($file);
                $this->assertSame($sheetNames, $book->getSheetNames());
                if ($query === $filters) {
                    $october = $book->getSheet(0);
                    $this->assertSame('PENGELUARAN OKTOBER 2026', $october->getCell('A1')->getValue());
                    $this->assertArrayHasKey('A1:C2', $october->getMergeCells());
                    $this->assertSame('Kamis, 01 Oktober 2026', $october->getCell('A4')->getValue());
                    $this->assertSame('244C6B', $october->getStyle('C5')->getFill()->getStartColor()->getRGB());
                    $this->assertEquals(75.75, $october->getCell('C8')->getCalculatedValue());
                    $this->assertEquals(75.75, $october->getCell('C10')->getCalculatedValue());
                    $this->assertEquals(10, $book->getSheet(1)->getCell('C9')->getCalculatedValue());
                } elseif ($query === []) {
                    $this->assertEquals(225.75, $book->getSheet(1)->getCell('C15')->getCalculatedValue());
                } elseif ($route !== 'reports.expense.excel') {
                    $this->assertEquals(25, $book->getSheet(0)->getCell('C9')->getCalculatedValue());
                } else {
                    $this->assertSame('Belum ada data pengeluaran.', $book->getSheet(0)->getCell('A4')->getValue());
                }
                $book->disconnectWorksheets();
            } finally {
                unlink($file);
            }
        }
    }

    public function test_yearly_expense_totals_include_all_active_rows_per_account_and_month(): void
    {
        $this->prepareReport();
        $account = DB::table('chart_accounts')->where('code', '5001')->value('id');
        $base = ['chart_account_id' => $account, 'description' => 'Uji rekap', 'created_by' => auth()->id(),
            'payment_method' => 'CASH', 'cash_bank_account_id' => DB::table('cash_bank_accounts')->value('id')];
        foreach ([['2026-10-01', 12500, 'ACTIVE'], ['2026-10-31', 2500, 'ACTIVE'],
            ['2026-11-01', 5000, 'ACTIVE'], ['2026-11-15', 9000, 'CANCELLED']] as $i => [$date, $amount, $status]) {
            DB::table('expenses')->insert($base + ['expense_no' => 'YEARLY-'.$i, 'expense_date' => $date, 'amount' => $amount, 'status' => $status]);
        }
        $response = $this->get(route('reports.yearly', ['year' => 2026]))->assertOk();
        $this->assertEquals(20000, $response->viewData('totalExpense'));
        $this->assertEquals(15000, $response->viewData('expenseMonths')[10]);
        $this->assertEquals(5000, $response->viewData('expenseMonths')[11]);
    }

    public function test_dashboard_and_reports_use_the_same_coa_group_and_keep_unmapped_income(): void
    {
        $this->prepareReport();
        auth()->user()->roles()->sync([DB::table('roles')->where('code', 'ACCOUNTING')->value('id')]);
        auth()->user()->unsetRelation('roles');
        (require database_path('migrations/2026_10_24_120000_create_insurance_monthly_claims.php'))->up();
        $group = \App\Models\FinancialGroup::create(['code'=>'REV_CUSTOM', 'name'=>'Grup Pendapatan Uji', 'type'=>'INCOME']);
        $account = \App\Models\ChartAccount::create(['code'=>'REV-TEST', 'name'=>'COA Uji', 'type'=>'REVENUE',
            'normal_balance'=>'CREDIT', 'financial_group_id'=>$group->id]);
        DB::table('financial_groups')->where('code', 'REV_SERVICE')->update(['is_active'=>false]);
        $fields = ['transaction_date'=>'2026-10-15', 'cashier_id'=>auth()->id(), 'payment_method'=>'CASH', 'status'=>'ACTIVE'];
        Receipt::create($fields + ['transaction_no'=>'MATCHED', 'chart_account_id'=>$account->id, 'amount'=>35000]);
        Receipt::create($fields + ['transaction_no'=>'UNMAPPED', 'amount'=>15000]);

        $dashboard = $this->get(route('dashboard', ['tahun'=>2026]))->assertOk();
        $this->assertEquals(['REV_CUSTOM'=>35000, 'REV_UNMAPPED'=>15000], $dashboard->viewData('incomeByGroup')->pluck('total', 'code')->all());
        $this->get(route('dashboard', ['tahun'=>2026, 'sort_table'=>'dashboard-receipts', 'sort'=>'amount', 'direction'=>'asc']))
            ->assertOk()->assertViewHas('latestReceipts', fn ($rows) => $rows->pluck('transaction_no')->all() === ['UNMAPPED', 'MATCHED']);
        foreach (['monthly'=>['month'=>10, 'year'=>2026], 'yearly'=>['year'=>2026]] as $report => $period) {
            $this->get(route('reports.'.$report, $period))->assertOk()->assertViewHas('totalIncome', 50000)
                ->assertSee('Grup Pendapatan Uji')->assertSee('Pemasukan tanpa grup laporan');
        }
        $this->get(route('reports.monthly.detail', ['month'=>10, 'year'=>2026, 'kind'=>'income', 'group'=>'REV_UNMAPPED']))
            ->assertOk()->assertViewHas('total', 15000);
        $this->get(route('reports.income'))->assertOk()->assertSee('Grup Pendapatan Uji');
    }

    private function prepareReport(): void
    {
        foreach (['2026_10_29_000001_create_fixed_asset_module.php', '2026_10_29_000002_index_asset_duplicate_candidates.php', '2026_10_29_000003_support_manual_asset_entry.php', '2026_10_29_000004_support_asset_editing_and_soft_deletes.php'] as $file) {
            (require database_path('migrations/'.$file))->up();
        }
        $role = DB::table('roles')->insertGetId([
            'application_id' => DB::table('applications')->value('id'),
            'code' => 'ACCOUNTING', 'name' => 'Accounting',
        ]);
        auth()->user()->roles()->attach($role);
        auth()->user()->unsetRelation('roles');
    }

    public function test_export_uses_displayed_period_and_existing_report_totals(): void
    {
        $this->prepareReport();
        Receipt::create([
            'transaction_no' => 'PDF-TEST', 'transaction_date' => '2026-10-15',
            'income_code' => 'TEST', 'amount' => 250000, 'status' => 'ACTIVE',
            'cashier_id' => auth()->id(), 'payment_method' => 'CASH',
        ]);
        Expense::create([
            'expense_no' => 'PDF-EXP', 'expense_date' => '2026-10-16',
            'expense_type' => 'GENERAL',
            'chart_account_id' => DB::table('chart_accounts')->where('code', '5001')->value('id'),
            'description' => 'PDF test', 'amount' => 75000, 'status' => 'ACTIVE',
            'created_by' => auth()->id(), 'payment_method' => 'CASH',
            'cash_bank_account_id' => DB::table('cash_bank_accounts')->value('id'),
        ]);
        $before = [Receipt::count(), Expense::count()];
        foreach (['monthly' => ['month' => 10, 'year' => 2026], 'yearly' => ['year' => 2026]] as $report => $period) {
            $response = $this->get(route('reports.'.$report, $period))->assertOk()
                ->assertSee('Export PDF')->assertSee('report-pdf.js')->assertSee('Grafik Inventaris &amp; Aktiva', false)->assertSee('data-pdf-flatten')->assertSee('asset-reports.css')
                ->assertSee($report === 'monthly' ? 'Laporan_Bulanan_2026-10.pdf' : 'Laporan_Tahunan_2026.pdf');
            $this->assertEquals(250000, $response->viewData('totalIncome'));
            $this->assertEquals(75000, $response->viewData('totalExpense'));
            $this->assertEquals(175000, $response->viewData('surplus'));
            $this->assertSame($report === 'monthly' ? '2026-10' : '2026', $response->viewData('assetReport')['period']);
            if ($report === 'yearly') {
                $this->assertEquals(250000, $response->viewData('incomeMonths')[10]);
                $this->assertEquals(75000, $response->viewData('expenseMonths')[10]);
            }
        }
        $this->assertSame($before, [Receipt::count(), Expense::count()]);
    }

    public function test_empty_and_other_periods_keep_export_available(): void
    {
        $this->prepareReport();
        $this->get(route('reports.monthly', ['month' => 2, 'year' => 2025]))->assertOk()
            ->assertSee('Laporan_Bulanan_2025-02.pdf')->assertSee('Belum ada transaksi')
            ->assertViewHas('totalIncome', 0)->assertViewHas('totalExpense', 0);
        $this->get(route('reports.yearly', ['year' => 2025]))->assertOk()
            ->assertSee('Laporan_Tahunan_2025.pdf')->assertViewHas('totalIncome', 0);
    }

    public function test_reports_still_require_authentication(): void
    {
        auth()->logout();
        $this->get(route('reports.monthly'))->assertRedirect(route('login'));
        $this->get(route('reports.yearly'))->assertRedirect(route('login'));
    }

    public function test_dashboard_and_reports_include_document_inventory_without_capitalizing_it(): void
    {
        $this->prepareReport();
        (require database_path('migrations/2026_10_24_120000_create_insurance_monthly_claims.php'))->up();
        Asset::create(['name' => 'Monitor inventaris', 'inventory_type' => 'IT', 'category' => 'IT', 'location' => 'IGD', 'quantity' => 2, 'condition' => 'GOOD', 'source_price' => 9000000, 'fingerprint' => hash('sha256', 'chart-test'), 'qr_token' => (string) Str::uuid(), 'created_by' => auth()->id(), 'verified_by' => auth()->id(), 'verified_at' => now()]);
        foreach (['dashboard' => ['tahun' => 2026], 'reports.monthly' => ['year' => 2026, 'month' => 10], 'reports.yearly' => ['year' => 2026]] as $route => $query) {
            $response = $this->get(route($route, $query))->assertOk()->assertSee('Grafik Inventaris &amp; Aktiva', false);
            $this->assertSame(1, $response->viewData('assetReport')['inventory_count']);
            $this->assertEquals(0, $response->viewData('assetReport')['position']['cost']);
        }
        $this->assertSame(0, AssetCapitalization::count());
        $this->assertSame(0, JournalEntry::count());
    }
}
