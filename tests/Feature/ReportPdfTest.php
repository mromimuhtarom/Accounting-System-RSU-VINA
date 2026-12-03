<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetCapitalization;
use App\Models\Expense;
use App\Models\JournalEntry;
use App\Models\Receipt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ReportPdfTest extends ExpenseAccessTest
{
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
