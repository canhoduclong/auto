<details class="border rounded p-3 mb-3" @if($voucherRegister['discountTotal'] || old('other_discount')) open @endif>
    <summary class="fw-semibold">Chiết khấu khác · {{ $currency($voucherRegister['discountTotal']) }}</summary>
    <p class="small text-muted my-2">Chiết khấu áp vào các ngày mua còn phải thu, từ cũ đến mới.</p>
    @if(old('other_discount'))
        @foreach(['review', 'review_amount', 'review_note'] as $field)
            @error($field)<p class="small text-danger" role="alert">{{ $message }}</p>@enderror
        @endforeach
    @endif
    <form method="POST" action="{{ route('customer-debt.vouchers.debt-review') }}" class="row g-2 align-items-end">
        @csrf
        @foreach($identity as $field => $value)
            <input type="hidden" name="{{ $field }}" value="{{ $value }}">
        @endforeach
        <input type="hidden" name="revision" value="{{ $voucherRegister['revision'] }}">
        <input type="hidden" name="other_discount" value="1">
        <label class="col-md-3">
            <span class="form-label">Số tiền chiết khấu (đ)</span>
            <input type="number" class="form-control" name="review_amount" min="1" step="1" value="{{ old('other_discount') ? old('review_amount') : '' }}" required>
        </label>
        <label class="col-md-6">
            <span class="form-label">Lý do</span>
            <input class="form-control" name="review_note" maxlength="1000" value="{{ old('other_discount') ? old('review_note') : '' }}" required>
        </label>
        <div class="col-md-3"><button class="btn btn-outline-primary">Lưu chiết khấu</button></div>
    </form>
    @if($voucherRegister['otherDiscounts'])
        <div class="table-responsive mt-3">
            <table class="table table-sm align-middle mb-0">
                <thead><tr><th>Ngày mua / số tiền áp dụng</th><th>Số tiền</th><th>Lý do</th><th>Thao tác</th></tr></thead>
                <tbody>
                    @foreach(array_reverse($voucherRegister['otherDiscounts'], true) as $id => $discount)
                        <tr>
                            <td>
                                @foreach($discount['days'] as $date => $amount)
                                    <div>{{ \Carbon\Carbon::parse($date)->format('d/m/Y') }} · {{ $currency($amount) }}</div>
                                @endforeach
                            </td>
                            <td class="text-nowrap">{{ $currency($discount['amount']) }}</td>
                            <td>{{ $discount['note'] }}</td>
                            <td>
                                <form method="POST" action="{{ route('customer-debt.vouchers.debt-review') }}" onsubmit="return confirm('Gỡ khoản chiết khấu này?')">
                                    @csrf
                                    @foreach($identity as $field => $value)
                                        <input type="hidden" name="{{ $field }}" value="{{ $value }}">
                                    @endforeach
                                    <input type="hidden" name="revision" value="{{ $voucherRegister['revision'] }}">
                                    <input type="hidden" name="other_discount" value="1">
                                    <input type="hidden" name="review_id" value="{{ $id }}">
                                    <button class="btn btn-sm btn-outline-secondary">Gỡ chiết khấu</button>
                                </form>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</details>
