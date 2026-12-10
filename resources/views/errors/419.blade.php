@extends('errors::minimal')

@section('title', 'Sesi halaman berakhir')
@section('code', '419')

@section('message')
    <p>Sesi halaman berakhir.</p>
    @if(request()->routeIs('cashier.excel-import', 'accounting.excel-import') && request()->route('module') === 'expenses')
        <p>Draf terakhir yang berhasil disimpan bisa dibuka kembali dengan akun yang sama.</p>
        <p><a class="underline" href="{{ request()->url() }}?resume=1">Lanjutkan Draf Impor</a></p>
    @else
        <p><a class="underline" href="{{ route('login') }}">Masuk kembali</a></p>
    @endif
@endsection
