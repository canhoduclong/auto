@php
    $collectionReceipt = $collectionReceipt ?? false;
    $paymentConfirmation = $paymentConfirmation ?? false;
    $linkedReceipt = $collectionReceipt || $paymentConfirmation;
    $receipt = $row['type'] === 'receipt';
    $purchaseAmounts = $receipt ? ($row['purchase_days'] ?? []) : $row['remaining_purchase_days'];
    $money = fn ($value) => number_format($value, 0, ',', '.').' đ';
    $printedAmount = $receipt && !$collectionReceipt ? $row['paid'] : $row['remaining'];
    $visibleAmount = fn ($amount) => (float) $amount !== 0.0;
    $issuedDate = \Carbon\Carbon::parse($row['created_at'])->timezone(config('app.display_timezone'))->format('d/m/Y');
    $purchaseDates = array_keys($row['purchase_days'] ?? []);
    $formatDate = fn ($date) => \Carbon\Carbon::parse($date)->format('d/m/Y');
    $summary = $receipt ? array_filter([
        ($collectionReceipt ? 'Tổng cộng' : 'Tổng phải thu') => $row['total'],
        'Thanh toán đã phân bổ' => $row['daily_allocated'],
        'Công nợ cần xác định / Chiết khấu khác' => $row['reviewed_amount'],
        'Số tiền Thu' => $collectionReceipt ? 0 : $row['remaining'],
    ], $visibleAmount) : ['Tổng tiền' => $printedAmount];
