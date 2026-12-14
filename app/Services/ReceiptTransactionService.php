<?php

namespace App\Services;

use App\Models\Receipt;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReceiptTransactionService
{
    public function update(Receipt $receipt, Request $request, callable $validateFullForm): void
    {
        DB::transaction(function () use ($receipt, $request, $validateFullForm) {
            $current = Receipt::query()->lockForUpdate()->findOrFail($receipt->getKey());

            // Allow a doctor correction even if required fields on a legacy receipt are incomplete.
            if (array_keys($request->except('_token', '_method', '_list')) === ['doctor_name']) {
                $current->update($request->validate(['doctor_name' => ['present', 'nullable', 'string', 'max:150']]));

                return;
            }

            if ($current->financialFieldsLocked()) {
                throw ValidationException::withMessages([
                    'transaction' => 'Jurnal atau pelunasan BPJS sudah tercatat. Buka kembali form untuk mengubah nama dokter.',
                ]);
            }

            $current->update($validateFullForm($request));
        });
    }

    public function delete(Receipt $receipt, bool $allowJournalDeletion = false): ?string
    {
        return DB::transaction(function () use ($receipt, $allowJournalDeletion) {
            $current = Receipt::query()->lockForUpdate()->findOrFail($receipt->getKey());
            $current->loadExists(['bpjsClaimPayments', 'journal', 'referralExpense']);

            if ($current->bpjs_claim_payments_exists) {
                return 'Penerimaan terkait pelunasan BPJS. Lakukan koreksi melalui rekonsiliasi BPJS.';
            }
            if ($current->referral_expense_exists) {
                return 'Penerimaan terkait pengeluaran referral. Selesaikan koreksi referral sebelum menghapus penerimaan.';
            }
            if ($current->journal_exists) {
                if (!$allowJournalDeletion) {
                    return 'Penerimaan sudah dijurnal. Hubungi Accounting untuk menghapusnya.';
                }
                foreach ($current->journal()->lockForUpdate()->get() as $journal) {
                    $journal->lines()->get()->each->delete();
                    $journal->delete();
                }
            }

            $current->delete();

            return null;
        });
    }
}
