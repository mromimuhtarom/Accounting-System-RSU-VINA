<?php

namespace App\Http\Controllers\Cashier;

use App\Http\Controllers\Controller;
use App\Models\ChartAccount;
use App\Models\Receipt;
use App\Models\Guarantor;
use App\Services\ReceiptTransactionService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ReceiptController extends Controller
{
    public function index(Request $request)
    {
        $visible = Receipt::query();
        if ($this->isInsurance()) $visible->whereHas('guarantor', fn ($q) => $q->whereIn('category', Guarantor::INSURANCE_CATEGORIES));
        $query = (clone $visible)->with(['account:id,code,name', 'cashier:id,name'])
            ->withExists(['journal', 'referralExpense', 'bpjsClaimPayments'])
            ->latest('transaction_date')
            ->latest('id');

        $query->filterTransactions($request->only(['date_from', 'date_to', 'account_id', 'cashier_id', 'search']));

        $page = \App\Support\TableSort::apply($query, 'receipts')->paginate(10)->withQueryString();

        return view('cashier.receipts.index', [
            'receipts' => $page,
            'accounts' => $this->accounts(),
            'routePrefix' => $this->routePrefix(),
            'isInsurance' => $this->isInsurance(),
            'cashiers' => \App\Models\User::query()->whereIn('id', $visible->select('cashier_id')->whereNotNull('cashier_id'))->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function create()
    {
        return view(request()->boolean('multiple') ? 'transactions.batch' : 'cashier.receipts.create', [
            'module'=>'receipts', 'action'=>\App\Support\ListNavigation::action($this->routePrefix().'.store'), 'singleUrl'=>\App\Support\ListNavigation::action($this->routePrefix().'.create'), 'returnUrl'=>\App\Support\ListNavigation::url($this->routePrefix().'.index'),
            'accounts' => $this->accounts(),
            'guarantors' => $this->guarantors(),
            'routePrefix' => $this->routePrefix(),
            'isInsurance' => $this->isInsurance(),
        ]);
    }

    public function store(Request $request)
    {
        if ($request->exists('rows')) return app(\App\Services\BatchTransactionService::class)->store($request, fn ($row) => $this->validatedData($row), fn ($row) => $this->store($row), $this->routePrefix().'.index');
        $data = $this->validatedData($request);
        $data['transaction_no'] = 'RCV-'
            . now()->format('YmdHis')
            . '-'
            . (string) \Illuminate\Support\Str::ulid();
        $data['cashier_id'] = $request->user()->id;
        $data['status'] = 'ACTIVE';

        $posted = \Illuminate\Support\Facades\DB::transaction(function () use ($data, $request) {
            $receipt = Receipt::create($data);
            return app(\App\Services\AutomaticJournalService::class)->receipt($receipt, $request->user()->id);
        });

        return \App\Support\ListNavigation::redirect($this->routePrefix() . '.index')
            ->with('success', $posted ? 'Penerimaan tersimpan dan jurnal otomatis terposting.' : 'Penerimaan tersimpan; jurnal menunggu kelengkapan pemetaan akun dan metode pembayaran.');
    }

    public function edit(Request $request, Receipt $receipt)
    {
        $this->ensureOwnedByCashier($request, $receipt);
        if ($this->isInsurance()) {
            if ($receipt->financialFieldsLocked()) {
                return \App\Support\ListNavigation::redirect($this->routePrefix().'.index')->with('error', 'Penerimaan terkait jurnal atau pelunasan BPJS.');
            }
        } elseif ($request->boolean('doctor') || $receipt->financialFieldsLocked()) {
            return view('transactions.receipt-doctor-edit', [
                'receipt' => $receipt, 'routePrefix' => $this->routePrefix(),
            ]);
        }

        return view('cashier.receipts.edit', [
            'receipt' => $receipt,
            'accounts' => $this->accounts(),
            'guarantors' => $this->guarantors(),
            'routePrefix' => $this->routePrefix(),
            'isInsurance' => $this->isInsurance(),
        ]);
    }

    public function update(Request $request, Receipt $receipt)
    {
        $this->ensureOwnedByCashier($request, $receipt);
        if ($this->isInsurance()) {
            if ($receipt->financialFieldsLocked()) {
                return \App\Support\ListNavigation::redirect($this->routePrefix().'.index')->with('error', 'Penerimaan terkait jurnal atau pelunasan BPJS.');
            }
            $receipt->update($this->validatedData($request));
        } else {
            app(ReceiptTransactionService::class)->update($receipt, $request, $this->validatedData(...));
        }

        return \App\Support\ListNavigation::redirect($this->routePrefix() . '.index')
            ->with('success', 'Pemasukan berhasil diperbarui.');
    }

    public function destroy(Request $request, Receipt $receipt)
    {
        $this->ensureOwnedByCashier($request, $receipt);

        $error = app(ReceiptTransactionService::class)->delete($receipt);
        if ($error !== null) {
            return \App\Support\ListNavigation::redirect($this->routePrefix().'.index')->with('error', $error);
        }

        return \App\Support\ListNavigation::redirect($this->routePrefix().'.index')
            ->with('success', 'Pemasukan berhasil dihapus.');
    }

    private function ensureOwnedByCashier(Request $request, Receipt $receipt): void
    {
        abort_unless((int) $receipt->cashier_id === (int) $request->user()->id, 403);
        if ($this->isInsurance()) {
            abort_unless($receipt->guarantor()->whereIn('category', Guarantor::INSURANCE_CATEGORIES)->exists(), 403);
        }
    }

    public function validatedData(Request $request, bool $mastersResolved = false): array
    {
        return $request->validate([
            'transaction_date' => ['required', 'date'],
            'chart_account_id' => ['required', $mastersResolved ? 'integer' : Rule::exists('chart_accounts', 'id')->where('type', 'REVENUE')->where('is_active', 1)],
            'notes' => ['required', 'string', 'max:1000'],
            'doctor_name' => ['nullable', 'string', 'max:150'],
            'hd' => ['nullable', 'string', 'max:100'],
            'rs' => ['nullable', 'string', 'max:100'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'guarantor_id' => [$this->isInsurance() ? 'required' : 'nullable', 'integer',
                ...($mastersResolved ? [] : [$this->isInsurance() ? Rule::exists('guarantors','id')->whereIn('category', Guarantor::INSURANCE_CATEGORIES) : 'exists:guarantors,id'])],
            'service_type' => ['nullable', Rule::in(array_keys(Receipt::SERVICE_TYPES))],
        ]);
    }

    private function accounts()
    {
        return ChartAccount::where('is_active', true)
            ->where('type', 'REVENUE')
            ->orderBy('code')
            ->get(['id', 'code', 'name']);
    }

    private function isInsurance(): bool
    {
        return request()->routeIs('insurance.receipts.*');
    }

    private function routePrefix(): string
    {
        return $this->isInsurance() ? 'insurance.receipts' : 'cashier.receipts';
    }

    private function guarantors()
    {
        $query = Guarantor::query();
        if ($this->isInsurance()) $query->whereIn('category', Guarantor::INSURANCE_CATEGORIES);
        return $query->orderBy('name')->get(['id', 'name']);
    }
}
