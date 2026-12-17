@php
    $identity = $selected['customer_id'] ? ['system_customer' => $selected['customer_id']] : ['customer' => $selected['key']];
    $money = fn ($amount) => number_format($amount, 0, ',', '.').' đ';
    $openingDebt = $repaymentPlan['opening'] ?? null;
    $remainingDebt = $repaymentSummary['remaining'];
    $collected = $repaymentSummary['collected'];
    $todayPaid = $repaymentSummary['today'];
    $asOf = $repaymentSummary['asOf'];
    $since = empty($repaymentPlan['start']) ? 'Toàn bộ lịch sử' : 'Từ '.\Carbon\Carbon::parse($repaymentPlan['start'])->format('d/m/Y');
    $balanceLabel = $remainingDebt === null ? 'Chưa chốt' : $money(max(0, $remainingDebt));
    $openingLabel = $openingDebt === null ? 'Chưa chốt' : $money($openingDebt);
    $message = implode("\n", [
        'Kính gửi anh/chị '.$selected['name'].',',
        'Em gửi thông tin công nợ cập nhật đến '.$asOf->format('H:i').' ngày '.$asOf->format('d/m/Y').'.',
        '',
        '1. Tổng công nợ phải thu theo sổ đối chiếu: '.$money($repaymentSummary['receivable']),
        '',
        '2. Nợ cũ theo phương án trả nợ',
        '• Số tiền đã chốt: '.$openingLabel,
        '• Thời gian tính: '.$since,
        '• Thanh toán nợ cũ hôm nay: '.$money($todayPaid),
        '• Tổng đã thanh toán (gồm hôm nay): '.$money($collected),
        '• Công nợ còn lại: '.$balanceLabel,
    ]);
    if ($remainingDebt < 0) {
        $message .= "\n• Đã trả vượt số chốt: ".$money(-$remainingDebt);
    }
    $message .= "\n\nMục 2 chỉ theo dõi các khoản trả nợ cũ đã xác nhận. Không cộng hai mục hoặc trừ khoản trả hôm nay thêm lần nữa."
        ."\nAnh/chị vui lòng kiểm tra và báo lại nếu có chênh lệch. Em cảm ơn anh/chị!";
