<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
class Receipt extends Model {
    public const SERVICE_TYPES = [
        'RAWAT_JALAN' => 'Rawat Jalan',
        'RAWAT_INAP' => 'Rawat Inap',
        'MCU' => 'MCU',
        'LAINNYA' => 'Lainnya',
    ];

    protected $fillable=['transaction_no','transaction_date','chart_account_id','income_code','doctor_name','hd','rs','patient_id','medical_record_no','patient_name','service_unit_id','guarantor_id','service_type','amount','payment_method','cash_bank_account_id','notes','cashier_id','status'];
    protected function casts():array{return ['transaction_date'=>'date','amount'=>'decimal:2'];}

    public function scopeFilterTransactions(Builder $query, array $filters): void
    {
        foreach (['date_from' => '>=', 'date_to' => '<='] as $key => $operator) {
            if (filled($filters[$key] ?? null)) {
                $bound = $key === 'date_to' ? $filters[$key].' 23:59:59.999999' : $filters[$key];
                $query->where('receipts.transaction_date', $operator, $bound);
            }
        }
        foreach (['account_id' => 'chart_account_id', 'cashier_id' => 'cashier_id'] as $key => $column) {
            if (filled($filters[$key] ?? null)) {
                $query->where('receipts.'.$column, $filters[$key]);
            }
        }
        $search = trim($filters['search'] ?? '');
        if ($search !== '') {
            $term = "%{$search}%";
            $query->where(fn ($rows) => $rows
                ->where('receipts.transaction_no', 'like', $term)
                ->orWhere('receipts.income_code', 'like', $term)
                ->orWhere('receipts.notes', 'like', $term)
                ->orWhere('receipts.doctor_name', 'like', $term)
                ->orWhereHas('account', fn ($account) => $account->where('code', 'like', $term)->orWhere('name', 'like', $term)));
        }
    }

    public function account(){return $this->belongsTo(ChartAccount::class,'chart_account_id');}
    public function patient(){return $this->belongsTo(Patient::class)->withTrashed();}
    public function serviceUnit(){return $this->belongsTo(ServiceUnit::class);}
    public function guarantor(){return $this->belongsTo(Guarantor::class);}
    public function cashBankAccount(){return $this->belongsTo(CashBankAccount::class);}
    public function cashier(){return $this->belongsTo(User::class,'cashier_id');}
    public function bpjsClaimPayments()
    {
        return $this->hasMany(BpjsClaimPayment::class);
    }

    public function financialFieldsLocked(): bool
    {
        if (!array_key_exists('journal_exists', $this->getAttributes())
            || !array_key_exists('bpjs_claim_payments_exists', $this->getAttributes())) {
            $this->loadExists(['journal', 'bpjsClaimPayments']);
        }

        return $this->journal_exists || $this->bpjs_claim_payments_exists;
    }

    public function journal(){return $this->morphOne(JournalEntry::class,'source');}
    public function referralExpense(){return $this->hasOne(Expense::class)->where('expense_type','REFERRAL');}
}
