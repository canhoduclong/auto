<details class="border rounded p-3 mb-3" @if($voucherRegister['reviewTotal'] || $errors->hasAny(['review', 'review_dates', 'review_amount', 'review_type', 'review_note'])) open @endif>
    <summary class="fw-semibold">Công nợ cần xác định · {{ $currency($voucherRegister['reviewTotal']) }}</summary>
    <p class="small my-2">
        Số cần thu ngoài khoản đang khoanh <strong>{{ $currency(max(0, $voucherRegister['totalReceivable'] - $voucherRegister['heldAmount'])) }}</strong>.
        Bấm Khoanh nợ ở ngày đã đủ để đưa toàn bộ số phải thu của ngày đó vào danh sách. Với ngày còn nợ, có thể chọn ngày và nhập số tiền cần khoanh.
    </p>
    @foreach(['review', 'review_dates', 'review_amount', 'review_type', 'review_note'] as $field)
        @error($field)<p class="text-danger small mb-1" role="alert">{{ $message }}</p>@enderror
    @endforeach
    <form method="POST" id="voucher-debt-review" action="{{ route('customer-debt.vouchers.debt-review') }}" class="row g-2 align-items-end">
        @csrf
        @foreach($identity as $field => $value)
            <input type="hidden" name="{{ $field }}" value="{{ $value }}">
        @endforeach
        <input type="hidden" name="revision" value="{{ $voucherRegister['revision'] }}">
        <label class="col-md-3">
            <span class="form-label">Số tiền cần xác định (đ)</span>
            <input type="number" class="form-control" name="review_amount" min="1" step="1" value="{{ old('review_amount') }}" required>
        </label>
        <label class="col-md-3">
            <span class="form-label">Hướng xử lý</span>
            <select class="form-select" name="review_type">
                @foreach(\App\Services\CustomerDebtVouchers::REVIEW_TYPES as $key => $label)
                    <option value="{{ $key }}" @selected(old('review_type') === $key)>{{ $label }}</option>
                @endforeach
            </select>
        </label>
        <label class="col-md-4">
            <span class="form-label">Lý do đối chiếu</span>
            <input class="form-control" name="review_note" maxlength="1000" value="{{ old('review_note') }}" required>
        </label>
        <div class="col-md-2"><button class="btn btn-outline-primary">Lưu khoanh nợ</button></div>
    </form>
    @if($voucherRegister['debtReviews'])
        <div class="table-responsive mt-3">
            <table class="table table-sm align-middle mb-0">
                <thead><tr><th>Ngày mua / số tiền áp dụng</th><th>Số tiền khoanh</th><th>Hướng xử lý</th><th>Lý do</th><th>Thao tác</th></tr></thead>
                <tbody>
                    @foreach(array_reverse($voucherRegister['debtReviews'], true) as $id => $review)
                        <tr>
                            <td>
                                @foreach($review['days'] as $date => $amount)
                                    <div>{{ \Carbon\Carbon::parse($date)->format('d/m/Y') }} · {{ $currency($amount) }}</div>
                                @endforeach
                            </td>
                            <td class="text-nowrap">{{ $currency($review['amount']) }}</td>
                            <td>{{ \App\Services\CustomerDebtVouchers::REVIEW_TYPES[$review['type']] }}</td>
                            <td>{{ $review['note'] }}</td>
                            <td>
                                @if(isset($review['released_at']))
                                    <span class="text-muted">Đã bỏ khoanh</span>
                                @else
                                    <form method="POST" action="{{ route('customer-debt.vouchers.debt-review') }}" onsubmit="return confirm('Bỏ khoanh khoản này để các ngày còn nợ có thể được đưa lại vào phiếu thu?')">
                                        @csrf
                                        @foreach($identity as $field => $value)
                                            <input type="hidden" name="{{ $field }}" value="{{ $value }}">
                                        @endforeach
                                        <input type="hidden" name="revision" value="{{ $voucherRegister['revision'] }}">
                                        <input type="hidden" name="review_id" value="{{ $id }}">
                                        <button class="btn btn-sm btn-outline-secondary">Bỏ khoanh</button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</details>