@endphp
    <article class="voucher voucher-record{{ $receipt ? ' voucher-receipt' : '' }}">
        @if($showBranding ?? true)
            <header class="voucher-brand"><strong>{{ $company }}</strong></header>
        @endif
        <div class="voucher-body">
            <h1>{{ $paymentConfirmation ? 'Xác nhận đã nhận tiền' : \App\Services\CustomerDebtVouchers::TYPES[$row['type']] }}</h1>
            <div class="voucher-record-meta">
                <span>
                    <strong>{{ $paymentConfirmation ? 'Tham chiếu phiếu thu' : 'Số phiếu' }}</strong> {{ $row['number'] }}
                    @if(!$paymentConfirmation && $purchaseDates)
                        (Từ: {{ $formatDate(min($purchaseDates)) }} - đến: {{ $formatDate(max($purchaseDates)) }})
                    @endif
                </span>
                @if($linkedReceipt)
                    <span><strong>Đề nghị thanh toán</strong> {{ $row['request_number'] }}</span>
                    @if($paymentConfirmation && !empty($row['payment_recorded_at']))
                        <span><strong>Ngày ghi nhận thu</strong> {{ \Carbon\Carbon::parse($row['payment_recorded_at'])->timezone(config('app.display_timezone'))->format('d/m/Y') }}</span>
                    @endif
                @endif
                @unless($paymentConfirmation)
                    <span><strong>Ngày lập</strong> {{ $issuedDate }}</span>
                    @if(!empty($row['cycle_due']))<span><strong>Hạn thanh toán</strong> {{ $formatDate($row['cycle_due']) }}</span>@endif
                @endunless
            </div>
            <h2><span>Khách hàng</span> {{ $selected['name'] }}</h2>
            @if($address || $phone)
                <dl class="voucher-record-contact">
                    @if($address)<div><dt>Địa chỉ</dt><dd>{{ $address }}</dd></div>@endif
                    @if($phone)<div><dt>Số điện thoại</dt><dd>{{ $phone }}</dd></div>@endif
                </dl>
            @endif
            @if(!$receipt && empty($row['amount_only']) && !($row['by_purchase_days'] ?? !empty($row['purchase_days'])))
                <p>Chốt công nợ đến {{ \Carbon\Carbon::parse($row['through'])->format('d/m/Y') }}</p>
            @endif
            @if(!$paymentConfirmation && ($summary || $visibleAmount($row['new_amount'])))
                <table class="voucher-record-table">
                    <thead><tr><th scope="col">Nội dung</th><th scope="col">Số tiền</th></tr></thead>
                    <tbody>
                        @forelse($purchaseAmounts as $date => $amount)
                            @if($visibleAmount($amount) || (!$receipt && !empty($discountsByDate[$date])))
                                <tr>
                                    <td>
                                        Mua hàng ngày {{ \Carbon\Carbon::parse($date)->format('d/m/Y') }}
                                        @include('customer-debt.voucher-discount-labels', ['date' => $date])
                                    </td>
                                    <td @class(['fw-discounted-amount' => !empty($discountsByDate[$date])])>{{ $money($amount) }}</td>
                                </tr>
                            @endif
                        @empty
                            @if($visibleAmount($row['new_amount']))
                                <tr><td>{{ empty($row['amount_only']) ? 'Công nợ đưa vào phiếu' : 'Thu công nợ' }}</td><td>{{ $money($receipt && empty($row['amount_only']) ? $row['new_amount'] : $printedAmount) }}</td></tr>
                            @endif
                        @endforelse
                    </tbody>
                    @if($summary)
                        <tfoot>
                            @foreach($summary as $label => $amount)
                                <tr><th scope="row">{{ $label }}</th><td>{{ $money($amount) }}</td></tr>
                            @endforeach
                        </tfoot>
                    @endif
                </table>
                @if($receipt && !$collectionReceipt && $visibleAmount($row['remaining']))
                    <p class="voucher-record-words"><strong>Bằng chữ</strong> {{ \App\Support\VietnameseMoneyWords::format($row['remaining']) }}</p>
                @endif
            @endif
            <div class="voucher-at-end">
                @if(!$receipt && isset($row['total_debt_at_issue'], $row['fixed_amount']))
                    <p><strong>Tổng công nợ tính đến ngày {{ $issuedDate }}:</strong> {{ $money($row['total_debt_at_issue']) }}</p>
                    <p><strong>Công nợ dự kiến còn lại sau khi thanh toán:</strong> {{ $money(max(0, $row['total_debt_at_issue'] - $row['fixed_amount'])) }}</p>
                @endif
                @if(!empty($row['repayment_amount']) && (!$paymentConfirmation || $row['paid'] >= $row['total']))
                    <p><strong>Thu công nợ:</strong> {{ $money($row['repayment_amount']) }}</p>
                @endif
                @if(!$receipt || $collectionReceipt || $visibleAmount($printedAmount))
                    <div class="voucher-total"><strong>{{ $collectionReceipt ? 'Số tiền cần thu' : ($paymentConfirmation ? 'Số tiền công ty đã nhận' : ($receipt ? 'Số tiền thực thu' : 'Số tiền đề nghị thanh toán')) }}</strong><b>{{ $money($printedAmount) }}</b></div>
                    <p class="voucher-record-words"><strong>Bằng chữ</strong> {{ \App\Support\VietnameseMoneyWords::format($printedAmount) }}</p>
                @endif
                @if($collectionReceipt)
                    <p>Số tiền thực nhận từ khách ................................................ đ</p>
                    <p>Ngày thu ........ / ........ / ............</p>
                @endif
                @if(!$collectionReceipt && $row['method'])<p>{{ ['cash' => 'Tiền mặt', 'transfer' => 'Chuyển khoản'][$row['method']] }}</p>@endif
                @if(!$collectionReceipt && $row['note'])<p>{{ $row['note'] }}</p>@endif
                <footer class="voucher-signatures">
                    @foreach(($receipt ? ['Người nộp tiền', $collectionReceipt ? 'Shipper thu tiền' : 'Người thu tiền', 'Người lập phiếu'] : ['Người lập phiếu', 'Phòng Tài chính - Kế toán']) as $signature)
                        <div><strong>{{ $signature }}</strong><span>{{ $signature === 'Người lập phiếu' && $creatorName ? $creatorName : '(Ký, ghi rõ họ tên)' }}</span></div>
                    @endforeach
                </footer>
            </div>
        </div>
    </article>
