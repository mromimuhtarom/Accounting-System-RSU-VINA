<?php

namespace App\Services;

use App\Models\Receipt;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReceiptEditing
{
    public function update(Receipt $receipt, Request $request, callable $validateFullForm): void
    {
        DB::transaction(function () use ($receipt, $request, $validateFullForm) {
            $current = Receipt::query()->lockForUpdate()->findOrFail($receipt->getKey());

            // Allow a doctor correction even if required fields on a legacy receipt are incomplete.
            if (array_keys($request->except('_token', '_method')) === ['doctor_name']) {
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
}
