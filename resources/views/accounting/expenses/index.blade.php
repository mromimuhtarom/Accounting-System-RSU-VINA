@extends('layouts.app')
@section('content')
<div class="card">
    <div class="actions">
        <a class="btn" href="{{ \App\Support\ListNavigation::action($isCashier ? 'cashier.excel-import' : 'accounting.excel-import', ['module'=>'expenses']) }}">Import Excel</a>
        <h2 style="flex:1">Pengeluaran Umum</h2>

        <a class="btn primary" href="{{ \App\Support\ListNavigation::action($routePrefix . '.create') }}">Tambah Pengeluaran</a>
        <a class="btn" href="{{ route('excel.expenses', request()->only(['date_from', 'date_to', 'q'])) }}">Export Excel Bulanan</a>
    </div>
</div>

<div class="card">
    <form class="form-grid" method="GET" action="{{ route($routePrefix . '.index') }}">
        <div class="field"><label>Cari No. Transaksi / Keterangan / COA</label><input name="q" value="{{request('q')}}" placeholder="Ketik untuk mencari pengeluaran..."></div><div class="field">
            <label>Dari Tanggal</label>
            <input type="date" name="date_from" value="{{ request('date_from') }}">
        </div>
        <div class="field">
            <label>Sampai Tanggal</label>
            <input type="date" name="date_to" value="{{ request('date_to') }}">
        </div>
        <div style="align-self:end;display:flex;gap:8px">
            <button class="btn" type="submit">Filter</button>
            <a class="btn" href="{{ route($routePrefix . '.index') }}">Reset</a>
        </div>
    </form>
</div>

<div class="card">
    <div class="table-wrap">
        <table data-sort-source="expenses">
            <thead>
                <tr>
                    <th data-sort-key="date">Tanggal</th>
                    <th data-sort-key="number">No</th>
                    <th data-sort-key="type">Jenis</th>
                    <th data-sort-key="account">COA Pengeluaran</th>
                    <th data-sort-key="description">Keterangan</th>
                    <th data-sort-key="bank">Kas/Bank</th>
                    <th data-sort-key="amount">Nominal</th>
                    <th data-sort-key="operator">Petugas Input</th>
                    <th>Aksi</th>
                </tr>
            </thead>
            <tbody>
            @forelse($expenses as $e)
                <tr>
                    <td>{{ $e->expense_date->format('d-m-Y') }}</td>
                    <td>{{ $e->expense_no }}</td>
                    <td>
                        @if($e->expense_type === 'REFERRAL')
                            <span class="badge">Referal</span>
                        @else
                            <span class="muted">Umum</span>
                        @endif
                    </td>
                    <td>{{ $e->account ? $e->account->code.' — '.$e->account->name : '—' }}</td>
                    <td>
                        {{ $e->description }}
                        @if($e->expense_type === 'REFERRAL')
                            <div class="muted">
                                Pasien: {{ $e->patient?->name }} · Sesi: {{ $e->receipt?->transaction_no }}
                            </div>
                        @endif
                    </td>
                    <td>{{ $e->cashBankAccount?->name }}</td>
                    <td class="money">Rp {{ number_format($e->amount, 0, ',', '.') }}</td>
                    <td>{{ $e->creator?->name ?? '-' }}</td>
                    <td>
                            <div class="actions">
                                @if($e->attachment_path && $e->expense_type === 'GENERAL' && auth()->user()->canManageTransaction($e->created_by))<a class="btn" href="{{ route($routePrefix.'.attachment', $e) }}" target="_blank" rel="noopener noreferrer">Lihat Bukti</a>@endif
                                @if($e->expense_type === 'REFERRAL')
                                    @if($e->journal_exists || $isCashier)
                                        <span class="muted">Dikelola melalui modul Referal</span>
                                    @else
                                        <a class="btn" href="{{ \App\Support\ListNavigation::action('accounting.referrals.edit', $e) }}">Edit</a>
                                        <form method="POST" action="{{ route('accounting.referrals.journal', $e) }}">
                                            @csrf
                                            <button class="btn" type="submit">Buat Jurnal</button>
                                        </form>
                                    @endif
                                @else
                                    @if(auth()->user()->canManageTransaction($e->created_by))
                                    <a class="btn" href="{{ \App\Support\ListNavigation::action($routePrefix . '.edit', $e) }}">Edit</a>
                                    <form method="POST" action="{{ \App\Support\ListNavigation::action($routePrefix . '.destroy', $e) }}" onsubmit="return confirm('Hapus pengeluaran ini? Jurnal terkait juga akan dihapus. Tindakan ini tidak dapat dibatalkan.')">
                                        @csrf
                                        @method('DELETE')
                                        <button class="btn danger" type="submit">Hapus</button>
                                    </form>

                                    @unless($isCashier)
                                        @unless($e->journal_exists)
                                        <form method="POST" action="{{ route('accounting.pengeluaran.journal', $e) }}">
                                            @csrf
                                            <button class="btn" type="submit">Buat Jurnal</button>
                                        </form>
                                        @endunless
                                    @endunless
                                    @if($e->journal_exists)
                                        <span class="badge">Sudah dijurnal</span>
                                    @endif
                                    @else
                                        <span class="muted">Hanya lihat — diinput oleh petugas lain</span>
                                    @endif
                                @endif
                            </div>
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="9" class="muted">Belum ada transaksi pengeluaran.</td>
                </tr>
            @endforelse
            </tbody>
        </table>
    </div>
    {{ $expenses->links() }}
</div>
@endsection
