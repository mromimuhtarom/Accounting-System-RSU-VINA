@extends('layouts.app')
@section('content')
<div class="page-head"><div><h1 class="page-title">Smart Excel Import — {{ $module === 'receipts' ? 'Pemasukan' : ($module === 'referrals' ? 'Pengeluaran Referral' : 'Pengeluaran') }}</h1><p class="page-sub">Upload Excel → Auto Mapping → Preview & Validation → Confirm Import → Result</p>@if($module === 'referrals')<p>Gunakan ID, kode, atau nama penerima yang tersedia di Master Penerima. Nama baru atau ambigu harus diperiksa di master terlebih dahulu.</p>@endif</div><a class="btn" href="{{ route($returnRoute) }}">Kembali</a></div>
@if($errors->any())<div class="rsv-note rsv-warning">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
@if(session('import_notice'))<div class="rsv-note rsv-warning" role="status">{{ session('import_notice') }}</div>@endif
@if($importBusy)<div class="rsv-note rsv-warning" role="status">Konfirmasi belum bisa dimulai. Coba lagi setelah proses impor lain selesai. Pratinjau dan draf yang sudah disimpan masih tersedia.</div>@endif
@if($result)
<div class="card"><h3>Hasil Import</h3><p>Berhasil: <strong>{{ $result['success'] }}</strong> · Gagal validasi: <strong>{{ $result['failed'] }}</strong> · Dilewati / duplikat: <strong>{{ $result['skipped'] }}</strong></p><a class="btn" href="{{ url()->current() }}">Import file lain</a></div>
@else
<div class="card">
    @if($draftToken && !$token)
        <div class="actions"><a class="btn primary" href="{{ request()->url() }}?resume=1">Lanjutkan Draf Impor</a></div>
    @endif
    <form method="POST" action="{{ request()->url() }}" enctype="multipart/form-data">
        @csrf
        <input type="hidden" name="action" value="upload">
        <div class="form-grid">
            <div class="field"><label for="import-file">File Excel (.xlsx / .xls)</label><input id="import-file" type="file" name="file" accept=".xlsx,.xls" required></div>
            <div class="field"><label for="import-sheet">Nama worksheet (opsional)</label><input id="import-sheet" name="worksheet" maxlength="31" value="{{ old('worksheet') }}" placeholder="Contoh: September 2026"></div>
            <div class="field"><label for="import-header">Baris header format tabel (opsional)</label><input id="import-header" type="number" name="header_row" min="1" max="30"></div>
            @if($module === 'expenses')
                <div class="field"><label for="import-payment">Metode pembayaran untuk kolom kosong</label><select id="import-payment" name="default_payment"><option value="">Otomatis (Tunai)</option>@foreach(['TRANSFER' => 'Transfer', 'QRIS' => 'QRIS', 'CARD' => 'Kartu'] as $value => $label)<option value="{{ $value }}" @selected(old('default_payment') === $value)>{{ $label }}</option>@endforeach</select></div>
                <div class="field"><label for="import-bank">Kas/Bank untuk kolom kosong</label><select id="import-bank" name="default_bank"><option value="">Otomatis (Kas Utama)</option>@foreach($masters['cash_bank_account_id'] as $bank)<option value="{{ $bank->id }}" @selected((string) old('default_bank') === (string) $bank->id)>{{ $bank->name }}</option>@endforeach</select></div>
            @endif
        </div>
        <div class="actions"><button class="btn primary">Upload & Auto Mapping</button><a class="btn" href="{{ request()->url() }}?template=1">Unduh Template Excel</a>
        @if($module !== 'referrals')<a class="btn" href="{{ request()->url() }}?template=1&amp;flat=1">Template Format Tabel</a>@endif</div>
    </form>
    @if($module !== 'referrals')
        <p>Format bulanan membaca tanggal di atas tiap grup. Isi nama tab untuk impor satu worksheet. Jika melebihi 5.000 transaksi, impor per worksheet. Baris total dan saldo awal pemasukan dilewati.</p>
        <p>Baris dilewati sebagai duplikat jika {{ $module === 'expenses' ? 'tanggal, COA, keterangan, dan nominal' : 'tanggal, COA, dan keterangan' }} semuanya sama.</p>
    @endif
    <p>Ukuran maksimal 10 MB. Format tabel memakai worksheet pertama atau yang dipilih. Gunakan ID, kode, atau nama master dan isi nominal sebagai angka.
        @if($module === 'expenses') Draf tersedia selama 24 jam sejak terakhir disimpan. @else Sesi impor berlaku 30 menit. @endif
    </p>
