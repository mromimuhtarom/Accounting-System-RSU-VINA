@php
    $definitions = [
        'expense_date' => ['Tanggal', 'date'],
        'chart_account_id' => ['COA', 'master'],
        'description' => ['Keterangan', 'textarea'],
        'amount' => ['Nominal (Rp)', 'number'],
        'payment_method' => ['Metode Pembayaran', 'payment'],
        'cash_bank_account_id' => ['Kas/Bank', 'master'],
        'reference_no' => ['Nomor Referensi', 'text'],
        'expense_no' => ['Nomor Transaksi', 'text'],
    ];
@endphp
<details>
    <summary>Edit Pengeluaran</summary>
    <div class="form-grid">
        @foreach($definitions as $field => [$label, $type])
            @php
                $id = 'expense-import-'.$i.'-'.$field;
                $name = "overrides[$i][$field]";
                $value = (string) ($row['data'][$field] ?? '');
                if ($type === 'date' && !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) $value = '';
                if ($type === 'number' && !preg_match('/^\d+(?:\.\d{1,2})?$/D', $value)) $value = '';
                if ($type === 'payment' && !isset(\App\Services\SmartExcelImport::EXPENSE_PAYMENTS[$value])) $value = '';
                $master = $type === 'master' ? $masterById[$field]->get($value) : null;
                if ($type === 'master' && !$master) $value = '';
            @endphp
            <div class="field">
                <label for="{{ $id }}">{{ $label }}</label>
                @if($type === 'master')
                    <select id="{{ $id }}" class="ss-native" name="{{ $name }}" data-import-master="{{ $field }}" data-import-original="{{ $value }}">
                        <option value="">{{ $field === 'cash_bank_account_id' ? 'Gunakan Kas/Bank bawaan' : 'Pilih COA' }}</option>
                        @if($master)
                            <option value="{{ $value }}" selected>{{ $master->code }} — {{ $master->name }}</option>
                        @endif
                    </select>
                @elseif($type === 'payment')
                    <select id="{{ $id }}" class="ss-native" name="{{ $name }}" data-import-original="{{ $value }}">
                        <option value="">Gunakan metode bawaan</option>
                        @foreach(\App\Services\SmartExcelImport::EXPENSE_PAYMENTS as $key => $text)
                            <option value="{{ $key }}" @selected($value === $key)>{{ $text }}</option>
                        @endforeach
                    </select>
                @elseif($type === 'textarea')
                    <textarea id="{{ $id }}" name="{{ $name }}" maxlength="500" data-import-original="{{ $value }}">{{ $value }}</textarea>
                @else
                    <input id="{{ $id }}" type="{{ $type }}" name="{{ $name }}" value="{{ $value }}" data-import-original="{{ $value }}"
                        @if($type === 'number') step="0.01" inputmode="decimal" @endif
                        @if($field === 'reference_no') maxlength="100" @elseif($field === 'expense_no') maxlength="50" @endif>
                @endif
            </div>
        @endforeach
    </div>
</details>
