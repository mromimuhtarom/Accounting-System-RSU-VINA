@extends('layouts.app')

@section('content')
<div class="page-head">
    <a class="btn" href="{{ \App\Support\ListNavigation::action('accounting.excel-import', ['module'=>'receipts']) }}">Import Excel</a>
    <div>
        <h1 class="page-title">Pemasukan</h1>
        <p class="page-sub">Kode pemasukan menggunakan Chart of Accounts yang sama dengan Pengeluaran.</p>
    </div>
    <a class="btn primary" href="{{ \App\Support\ListNavigation::action('accounting.receipts.create') }}">＋ Input Pemasukan</a>
    <a class="btn" href="{{ route('excel.receipts', request()->only(['date_from', 'date_to', 'account_id', 'search'])) }}">Export Excel Bulanan</a>
</div>

<div class="card">
    <form class="form-grid" method="GET" action="{{ route('accounting.receipts.index') }}">
        <div class="field">
            <label>Dari Tanggal</label>
            <input type="date" name="date_from" value="{{ request('date_from') }}">
        </div>

        <div class="field">
            <label>Sampai Tanggal</label>
            <input type="date" name="date_to" value="{{ request('date_to') }}">
        </div>

        <div class="field">
            <label>Kode / COA</label>
            <select name="account_id" class="js-select2" data-placeholder="Cari kode COA...">
                <option value="">Semua Kode</option>
                @foreach($accounts as $account)
                    <option value="{{ $account->id }}" @selected((string) request('account_id') === (string) $account->id)>
                        {{ $account->code }} - {{ $account->name }}
                    </option>
                @endforeach
            </select>
        </div>

        <div class="field">
            <label>Cari</label>
            <input name="search" value="{{ request('search') }}" placeholder="No transaksi, kode COA, keterangan, dokter">
        </div>

        <div style="align-self:end;display:flex;gap:8px">
            <button class="btn" type="submit">Filter</button>
            <a class="btn" href="{{ route('accounting.receipts.index') }}">Reset</a>
        </div>
    </form>
</div>

<div class="card">
    <div class="table-wrap">
        <table class="transaction-table" data-sort-source="receipts">
            <thead>
                <tr>
                    <th data-sort-key="date">Tanggal</th>
                    <th data-sort-key="account">Kode</th>
                    <th data-sort-key="description">Keterangan</th>
                    <th data-sort-key="doctor">Nama Dokter</th>
                    <th data-sort-key="hd">HD</th>
                    <th data-sort-key="rs">RS</th>
                    <th data-sort-key="operator">Input Oleh</th>
                    <th data-sort-key="amount">Jumlah</th>
                    <th>Aksi</th>
                </tr>
            </thead>
            <tbody>
            @forelse($receipts as $r)
                <tr>
                    <td>{{ $r->transaction_date->format('d-m-Y') }}</td>
                    <td>
                        <strong>{{ $r->account?->code ?? $r->income_code ?? '-' }}</strong>
                        @if($r->account)<div class="muted">{{ $r->account->name }}</div>@endif
                    </td>
                    <td>
                        {{ $r->notes ?: ($r->patient_name ?: $r->transaction_no) }}
                        <div class="muted">{{ $r->transaction_no }}</div>
                    </td>
                    <td>{{ $r->doctor_name ?: '-' }}</td>
                    <td>{{ $r->hd ?: '-' }}</td>
                    <td>{{ $r->rs ?: '-' }}</td>
                    <td>{{ $r->cashier?->name }}</td>
                    <td class="money">Rp {{ number_format($r->amount, 0, ',', '.') }}</td>
                    <td>
                        <div class="actions">
                            <a class="btn" href="{{ \App\Support\ListNavigation::action('accounting.receipts.edit', $r) }}">{{ $r->financialFieldsLocked() ? 'Edit Nama Dokter' : 'Edit' }}</a>
                            @if(!$r->referral_expense_exists && !$r->bpjs_claim_payments_exists)
                                <form method="POST" action="{{ \App\Support\ListNavigation::action('accounting.receipts.destroy', $r) }}"
                                    data-confirm-delete="{{ $r->journal_exists ? 'Hapus pemasukan ini beserta jurnalnya?' : 'Hapus pemasukan ini?' }}"
                                    onsubmit="return confirm(this.dataset.confirmDelete)">
                                    @csrf
                                    @method('DELETE')
                                    <button class="btn danger" type="submit">Hapus</button>
                                </form>
                            @endif

                            @if($r->financialFieldsLocked())
                                <span class="badge">{{ $r->journal_exists ? 'Sudah dijurnal' : 'Terkait pelunasan BPJS' }}</span>
                            @elseif($r->service_unit_id && ($r->cash_bank_account_id || $r->guarantor_id))
                                <form method="POST" action="{{ route('accounting.receipts.journal', $r) }}">
                                    @csrf
                                    <button class="btn" type="submit">Buat Jurnal</button>
                                </form>
                            @else
                                <span class="muted">Jurnal manual</span>
                            @endif
                        </div>
                    </td>
                </tr>
            @empty
                <tr><td colspan="9" class="muted">Belum ada pemasukan.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    <div class="pagination">{{ $receipts->links() }}</div>
</div>
@endsection
