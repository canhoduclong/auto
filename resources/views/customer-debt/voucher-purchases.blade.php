<section class="border rounded h-100" id="debt-voucher-purchases" aria-labelledby="debt-voucher-purchases-title">
    <header class="p-3 d-flex flex-wrap align-items-center justify-content-between gap-2">
        <h4 class="h6 mb-0" id="debt-voucher-purchases-title">Mua hàng</h4>
        <div class="d-flex flex-wrap gap-2 align-items-center">
            <span class="small text-muted">{{ $purchases->total() }} ngày</span>
            <select class="form-select form-select-sm w-auto" aria-label="Số ngày mua hàng mỗi trang" data-voucher-purchase-size>
                @foreach([20, 50, 100] as $size)
                    <option value="{{ request()->fullUrlWithQuery(['voucher_purchases_size' => $size, 'voucher_purchases_page' => 1]) }}#debt-voucher-purchases" @selected($purchases->perPage() === $size)>{{ $size }} ngày/trang</option>
                @endforeach
            </select>
        </div>
    </header>
    @php($totals = $voucherRegister['purchaseTotals'])
    <div class="border-top px-3 py-2 small">
        @if($voucherRegister['purchaseLoadedAt'])
            <div class="text-muted mb-1">Dữ liệu nguồn đã tải lúc {{ \Carbon\Carbon::parse($voucherRegister['purchaseLoadedAt'])->format('H:i d/m/Y') }}</div>
        @endif
        @if($voucherRegister['purchaseSources']->count() > 1)
            <div class="alert alert-warning py-2 mb-2">
                <strong>Phiếu tính gộp các nguồn đã liên kết.</strong> Kiểm tra trước khi gửi khách.
                @foreach($voucherRegister['purchaseSources'] as $source)
                    <div>{{ $source['code'] }} · {{ $source['name'] }} · {{ $source['balance'] < 0 ? 'Dư có' : 'Phải thu' }} {{ $currency(abs($source['balance'])) }}</div>
                @endforeach
            </div>
        @endif
        <div class="d-flex flex-wrap gap-3">
            <span>Phải thu <strong>{{ $currency($totals['due']) }}</strong></span>
            <span>Thanh toán <strong>{{ $currency($totals['payments'] + $voucherRegister['reviewTotal'] + $voucherRegister['discountTotal']) }}</strong></span>
            <span>Đã phân bổ <strong>{{ $currency($totals['allocated']) }}</strong></span>
            <span>Còn phải thu <strong>{{ $currency($totals['remaining']) }}</strong></span>
        </div>
        <div class="text-muted mt-1">Thanh toán = Thanh toán ghi nhận {{ $currency($totals['payments']) }} + Công nợ cần xác định {{ $currency($voucherRegister['reviewTotal']) }} + Chiết khấu khác {{ $currency($voucherRegister['discountTotal']) }}</div>
    </div>
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0">
            <thead class="table-light"><tr>
                <th scope="col">Ngày mua</th>
                <th scope="col" class="text-end">Tiền hàng</th>
                <th scope="col" class="text-end">Phải thu</th>
                <th scope="col" class="text-end">Đã phân bổ</th>
                <th scope="col" class="text-end">Còn phải thu</th>
                <th scope="col">Chọn</th>
            </tr></thead>
            <tbody>
            @forelse($purchases as $day)
                @php($label = \Carbon\Carbon::parse($day['date'])->format('d/m/Y'))
                <tr>
                    <td class="text-nowrap">{{ $label }}<div class="small text-muted">{{ $day['count'] }} dòng mua</div></td>
                    <td class="text-end text-nowrap">{{ $currency($day['sales']) }}</td>
                    <td class="text-end text-nowrap">{{ $currency($day['due']) }}</td>
                    <td class="text-end text-nowrap">
                        {{ $currency($day['paid'] + $day['held']) }}
                        @if($day['sale_offset'] !== 0)
                            <div class="small text-muted">{{ $day['sale_offset'] > 0 ? 'Bù trừ từ dòng âm' : 'Đã dùng để bù trừ' }} {{ $currency(abs($day['sale_offset'])) }}</div>
                        @endif
                        @if($day['held'] > $day['discount'])
                            <div class="small text-warning">Từ công nợ cần xác định {{ $currency($day['held'] - $day['discount']) }}</div>
                        @endif
                        @if($day['discount'] > 0)
                            <div class="small text-muted">Chiết khấu khác {{ $currency($day['discount']) }}</div>
                        @endif
                    </td>
                    <td class="text-end text-nowrap {{ $day['remaining'] > 0 ? 'text-danger' : '' }}">{{ $currency($day['remaining']) }}</td>
                    <td class="text-nowrap">
                        @if($day['previous_voucher'])
                            <div class="small text-muted">Phiếu {{ $day['previous_voucher']['number'] }}</div>
                        @endif
                        @if($day['selectable'] && $selectPurchases)
                            <button type="button" class="btn btn-sm btn-outline-primary"
                                data-voucher-date="{{ $day['date'] }}" data-amount="{{ $day['remaining'] }}"
                                aria-label="Thêm ngày {{ $label }} vào phiếu" aria-pressed="false">Thêm</button>
                        @elseif(!$day['selectable'])
                            <span class="small text-muted">{{ $day['due'] < 0 ? 'Giảm trừ' : ($day['held'] > $day['discount'] ? 'Tạm ngưng thu' : 'Đã đủ') }}</span>
                            @if($day['can_review_paid'])
                                <form method="POST" action="{{ route('customer-debt.vouchers.debt-review') }}" class="d-inline">
                                    @csrf
                                    @foreach($identity as $field => $value)
                                        <input type="hidden" name="{{ $field }}" value="{{ $value }}">
                                    @endforeach
                                    <input type="hidden" name="revision" value="{{ $voucherRegister['revision'] }}">
                                    <button class="btn btn-sm btn-outline-warning" name="review_date" value="{{ $day['date'] }}">Khoanh nợ</button>
                                </form>
                            @endif
                            @if(!$editing && !$day['covered'] && $day['paid'] > 0)
                                <button type="button" class="btn btn-sm btn-link" data-voucher-transfer="{{ $day['date'] }}" data-paid="{{ $day['paid'] }}">Hoán đổi</button>
                            @endif
                        @endif
                        @if($day['selectable'])
                            <button type="button" class="btn btn-sm btn-outline-warning"
                                data-voucher-hold="{{ $day['date'] }}" data-remaining="{{ $day['remaining'] }}"
                                aria-label="Khoanh nợ ngày {{ $label }}">Khoanh nợ</button>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="6" class="text-muted">Chưa có giao dịch mua hàng.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    @if($purchases->hasPages())
        <div class="p-3" data-voucher-purchase-pagination>{{ $purchases->links() }}</div>
    @endif
</section>
