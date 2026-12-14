@php
    $definitions = $module === 'receipts' ? [
        'transaction_date' => ['Tanggal Pemasukan', 'date'],
        'chart_account_id' => ['COA', 'master'],
        'notes' => ['Keterangan', 'textarea'],
        'doctor_name' => ['Nama Dokter', 'text'],
        'amount' => ['Nominal (Rp)', 'number'],
        'service_type' => ['Jenis Pelayanan', 'select'],
        'payment_method' => ['Metode Pembayaran', 'select'],
        'cash_bank_account_id' => ['Kas/Bank', 'master'],
        'guarantor_id' => ['Penjamin', 'master'],
        'hd' => ['HD', 'text'],
        'rs' => ['RS', 'text'],
        'transaction_no' => ['Nomor Transaksi', 'text'],
    ] : [
        'expense_date' => ['Tanggal', 'date'],
        'chart_account_id' => ['COA', 'master'],
        'description' => ['Keterangan', 'textarea'],
        'amount' => ['Nominal (Rp)', 'number'],
        'payment_method' => ['Metode Pembayaran', 'select'],
        'cash_bank_account_id' => ['Kas/Bank', 'master'],
        'reference_no' => ['Nomor Referensi', 'text'],
        'expense_no' => ['Nomor Transaksi', 'text'],
    ];
@endphp
<div id="expense-edit-fields-{{ $i }}" class="import-expense-fields">
    @foreach($definitions as $field => [$label, $type])
        @php
            $id = 'expense-import-'.$i.'-'.$field;
            $name = "overrides[$i][$field]";
            $value = (string) ($row['data'][$field] ?? '');
            if ($type === 'date' && !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) $value = '';
            if ($type === 'number' && !preg_match('/^\d+(?:\.\d{1,2})?$/D', $value)) $value = '';
            $choices = $field === 'service_type' ? \App\Models\Receipt::SERVICE_TYPES
                : \App\Services\SmartExcelImport::EXPENSE_PAYMENTS + ($module === 'receipts' ? ['GUARANTOR' => 'Penjamin'] : []);
            if ($type === 'select' && !isset($choices[$value])) $value = '';
            $master = $type === 'master' ? $masterById[$field]->get($value) : null;
            if ($type === 'master' && !$master) $value = '';
        @endphp
        <div class="field @if($type === 'textarea') import-expense-description @endif">
            <label for="{{ $id }}">{{ $label }}</label>
            @if($type === 'master')
                <select id="{{ $id }}" class="ss-native" name="{{ $name }}" data-import-master="{{ $field }}" data-import-original="{{ $value }}">
                    <option value="">{{ $module === 'receipts' ? 'Pilih '.$label : ($field === 'cash_bank_account_id' ? 'Gunakan Kas/Bank bawaan' : 'Pilih COA') }}</option>
                    @if($master)
                        <option value="{{ $value }}" selected>{{ $master->code }} — {{ $master->name }}</option>
                    @endif
                </select>
            @elseif($type === 'select')
                <select id="{{ $id }}" class="ss-native" name="{{ $name }}" data-import-original="{{ $value }}">
                    <option value="">{{ $module === 'receipts' ? 'Pilih '.$label : 'Gunakan metode bawaan' }}</option>
                    @foreach($choices as $key => $text)
                        <option value="{{ $key }}" @selected($value === $key)>{{ $text }}</option>
                    @endforeach
                </select>
            @elseif($type === 'textarea')
                <textarea id="{{ $id }}" name="{{ $name }}" rows="4" maxlength="{{ $module === 'receipts' ? 1000 : 500 }}" data-import-original="{{ $value }}">{{ $value }}</textarea>
            @else
                <input id="{{ $id }}" type="{{ $type }}" name="{{ $name }}" value="{{ $value }}" data-import-original="{{ $value }}"
                    @if($type === 'number') step="0.01" inputmode="decimal" @endif
                    @if(in_array($field, ['reference_no', 'hd', 'rs'], true)) maxlength="100"
                    @elseif(in_array($field, ['expense_no', 'transaction_no'], true)) maxlength="50"
                    @elseif($field === 'doctor_name') maxlength="150" @endif>
            @endif
        </div>
    @endforeach
</div>
