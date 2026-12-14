@extends('layouts.app')

@section('content')
<div class="page-head">
    <div>
        <h1 class="page-title">Edit Nama Dokter</h1>
        <p class="page-sub">{{ $receipt->transaction_no }} ? {{ $receipt->transaction_date?->format('d-m-Y') }} ? {{ $receipt->notes ?: $receipt->patient_name }}</p>
    </div>
</div>

<div class="card">
    <form method="POST" action="{{ \App\Support\ListNavigation::action($routePrefix.'.update', $receipt) }}">
        @csrf
        @method('PUT')
        <div class="form-grid">
            <div class="field">
                <label for="receipt-doctor">Nama Dokter</label>
                @include('transactions.doctor-input', ['doctorInputValue' => old('doctor_name', $receipt->doctor_name)])
            </div>
        </div>
        <div class="actions">
            <button type="submit" class="btn primary">Simpan Nama Dokter</button>
            <a class="btn" href="{{ \App\Support\ListNavigation::url($routePrefix.'.index') }}">Kembali ke Penerimaan</a>
        </div>
    </form>
</div>
@endsection
