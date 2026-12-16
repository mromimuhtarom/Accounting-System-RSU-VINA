<?php

namespace App\Http\Controllers\Accounting;

use App\Http\Controllers\Controller;
use App\Models\CashBankAccount;
use App\Models\ChartAccount;
use App\Models\Expense;

use App\Services\JournalService;
use App\Services\ExpenseTransactionService;
use Illuminate\Http\Request;


use Illuminate\Validation\ValidationException;

class ExpenseController extends Controller
{
    public function index(Request $request)
    {
        $query = Expense::with([
            'account:id,code,name',
            'cashBankAccount:id,name',
            'creator:id,name',
        ])->withExists('journal')->where('expense_type', 'GENERAL')->latest('expense_date')->latest('id');

        if ($request->filled('q')) {
            $term = trim((string) $request->input('q'));
            $query->where(function ($q) use ($term) {
                $q->where('expense_no','like','%'.$term.'%')
                  ->orWhere('description','like','%'.$term.'%')
                  ->orWhere('reference_no','like','%'.$term.'%')
                  ->orWhereHas('account', fn ($account) => $account->where('name', 'like', '%'.$term.'%')->orWhere('code', 'like', '%'.$term.'%'));
            });
        }
        if ($request->filled('date_from')) {
            $query->where('expense_date', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->where('expense_date', '<=', $request->date_to);
        }

        return view('accounting.expenses.index', [
            'expenses' => \App\Support\TableSort::apply($query, 'expenses')->paginate(10)->withQueryString(),
            'routePrefix' => $this->routePrefix($request),
            'isCashier' => $this->isCashier($request),
        ]);
    }

    public function create(Request $request)
    {
        return view($request->boolean('multiple') ? 'transactions.batch' : 'accounting.expenses.create', array_merge(
            $this->formData(),
            ['routePrefix' => $this->routePrefix($request), 'module'=>'expenses', 'action'=>\App\Support\ListNavigation::action($this->routePrefix($request).'.store'), 'singleUrl'=>\App\Support\ListNavigation::action($this->routePrefix($request).'.create'), 'returnUrl'=>\App\Support\ListNavigation::url($this->routePrefix($request).'.index')]
        ));
    }

    public function store(Request $request)
    {
        if ($request->exists('rows')) return app(\App\Services\BatchTransactionService::class)->store($request, fn ($row) => $this->validated($row), fn ($row) => $this->store($row), $this->routePrefix($request).'.index');
        $data = $this->validated($request);
        $data['expense_no'] = 'EXP-' . (string) \Illuminate\Support\Str::ulid();
        $data['expense_type'] = 'GENERAL';
        $data['created_by'] = $request->user()->id;
        $data['status'] = 'ACTIVE';

        $path = app(\App\Services\TransactionEvidence::class)->store($request);
        if ($path) $data['attachment_path'] = $path;
        unset($data['attachment']);

        try { Expense::create($data); }
        catch (\Throwable $e) {
            app(\App\Services\TransactionEvidence::class)->delete($path);
            throw $e;
        }

        return \App\Support\ListNavigation::redirect($this->routePrefix($request) . '.index')
            ->with('success', 'Pengeluaran berhasil disimpan.');
    }

    public function edit(Request $request, Expense $pengeluaran)
    {
        $this->ensureAccessible($request, $pengeluaran);

        if ($pengeluaran->expense_type === 'REFERRAL') {
            return redirect()->to(\App\Support\ListNavigation::action('accounting.referrals.edit', $pengeluaran));
        }

        return view('accounting.expenses.edit', array_merge(
            $this->formData(),
            [
                'expense' => $pengeluaran,
                'routePrefix' => $this->routePrefix($request),
            ]
        ));
    }

    public function update(Request $request, Expense $pengeluaran)
    {
        $this->ensureAccessible($request, $pengeluaran);

        if ($pengeluaran->expense_type === 'REFERRAL') {
            abort(404);
        }

        $data = $this->validated($request);

        $path = app(\App\Services\TransactionEvidence::class)->store($request);
        $oldPath = $pengeluaran->attachment_path;
        if ($path) $data['attachment_path'] = $path;

        unset($data['attachment']);
        try { app(ExpenseTransactionService::class)->update($pengeluaran, $data); }
        catch (\Throwable $e) {
            app(\App\Services\TransactionEvidence::class)->delete($path);
            throw $e;
        }
        if ($path) app(\App\Services\TransactionEvidence::class)->retire($oldPath);

        return \App\Support\ListNavigation::redirect($this->routePrefix($request) . '.index')
            ->with('success', 'Pengeluaran diperbarui.');
    }

    public function destroy(Request $request, Expense $pengeluaran)
    {
        $this->ensureAccessible($request, $pengeluaran);

        if ($pengeluaran->expense_type === 'REFERRAL') {
            return back()->with('error', 'Pengeluaran Referal dikelola melalui module Referal.');
        }

        $path = $pengeluaran->attachment_path;
        app(ExpenseTransactionService::class)->delete($pengeluaran);
        app(\App\Services\TransactionEvidence::class)->retire($path);

        return \App\Support\ListNavigation::redirect($this->routePrefix($request) . '.index')
            ->with('success', 'Pengeluaran berhasil dihapus.');
    }

    public function attachment(Request $request, Expense $pengeluaran)
    {
        $this->ensureAccessible($request, $pengeluaran);
        abort_unless($pengeluaran->expense_type === 'GENERAL' && $pengeluaran->attachment_path, 404);
        return app(\App\Services\TransactionEvidence::class)->open($pengeluaran->attachment_path);
    }

    public function generateJournal(
        Expense $expense,
        JournalService $service,
        Request $request
    ) {
        $service->fromExpense(
            $expense,
            $request->user()->id
        );

        return back()->with(
            'success',
            'Jurnal pengeluaran berhasil dibuat.'
        );
    }

    private function formData(): array
    {
        return [
            'accounts' => $this->expenseAccounts()->orderBy('code')->get(['id', 'code', 'name']),
            'cashBanks' => CashBankAccount::where('is_active', true)->get(['id', 'name']),
        ];
    }

    public function validated(Request $request, bool $mastersResolved = false): array
    {
        $data = $request->validate([
            'expense_date' => ['required', 'date'],
            'chart_account_id' => ['required', 'integer'],
            'description' => ['required', 'string', 'max:500'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'payment_method' => ['required', 'in:CASH,TRANSFER,QRIS,CARD'],
            'cash_bank_account_id' => $mastersResolved ? ['required', 'integer'] : ['required', 'exists:cash_bank_accounts,id'],
            'reference_no' => ['nullable', 'string', 'max:100'],
            'attachment' => ['nullable', 'file', 'max:5120'],
            ...($mastersResolved ? ['expense_no' => ['nullable', 'string', 'max:50']] : []),
        ]);

        if (!$mastersResolved && !$this->expenseAccounts()->whereKey($data['chart_account_id'])->exists()) {
            throw ValidationException::withMessages(['chart_account_id' => 'Pilih COA Beban umum yang aktif.']);
        }

        return $data;
    }

    private function expenseAccounts(): \Illuminate\Database\Eloquent\Builder
    {
        return ChartAccount::where('is_active', true)->where('type', 'EXPENSE')->where('is_referral', false);
    }

    private function ensureAccessible(Request $request, Expense $expense): void
    {
        abort_unless($request->user()?->canManageTransaction($expense->created_by), 403);

        if (!$this->isCashier($request)) {
            return;
        }

        abort_unless(
            $expense->expense_type === 'GENERAL',
            403
        );
    }

    private function isCashier(Request $request): bool
    {
        return $request->user()?->accountingRole() === 'KASIR';
    }

    private function routePrefix(Request $request): string
    {
        $routeName = (string) $request->route()?->getName();

        return str_starts_with($routeName, 'cashier.')
            ? 'cashier.expenses'
            : 'accounting.pengeluaran';
    }
}
