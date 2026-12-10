@extends('layouts.app')

@section('content')
<div class="card">
    <h2>Laporan Pemasukan</h2>
    @include('reports.partials_date_filter', ['excelUrl' => route('reports.income.excel'), 'showIncomeSearch' => true])
    <h3>Total: Rp {{ number_format($total, 0, ',', '.') }}</h3>
</div>

<div class="card">
    <div class="table-wrap">
        <table data-sort-source="report-income">
            <thead>
                <tr>
                    <th data-sort-key="date">Tanggal</th>
                    <th data-sort-key="number">No</th>
                    <th data-sort-key="account">Kode</th>
                    <th data-sort-key="report_group">Grup Laporan</th>
                    <th data-sort-key="description">Keterangan</th>
                    <th data-sort-key="doctor">N.Dokter</th>
                    <th data-sort-key="hd">HD</th>
                    <th data-sort-key="rs">RS</th>
                    <th data-sort-key="operator">Input Oleh</th>
                    <th data-sort-key="amount">Jumlah</th>
                </tr>
            </thead>
            <tbody>
            @forelse($rows as $r)
                <tr>
                    <td>{{ $r->transaction_date->format('d-m-Y') }}</td>
                    <td>{{ $r->transaction_no }}</td>
                    <td><strong>{{ $r->account?->code ?? $r->income_code ?? '-' }}</strong>@if($r->account)<div class="muted">{{ $r->account->name }}</div>@endif</td>
                    <td>{{ $incomeGroupNames->get(\App\Services\CoaReportGroups::receiptCode($r), 'Pemasukan tanpa grup laporan') }}</td>
                    <td>{{ $r->notes ?: ($r->patient_name ?: '-') }}</td>
                    <td>{{ $r->doctor_name ?: '-' }}</td>
                    <td>{{ $r->hd ?: '-' }}</td>
                    <td>{{ $r->rs ?: '-' }}</td>
                    <td>{{ $r->cashier?->name }}</td>
                    <td class="money">Rp {{ number_format($r->amount, 0, ',', '.') }}</td>
                </tr>
            @empty
                <tr><td colspan="10" class="muted">Belum ada data pemasukan.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    {{ $rows->links() }}
</div>
@endsection
