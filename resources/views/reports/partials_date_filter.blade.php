<form class="form-grid" method="GET">
    @if($showSearch ?? false)
        <div class="field"><label for="report-search">Cari pengeluaran</label><input id="report-search" type="search" name="q" value="{{ request('q') }}" placeholder="Nomor, keterangan, atau referensi"></div>
    @endif
    @if($showIncomeSearch ?? false)
        <div class="field"><label for="income-search">Cari pemasukan</label><input id="income-search" type="search" name="search" value="{{ request('search') }}" placeholder="Nomor, keterangan, dokter, atau akun"></div>
    @endif
    <div class="field"><label>Dari</label><input type="date" name="date_from" value="{{ request('date_from') }}"></div>
    <div class="field"><label>Sampai</label><input type="date" name="date_to" value="{{ request('date_to') }}"></div>
    <div>
        <button class="btn">Filter</button>
        @isset($excelUrl)
            <button class="btn" type="submit" formaction="{{ $excelUrl }}">Export Excel</button>
        @endisset
    </div>
</form>
