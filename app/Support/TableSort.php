<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;

class TableSort
{
    public static function apply(Builder|Relation $query, string $table): Builder|Relation
    {
        $request = request();
        $key = $request->query('sort');
        $direction = $request->query('direction');
        if ($request->query('sort_table') !== $table || !is_string($key) || !in_array($direction, ['asc', 'desc'], true)) {
            return $query;
        }

        $column = self::columns($table)[$key] ?? null;
        if ($column === null) {
            return $query;
        }

        $model = $query->getModel();
        $expression = $column;
        if ($column instanceof \Illuminate\Contracts\Database\Query\Expression) {
            $expression = $column;
        } elseif (is_array($column)) {
            [$relatedTable, $foreignKey, $field] = $column;
            $expression = DB::table($relatedTable)->select($field)->whereColumn($relatedTable.'.id', $model->qualifyColumn($foreignKey));
        } elseif (!str_starts_with($column, '@')) {
            $expression = $model->qualifyColumn($column);
        } else {
            $expression = substr($column, 1);
        }

        $query->reorder($expression, $direction);
        if ($table === 'claims' && $key === 'period') {
            $query->orderBy($model->qualifyColumn('month'), $direction);
        }
        return $query->orderBy($model->getQualifiedKeyName());
    }

    private static function columns(string $table): array
    {
        return match ($table) {
            'receipts', 'report-income' => [
                'date'=>'transaction_date', 'number'=>'transaction_no',
                'account'=>DB::raw('COALESCE((SELECT code FROM chart_accounts WHERE id = receipts.chart_account_id), receipts.income_code)'),
                'report_group'=>self::incomeReportGroup(),
                'description'=>'notes', 'doctor'=>'doctor_name', 'hd'=>'hd', 'rs'=>'rs', 'amount'=>'amount',
                'operator'=>['users','cashier_id','name'],
            ],
            'expenses', 'report-expense', 'referrals', 'recipient-expenses' => [
                'date'=>'expense_date', 'number'=>'expense_no', 'type'=>'expense_type', 'account'=>['chart_accounts','chart_account_id','code'],
                'recipient'=>['referral_recipients','referral_recipient_id','name'], 'patient'=>'referral_patient_name', 'rm'=>'referral_medical_record_no',
                'procedure'=>'referral_procedure', 'description'=>'description', 'bank'=>['cash_bank_accounts','cash_bank_account_id','name'],
                'amount'=>'amount', 'operator'=>['users','created_by','name'], 'status'=>'status',
                'report_group'=>DB::raw("COALESCE((
                    SELECT fg.name FROM chart_accounts a JOIN financial_groups fg ON fg.id = a.financial_group_id
                    WHERE a.id = expenses.chart_account_id AND fg.type = 'EXPENSE' AND fg.is_active = 1
                ), 'Pengeluaran tanpa grup laporan')"),
            ],
            'detail-income' => ['date'=>'transaction_date', 'number'=>'transaction_no', 'account'=>['chart_accounts','chart_account_id','name'],
                'description'=>'notes', 'counterparty'=>['guarantors','guarantor_id','name'], 'amount'=>'amount'],
            'detail-expense' => ['date'=>'expense_date', 'number'=>'expense_no', 'account'=>['chart_accounts','chart_account_id','name'],
                'description'=>'description', 'counterparty'=>'payment_method', 'amount'=>'amount'],
            'recipients' => ['code'=>'code', 'name'=>'name', 'contact'=>'phone', 'status'=>'is_active'],
            'patients' => ['code'=>'medical_record_no', 'name'=>'name', 'gender'=>'gender', 'birth'=>'birth_date', 'contact'=>'phone'],
            'assets' => ['code'=>'code', 'name'=>'name', 'location'=>'location', 'quantity'=>'quantity', 'condition'=>'condition', 'status'=>'status'],
            'asset-events' => ['date'=>'event_date', 'type'=>'type', 'operator'=>'created_by'],
            'journals' => ['date'=>'journal_date', 'number'=>'journal_no', 'reference'=>'reference', 'description'=>'description', 'operator'=>['users','created_by','name']],
            'journal-lines' => ['account'=>['chart_accounts','chart_account_id','code'], 'description'=>'description', 'debit'=>'debit', 'credit'=>'credit'],
            'dashboard-receipts' => [
                'date'=>'transaction_date', 'number'=>'transaction_no', 'amount'=>'amount', 'method'=>'payment_method',
                'account'=>DB::raw('COALESCE((SELECT code FROM chart_accounts WHERE id = receipts.chart_account_id), receipts.income_code)'),
                'patient'=>DB::raw('COALESCE((SELECT name FROM patients WHERE id = receipts.patient_id AND deleted_at IS NULL), receipts.patient_name)'),
                'unit'=>['service_units','service_unit_id','name'], 'guarantor'=>['guarantors','guarantor_id','name'],
                'operator'=>['users','cashier_id','name'],
            ],
            'ledger' => ['date'=>['journal_entries','journal_entry_id','journal_date'], 'number'=>['journal_entries','journal_entry_id','journal_no'],
                'description'=>['journal_entries','journal_entry_id','description'], 'debit'=>'debit', 'credit'=>'credit'],
            'source-receipts' => ['date'=>'transaction_date', 'number'=>'transaction_no', 'description'=>'notes',
                'account'=>['chart_accounts','chart_account_id','code'], 'bank'=>['cash_bank_accounts','cash_bank_account_id','name'], 'amount'=>'amount'],
            'source-expenses' => ['date'=>'expense_date', 'number'=>'expense_no', 'description'=>'description',
                'account'=>['chart_accounts','chart_account_id','code'], 'bank'=>['cash_bank_accounts','cash_bank_account_id','name'], 'amount'=>'amount'],
            'claims' => ['period'=>'year', 'guarantor'=>['guarantors','guarantor_id','name'], 'service'=>'service_type',
                'claimed'=>'claimed_amount', 'approved'=>'approved_amount', 'paid'=>'paid_amount',
                'remaining'=>DB::raw('CASE WHEN approved_amount > paid_amount THEN approved_amount - paid_amount ELSE 0 END'), 'status'=>'status'],
            'bpjs' => ['number'=>'sep_no', 'service'=>'service_type', 'patient'=>'patient_name', 'claimed'=>'claimed_amount',
                'approved'=>'approved_amount', 'paid'=>'@paid_amount', 'status'=>'status'],
            'activity' => ['date'=>'occurred_at', 'actor'=>'actor_name', 'menu'=>'menu', 'action'=>'action', 'device'=>'device_name', 'subject'=>'subject_label'],
            'users' => ['name'=>'name', 'email'=>'email', 'status'=>'is_active', 'login'=>'last_login_at'],
            'online-users' => ['name'=>'name', 'status'=>'@has_online_session',
                'login'=>DB::raw('(SELECT MAX(last_activity_at) FROM authentication_sessions WHERE actor_id = users.id)')],
            'master' => ['code'=>'code', 'name'=>'name', 'status'=>'is_active'],
            'financial-groups' => ['code'=>'code', 'name'=>'name', 'type'=>'type', 'order'=>'sort_order', 'status'=>'is_active'],
            default => [],
        };
    }

    private static function incomeReportGroup(): \Illuminate\Contracts\Database\Query\Expression
    {
        return DB::raw("COALESCE(
            (SELECT fg.name FROM chart_accounts a JOIN financial_groups fg ON fg.id = a.financial_group_id
                WHERE a.id = receipts.chart_account_id AND fg.type = 'INCOME' AND fg.is_active = 1),
            (SELECT fg.name FROM financial_groups fg WHERE fg.type = 'INCOME' AND fg.is_active = 1 AND fg.code = COALESCE(
                (SELECT CASE WHEN p.is_bpjs = 1 OR p.category = 'BPJS' THEN 'REV_BPJS'
                    WHEN p.category IN ('PRIVATE_INSURANCE', 'CORPORATE', 'OTHER') THEN 'REV_GUARANTOR' ELSE 'REV_SERVICE' END
                    FROM guarantors p WHERE p.id = receipts.guarantor_id),
                'REV_SERVICE')),
            'Pemasukan tanpa grup laporan'
        )");
    }
}
