<details id="debt-voucher-review" class="border rounded p-3 mb-3" @if($voucherRegister['reviewTotal'] || $errors->hasAny(['review', 'review_dates', 'review_dates.0', 'review_amount', 'review_type', 'review_note'])) open @endif>
    <summary class="fw-semibold">Công nợ cần xác định · {{ $currency($voucherRegister['reviewTotal']) }}</summary>
    <p class="small my-2">
        Số còn phải thu theo các ngày mua <strong>{{ $currency($voucherRegister['purchaseTotals']['remaining']) }}</strong>.
        Bấm Khoanh nợ tại ngày mua để tạm ngưng thu khoản cần xác định.
    </p>
    @unless(old('other_discount'))
        @foreach(['review', 'review_dates', 'review_dates.0', 'review_amount', 'review_type', 'review_note'] as $field)
            @error($field)<p class="text-danger small mb-1" role="alert">{{ $message }}</p>@enderror
        @endforeach
    @endunless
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
                                <form method="POST" action="{{ route('customer-debt.vouchers.debt-review') }}" onsubmit="return confirm('Bỏ khoanh khoản này để các ngày còn nợ có thể được đưa lại vào phiếu thu?')">
                                    @csrf
                                    @foreach($identity as $field => $value)
                                        <input type="hidden" name="{{ $field }}" value="{{ $value }}">
                                    @endforeach
                                    <input type="hidden" name="revision" value="{{ $voucherRegister['revision'] }}">
                                    <input type="hidden" name="review_id" value="{{ $id }}">
                                    <button class="btn btn-sm btn-outline-secondary">Bỏ khoanh</button>
                                </form>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</details>