@endphp
<section id="debt-repayment-plan" class="rp mb-3" aria-labelledby="debt-repayment-plan-title">
    <header class="rp-bar">
        <div>
            <h3 id="debt-repayment-plan-title">Theo dõi công nợ cũ</h3>
            <div class="rp-sub">{{ $since }} · Theo dõi riêng, không điều chỉnh số dư đối chiếu</div>
        </div>
        <div class="rp-actions">
            <button type="button" class="btn btn-sm btn-outline-secondary" id="rp-preview" aria-controls="rp-message" aria-expanded="false">Xem tin nhắn</button>
            <button type="button" class="btn btn-sm btn-primary" data-rp-copy>Copy công nợ gửi Zalo</button>
        </div>
    </header>
    <div class="rp-feedback" role="status" id="rp-status"></div>
    <div id="rp-message" class="debt-cycle-card" hidden>
        <label class="fw-semibold mb-2" for="rp-text">Tin nhắn Zalo · Dùng số liệu đã lưu</label>
        <textarea readonly id="rp-text" class="form-control" rows="14">{{ $message }}</textarea>
        <div class="rp-actions mt-2">
            <button type="button" class="btn btn-sm btn-primary" data-rp-copy>Sao chép tin nhắn</button>
            <button type="button" class="btn btn-sm btn-light" id="rp-close">Đóng</button>
        </div>
    </div>
    <div class="rp-totals">
        <div><span>Nợ cũ đã chốt</span><strong>{{ $openingLabel }}</strong></div>
        <div><span>Thanh toán hôm nay</span><strong>{{ $money($todayPaid) }}</strong></div>
        <div><span>Đã thanh toán lũy kế</span><strong>{{ $money($collected) }}</strong></div>
        <div><span>Công nợ còn lại</span><strong>{{ $balanceLabel }}</strong>
            @if($remainingDebt < 0)<small>Thu vượt {{ $money(-$remainingDebt) }}</small>@endif
        </div>
    </div>
    @if(empty($selected['customer_id']))
        <div class="alert alert-warning py-2">
            Ghép khách Google Sheet với khách hệ thống để áp dụng mức thu trên phiếu giao hàng.
            @include('customer-debt.mapping-actions', ['source' => $selected, 'mappingToolbar' => true])
        </div>
    @endif
    <form method="POST" action="{{ route('customer-debt.repayment-plan.save') }}" class="debt-cycle-card rp-form">
        @csrf
        @foreach($identity as $field => $value)
            <input type="hidden" name="{{ $field }}" value="{{ $value }}">
        @endforeach
        <input type="hidden" name="revision" value="{{ $repaymentPlanRevision }}">
        <div class="rp-fields">
            <section>
                <h4>Cấu hình công nợ</h4>
                <div class="rp-inputs">
                    <label>Phương án trả nợ
                        <textarea class="form-control" name="repayment_note" rows="1" maxlength="4000" placeholder="Ví dụ: Trả theo từng đơn">{{ old('repayment_note', $repaymentPlan['note'] ?? '') }}</textarea>
                    </label>
                    <label>Mức thu mỗi đơn (đ)
                        <input class="form-control" type="text" inputmode="numeric" name="repayment_default" data-debt-money
                            pattern="[0-9]{1,3}(\.[0-9]{3}){0,4}|[0-9]{1,15}" value="{{ old('repayment_default', $repaymentPlan['amount'] ?? '') }}">
                    </label>
                </div>
                <div class="rp-sub">Áp dụng cho phiếu giao hàng chưa ghi nhận khoản thu riêng.</div>
            </section>
            <section>
                <h4>Chốt công nợ cũ</h4>
                <div class="rp-inputs">
                    <label>Số nợ đã chốt (đ)
                        <input class="form-control" type="text" inputmode="numeric" name="repayment_opening" data-debt-money
                            pattern="[0-9]{1,3}(\.[0-9]{3}){0,4}|[0-9]{1,15}" value="{{ old('repayment_opening', $openingDebt) }}" placeholder="Chưa chốt">
                    </label>
                    <label>Tính thanh toán từ ngày
                        <input class="form-control" type="date" name="repayment_start" value="{{ old('repayment_start', $repaymentPlan['start'] ?? '') }}">
                    </label>
                </div>
                <div class="rp-sub">Tính cả ngày đã chọn. Để trống ngày để tính toàn bộ lịch sử.</div>
            </section>
        </div>
        @foreach(['repayment_opening','repayment_start','repayment_default','repayment_note','revision'] as $field)
            @error($field)<div class="text-danger small">{{ $message }}</div>@enderror
        @endforeach
        <div class="rp-bar rp-save">
            <span class="rp-sub">Tổng phải thu theo sổ đối chiếu <b>{{ $money($repaymentSummary['receivable']) }}</b> · Không cộng thêm nợ cũ</span>
            <button class="btn btn-primary btn-sm">Lưu phương án</button>
        </div>
    </form>
    <div class="rp-columns" id="repayment-payments">
        <section class="debt-cycle-card">
            <div class="rp-bar mb-3">
                <h4>Danh sách thanh toán <span class="rp-count">{{ $repaymentPage->total() }}</span></h4>
                <label class="rp-actions">Số dòng / trang
                    <select id="rp-size" class="form-select form-select-sm w-auto">
                        @foreach($purchasePageSizes as $size)
                            <option value="{{ $size }}" @selected($repaymentPage->perPage() === $size)>{{ $size }}</option>
                        @endforeach
                    </select>
                </label>
            </div>
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead><tr><th>Ngày ghi nhận</th><th>Đơn hàng / Phiếu</th><th class="text-end">Đã thanh toán</th></tr></thead>
                    <tbody>
                        @forelse($repaymentPage as $row)
                            <tr>
                                <td>{{ \Carbon\Carbon::parse($row['repayment_paid_at'])->timezone($asOf->timezone)->format('d/m/Y H:i') }}</td>
                                <td>
                                    @if($row['type'] === 'order')
                                        {{ $row['number'] }}<small>Đơn hàng đã duyệt</small>
                                    @else
                                        <a href="{{ route('customer-debt.vouchers.print', ['voucher' => $row['id']] + $identity) }}">{{ $row['number'] }}</a>
                                        <small>{{ \App\Services\CustomerDebtVouchers::TYPES[$row['type']] }}</small>
                                    @endif
                                </td>
                                <td class="text-end">
                                    <b class="text-success">{{ $money($row['repayment_amount']) }}</b>
                                    @if(!$row['included'])
                                        <small>Trước ngày tính · không trừ</small>
                                    @elseif($row['remaining'] !== null)
                                        <small>{{ $row['remaining'] < 0 ? 'Thu vượt' : 'Còn lại' }} {{ $money(abs($row['remaining'])) }}</small>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="3" class="text-center py-4">Chưa có thanh toán được xác nhận.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if($repaymentPage->total())
                <div class="rp-bar mt-3">
                    <span class="rp-sub">{{ $repaymentPage->firstItem() }}–{{ $repaymentPage->lastItem() }} / {{ $repaymentPage->total() }} khoản</span>
                    @if($repaymentPage->hasPages())
                        <nav class="rp-actions" aria-label="Trang thanh toán">
                            @if($repaymentPage->previousPageUrl())
                                <a class="btn btn-sm btn-outline-secondary" href="{{ $repaymentPage->previousPageUrl() }}">Trang trước</a>
                            @endif
                            <span>Trang {{ $repaymentPage->currentPage() }} / {{ $repaymentPage->lastPage() }}</span>
                            @if($repaymentPage->nextPageUrl())
                                <a class="btn btn-sm btn-outline-secondary" href="{{ $repaymentPage->nextPageUrl() }}">Trang sau</a>
                            @endif
                        </nav>
                    @endif
                </div>
            @endif
        </section>
        <aside class="debt-cycle-card">
            <h4>Đơn chưa duyệt <span class="rp-count">{{ $pendingRepayments->count() }}</span></h4>
            <div class="rp-bar rp-pending"><span>Chưa trừ vào nợ cũ</span><b>{{ $money($pendingRepayments->sum('amount')) }}</b></div>
            @forelse($pendingRepayments as $pending)
                <div class="rp-bar rp-order">
                    <div>{{ $pending->code ?: '#'.$pending->order_id }}<small>{{ \App\Models\Order::statusOptions()[$pending->status] ?? $pending->status }}</small></div>
                    <b>{{ $money($pending->amount) }}</b>
                </div>
            @empty
                <p class="rp-sub text-center py-3">Không có đơn chờ duyệt.</p>
            @endforelse
        </aside>
    </div>
</section>
@push('scripts')
<script src="{{ asset('js/debt-money.js') }}?v={{ filemtime(public_path('js/debt-money.js')) }}"></script>
<script src="{{ asset('js/debt-repayment.js') }}?v={{ filemtime(public_path('js/debt-repayment.js')) }}"></script>
@endpush
