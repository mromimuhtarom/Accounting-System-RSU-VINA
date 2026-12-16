<div class="field">
    <label for="receipt-guarantor">Sumber / Penjamin</label>
    <select id="receipt-guarantor" name="guarantor_id" class="js-select2" @required($isInsurance ?? false)>
        <option value="">{{ ($isInsurance ?? false) ? 'Pilih penjamin asuransi' : 'Tanpa penjamin' }}</option>
        @foreach($guarantors as $guarantor)
            <option value="{{ $guarantor->id }}" @selected((string) old('guarantor_id', $receipt->guarantor_id) === (string) $guarantor->id)>{{ $guarantor->name }}</option>
        @endforeach
    </select>
</div>
<div class="field">
    <label for="receipt-service-type">Jenis Pelayanan</label>
    <select id="receipt-service-type" name="service_type">
        <option value="">Tidak ditentukan</option>
        @foreach(\App\Models\Receipt::SERVICE_TYPES as $value => $label)
            <option value="{{ $value }}" @selected(old('service_type', $receipt->service_type) === $value)>{{ $label }}</option>
        @endforeach
    </select>
</div>
