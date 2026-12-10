@extends('layouts.app')

@section('content')
<div class="card">
    <h2>Laporan Pengeluaran</h2>
    @include('reports.partials_date_filter', ['excelUrl' => route('reports.expense.excel'), 'showSearch' => true])
    <h3>Total Rp {{ number_format($total, 0, ',', '.') }}</h3>
</div>
<div class="card">
    <div class="table-wrap">
        <table data-sort-source="report-expense">
            <thead><tr><th data-sort-key="date">Tanggal</th><th data-sort-key="number">No</th><th data-sort-key="account">COA Pengeluaran</th><th data-sort-key="report_group">Grup Laporan</th><th data-sort-key="description">Keterangan</th><th data-sort-key="amount">Nominal</th></tr></thead>
            <tbody>
            @forelse($rows as $row)
                @php($group = $row->account?->financialGroup)
                <tr>
                    <td>{{ $row->expense_date->format('d-m-Y') }}</td>
                    <td>{{ $row->expense_no }}</td>
                    <td>{{ $row->account?->code }} {{ $row->account?->name }}</td>
                    <td>{{ $group?->type === 'EXPENSE' && $group->is_active ? $group->name : 'Pengeluaran tanpa grup laporan' }}</td>
                    <td>{{ $row->description }}</td>
                    <td class="money">Rp {{ number_format($row->amount, 0, ',', '.') }}</td>
                </tr>
            @empty
                <tr><td colspan="6" class="muted">Belum ada data pengeluaran.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    {{ $rows->links() }}
</div>
@endsection