</div>
@if($token)
@if($ignoredSheets)
    <div class="rsv-note">Worksheet tanpa grup tanggal yang dilewati: {{ implode(', ', $ignoredSheets) }}.</div>
@endif
@foreach($masters as $field => $records)
    <template id="import-master-{{ $field }}">
        <option value="">{{ $module === 'expenses' ? ($field === 'cash_bank_account_id' ? 'Gunakan Kas/Bank bawaan' : 'Pilih COA') : 'Dari Excel' }}</option>
        @foreach($records as $record)
            <option value="{{ $record->id }}">{{ $record->code }} — {{ $record->name }} (#{{ $record->id }})</option>
        @endforeach
    </template>
@endforeach
@if($module === 'receipts')
    <template id="import-master-service_type">
        <option value="">Pilih jenis pelayanan</option>
        @foreach(\App\Models\Receipt::SERVICE_TYPES as $value => $label)
            <option value="{{ $value }}">{{ $label }}</option>
        @endforeach
    </template>
@endif
@php
    $skippedRows = array_fill_keys($skipped, true);
    $masterById = $module === 'expenses' ? array_map(fn ($records) => $records->keyBy('id'), $masters) : [];
@endphp
<form method="POST">@csrf<input type="hidden" name="token" value="{{ $token }}">
@if($module === 'expenses')<input type="hidden" name="preview_from" value="{{ $previewPage }}">@endif
<div class="card"><h3>Mapping Kolom</h3><div class="form-grid">@foreach($headers as $column=>$header)<div class="field"><label>Kolom {{ $column + 1 }}: {{ $header ?: '(tanpa header)' }}</label><select name="mapping[{{ $column }}]" onchange="document.getElementById('confirm-import').disabled=true"><option value="">Lewati kolom</option>@foreach($fields as $field=>$label)<option value="{{ $field }}" @selected(($mapping[$column] ?? '') === $field)>{{ explode('|',$label)[0] }} ({{ $field }})</option>@endforeach</select></div>@endforeach</div><button class="btn" name="action" value="preview">Perbarui Preview & Validasi</button></div>
<div class="card" id="import-preview">
    <h3>Preview — {{ count($preview) }} baris</h3>
    <p>Warning perlu diperiksa. Error dan Duplicate tidak disimpan. Setelah koreksi, perbarui preview sebelum konfirmasi.</p>
    @if($module === 'receipts')
        <p>Pilih Jenis Pelayanan per baris jika nilainya kosong atau perlu dikoreksi.</p>
    @elseif($module === 'expenses')
        <p>Buka Edit Pengeluaran untuk koreksi per baris. Klik Simpan Draf &amp; Validasi atau pindah halaman untuk menyimpan koreksi ke server. Konfirmasi berlaku untuk seluruh halaman.</p>
        <div class="actions"><button class="btn" name="action" value="preview" formaction="{{ request()->url() }}#import-preview">Simpan Draf &amp; Validasi</button></div>
    @endif
    <div class="table-wrap">
        <table data-sort-preview>
            <thead><tr><th>Lewati</th><th>Baris Excel</th><th>Data Asli</th><th>Hasil Mapping</th><th>Status / Keterangan</th><th>Koreksi Data</th></tr></thead>
            <tbody>
                @foreach($visiblePreview as $i => $row)
                    <tr>
                        <td><input type="checkbox" name="skip[]" value="{{ $i }}" @checked(isset($skippedRows[$i]))></td>
                        <td>{{ $sources[$i] ?? ($i + 1) }}</td>
                        <td>@foreach($row['raw'] as $column => $value)<div><strong>{{ $headers[$column] ?? $column }}:</strong> {{ $value }}</div>@endforeach</td>
                        <td>@foreach($row['data'] as $field => $value)<div>{{ $field }}: {{ $value }}</div>@endforeach</td>
                        <td><strong>{{ $row['status'] }}</strong>@foreach($row['messages'] as $message)<div>{{ $message }}</div>@endforeach</td>
                        <td>
                            @if($module === 'expenses')
                                <button type="button" class="btn" data-expense-edit="{{ $i }}" data-expense-source="{{ $sources[$i] ?? ($i + 1) }}"
                                    aria-haspopup="dialog" aria-controls="expense-import-editor">Edit Pengeluaran</button>
                            @else
                            @if($row['canChooseServiceType'])
                                <div class="field">
                                    <label for="import-service-{{ $i }}">Jenis Pelayanan</label>
                                    <select id="import-service-{{ $i }}" class="ss-native" data-import-master="service_type"
                                        name="overrides[{{ $i }}][service_type]" onchange="document.getElementById('confirm-import').disabled=true">
                                        <option value="">Pilih jenis pelayanan</option>
                                        @if($selected = ($overrides[$i]['service_type'] ?? null))
                                            <option value="{{ $selected }}" selected>{{ \App\Models\Receipt::SERVICE_TYPES[$selected] }}</option>
                                        @endif
                                    </select>
                                </div>
                            @endif
                            @foreach($masters as $field => $records)
                                <div class="field">
                                    <label>{{ explode('|', $fields[$field])[0] }}</label>
                                    <select class="ss-native" data-import-master="{{ $field }}" name="overrides[{{ $i }}][{{ $field }}]"
                                        onchange="document.getElementById('confirm-import').disabled=true">
                                        <option value="">Dari Excel</option>
                                        @if($selected = ($overrides[$i][$field] ?? null))
                                            <option value="{{ $selected }}" selected>{{ $records->firstWhere('id', $selected)?->name ?? $selected }}</option>
                                        @endif
                                    </select>
                                </div>
                            @endforeach
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    @if($lastPreviewPage > 1)
        <nav class="actions" aria-label="Halaman pratinjau">
            @if($previewPage > 1)
                <button class="btn" name="action" value="page" formaction="{{ request()->url() }}?preview_page={{ $previewPage - 1 }}#import-preview">Sebelumnya</button>
            @endif
            <span>Halaman {{ $previewPage }} dari {{ $lastPreviewPage }}</span>
            @if($previewPage < $lastPreviewPage)
                <button class="btn" name="action" value="page" formaction="{{ request()->url() }}?preview_page={{ $previewPage + 1 }}#import-preview">Berikutnya</button>
            @endif
        </nav>
    @endif
    <button id="confirm-import" class="btn primary" name="action" value="confirm">Konfirmasi Import Data Valid & Warning</button>
</div>
@if($module === 'expenses')
    <style>
        #expense-import-editor {
            box-sizing: border-box;
            width: min(860px, calc(100% - 2rem));
            max-width: none;
            max-height: calc(100% - 2rem);
            max-height: calc(100dvh - 2rem);
            margin: auto;
            padding: 0;
            overflow: hidden;
            border: 1px solid #cbded6;
            border-radius: 16px;
            background: #fff;
            color: #173932;
        }
        #expense-import-editor[open] { display: flex; flex-direction: column; }
        #expense-import-editor::backdrop { background: rgb(15 39 32 / 55%); }
        .import-expense-editor-header, .import-expense-editor-footer { padding: 16px clamp(16px, 4vw, 24px); }
        .import-expense-editor-header { border-bottom: 1px solid #dde8e5; }
        .import-expense-editor-header h2 { margin: 0 0 4px; font-size: 1.25rem; }
        .import-expense-editor-header p { margin: 0; color: #4b625c; }
        .import-expense-editor-body { overflow-y: auto; padding: 20px clamp(16px, 4vw, 24px); }
        .import-expense-editor-footer { display: flex; flex-wrap: wrap; gap: 8px; justify-content: flex-end; border-top: 1px solid #dde8e5; }
        .import-expense-fields { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px 20px; }
        .import-expense-fields .field { min-width: 0; }
        .import-expense-fields .field label { font-size: .875rem; }
        .import-expense-fields :is(input:not([type="hidden"]), select, textarea) { box-sizing: border-box; width: 100%; min-height: 44px; font-size: max(16px, 1rem); }
        .import-expense-fields .import-expense-description { grid-column: 1 / -1; }
        .import-expense-fields textarea { min-height: 112px; }
        @media (max-width: 600px) {
            .import-expense-fields { grid-template-columns: minmax(0, 1fr); }
        }
    </style>
    <dialog id="expense-import-editor" aria-labelledby="expense-import-editor-title" aria-describedby="expense-import-editor-source">
        <header class="import-expense-editor-header">
            <h2 id="expense-import-editor-title">Edit Pengeluaran</h2>
            <p id="expense-import-editor-source"></p>
        </header>
        <div class="import-expense-editor-body" data-expense-editor-body></div>
        <footer class="import-expense-editor-footer">
            <button class="btn" type="button" data-expense-editor-done>Selesai Edit</button>
            <button class="btn primary" name="action" value="preview" formaction="{{ request()->url() }}#import-preview">Simpan Draf &amp; Validasi</button>
        </footer>
    </dialog>
    <div data-expense-editor-storage hidden></div>
    @foreach($visiblePreview as $i => $row)
        <template id="expense-edit-template-{{ $i }}">
            @include('accounting.imports.expense-row-fields')
        </template>
    @endforeach
@endif
</form>
@endif
@endif

<script>
document.addEventListener('DOMContentLoaded', function () {
    const token = document.querySelector('input[name="token"]');
    if (!token) return;
    const expenseEditor = document.getElementById('expense-import-editor');
    if (expenseEditor) {
        const body = expenseEditor.querySelector('[data-expense-editor-body]');
        const storage = token.form.querySelector('[data-expense-editor-storage]');
        const source = document.getElementById('expense-import-editor-source');
        const validEditor = () => Array.from(body.querySelectorAll('[data-import-original]')).every(field => field.reportValidity());

        token.form.addEventListener('click', function (event) {
            const button = event.target.closest('[data-expense-edit]');
            if (!button) return;
            const row = button.dataset.expenseEdit;
            const panel = document.getElementById('expense-edit-fields-' + row)
                ?? document.getElementById('expense-edit-template-' + row).content.firstElementChild.cloneNode(true);
            if (body.firstElementChild && body.firstElementChild !== panel) storage.append(body.firstElementChild);
            body.append(panel);
            source.textContent = 'Baris Excel ' + button.dataset.expenseSource;
            expenseEditor.showModal();
            body.scrollTop = 0;
        });
        expenseEditor.querySelector('[data-expense-editor-done]').addEventListener('click', () => {
            if (validEditor()) expenseEditor.close();
        });
        expenseEditor.addEventListener('cancel', (event) => {
            if (!validEditor()) event.preventDefault();
        });
    }
    function loadMasterOptions(event) {
        const select = event.target;
        const field = select.dataset.importMaster;
        if (!field) return;
        const value = select.value;
        select.replaceChildren(document.getElementById('import-master-' + field).content.cloneNode(true));
        select.value = value;
        delete select.dataset.importMaster;
    }
    token.form.addEventListener('focusin', loadMasterOptions);
    token.form.addEventListener('pointerdown', loadMasterOptions);
    token.form.addEventListener('input', function (event) {
        if (event.target.hasAttribute('data-import-original')) document.getElementById('confirm-import').disabled = true;
    });
    let confirming = false;
    token.form.addEventListener('submit', function (event) {
        if (confirming) {
            event.preventDefault();
            return;
        }
        confirming = event.submitter?.value === 'confirm';
        if (confirming) event.submitter.textContent = 'Memproses impor…';
        const overrides = {}, skip = [];
        this.querySelectorAll('[name^="overrides["]:not([type="hidden"]), [data-money-field^="overrides["]').forEach(function (input) {
            const name = input.dataset.moneyField || input.name;
            const parts = name.match(/^overrides\[(\d+)\]\[([^\]]+)\]$/);
            const value = input.dataset.moneyField ? window.RsuveMoney.toCanonical(input.value) : input.value;
            const original = input.dataset.importOriginal;
            if (parts && (original === undefined ? value !== '' : value !== original)) {
                overrides[parts[1]] = overrides[parts[1]] || {};
                overrides[parts[1]][parts[2]] = value;
            }
            input.disabled = true;
        });
        this.querySelectorAll('input[name="skip[]"]').forEach(function (input) {
            if (input.checked) skip.push(input.value);
            input.disabled = true;
        });
        for (const [name, value] of Object.entries({overrides_json: overrides, skip_json: skip})) {
            const input = document.createElement('input');
            input.type = 'hidden'; input.name = name; input.value = JSON.stringify(value);
            this.appendChild(input);
        }
    });
});
</script>

@endsection
