@php
    $identity = $selected['customer_id'] ? ['system_customer' => $selected['customer_id']] : ['customer' => $selected['key']];
    $money = fn ($amount) => number_format($amount, 0, ',', '.').' đ';
    $openingDebt = $repaymentPlan['opening'] ?? null;
    $collected = $repaymentHistory->where('included', true)->sum('repayment_amount');
    $remainingDebt = $openingDebt === null ? null : $openingDebt - $collected;
@endphp
<section class="debt-cycle-card mb-3" id="debt-repayment-plan" aria-labelledby="debt-repayment-plan-title">
    <h3 class="h6" id="debt-repayment-plan-title">Phương án trả nợ</h3>
    <p class="small text-muted">Số nợ cũ đã chốt và lịch trả nợ được theo dõi riêng. Các khoản này không điều chỉnh số dư đối chiếu hoặc phân bổ vào hóa đơn.</p>
    @if(empty($selected['customer_id']))
        <div class="alert alert-warning py-2 d-flex flex-wrap align-items-center gap-2">
            <span>Phương án đang lưu theo nguồn Google Sheet. Ghép đúng khách hệ thống để số tiền xuất hiện trên phiếu giao hàng.</span>
            @include('customer-debt.mapping-actions', ['source' => $selected, 'mappingToolbar' => true])
        </div>
    @elseif(($repaymentPlan['amount'] ?? 0) > 0)
        <p class="small text-success">Phiếu giao hàng của {{ $selected['name'] }} áp dụng mức thu công nợ cũ {{ $money($repaymentPlan['amount']) }} cho đơn chưa ghi nhận khoản thu khi in.</p>
    @endif
    <form method="POST" action="{{ route('customer-debt.repayment-plan.save') }}" class="row g-3 mb-4">
        @csrf
        @foreach($identity as $field => $value)
            <input type="hidden" name="{{ $field }}" value="{{ $value }}">
        @endforeach
        <input type="hidden" name="revision" value="{{ $repaymentPlanRevision }}">
        <label class="col-md-8">
            <span class="form-label">Nội dung phương án trả nợ</span>
            <textarea class="form-control" name="repayment_note" rows="3" maxlength="4000">{{ old('repayment_note', $repaymentPlan['note'] ?? '') }}</textarea>
        </label>
        <label class="col-md-4">
            <span class="form-label">Thu nợ cũ mặc định trên đơn hàng (đ)</span>
            <input class="form-control" type="text" inputmode="numeric" name="repayment_default"
                data-debt-money pattern="[0-9]{1,3}(\.[0-9]{3}){0,4}|[0-9]{1,15}"
                value="{{ old('repayment_default', $repaymentPlan['amount'] ?? '') }}">
        </label>
        <label class="col-md-6">
            <span class="form-label">Công nợ cũ đã chốt (đ)</span>
            <input class="form-control" type="text" inputmode="numeric" name="repayment_opening"
                data-debt-money pattern="[0-9]{1,3}(\.[0-9]{3}){0,4}|[0-9]{1,15}"
                value="{{ old('repayment_opening', $openingDebt) }}" placeholder="Nhập số nợ trước khi trừ các khoản thu">
            @error('repayment_opening')<span class="text-danger small">{{ $message }}</span>@enderror
        </label>
        <label class="col-md-6">
            <span class="form-label">Tính các khoản thu từ ngày</span>
            <input class="form-control" type="date" name="repayment_start" value="{{ old('repayment_start', $repaymentPlan['start'] ?? '') }}">
            <span class="small text-muted">Tính cả ngày đã chọn. Để trống để tính toàn bộ lịch sử.</span>
            @error('repayment_start')<span class="text-danger small">{{ $message }}</span>@enderror
        </label>
        <div class="col-12">
            <button class="btn btn-primary btn-sm">Lưu phương án</button>
        </div>
    </form>

    <h4 class="h6">Danh sách trả nợ</h4>
    <p class="small text-muted">
        Gồm khoản thu theo đơn đã được kế toán duyệt và phần thu công nợ trên phiếu đã thu đủ.
        @if($openingDebt === null)
            Nhập công nợ cũ đã chốt và lưu phương án để xem số dư sau mỗi lần thu.
        @else
            Công nợ cũ đã chốt <strong>{{ $money($openingDebt) }}</strong>
            @if(!empty($repaymentPlan['start'])) · Tính từ {{ \Carbon\Carbon::parse($repaymentPlan['start'])->format('d/m/Y') }} @endif
        @endif
    </p>
    @if($pendingRepayments->isNotEmpty())
        <div class="border rounded p-3 mb-3">
            <h5 class="h6">Chờ xác nhận <span class="small text-muted">· Chưa trừ vào công nợ</span></h5>
            @foreach($pendingRepayments as $pending)
                <div class="d-flex flex-wrap gap-2 justify-content-between">
                    <span>{{ $pending->code ?: '#'.$pending->order_id }} · {{ \App\Models\Order::statusOptions()[$pending->status] ?? $pending->status }}</span>
                    <strong>{{ $money($pending->amount) }}</strong>
                </div>
            @endforeach
        </div>
    @endif
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0">
            <thead><tr>
                <th scope="col">Số phiếu / Mã đơn</th>
                <th scope="col">Nguồn thu</th>
                <th scope="col">Ngày ghi nhận</th>
                <th scope="col" class="text-end">Công nợ thu</th>
            </tr></thead>
            <tbody>
                @forelse($repaymentHistory as $row)
                    <tr>
                        @if($row['type'] === 'order')
                            <td>{{ $row['number'] }}</td>
                            <td>Thu công nợ cũ theo đơn</td>
                        @else
                            <td><a href="{{ route('customer-debt.vouchers.print', ['voucher' => $row['id']] + $identity) }}">{{ $row['number'] }}</a></td>
                            <td>{{ \App\Services\CustomerDebtVouchers::TYPES[$row['type']] }}</td>
                        @endif
                        <td>{{ \Carbon\Carbon::parse($row['repayment_paid_at'])->timezone(config('app.display_timezone'))->format('d/m/Y H:i') }}</td>
                        <td class="text-end text-nowrap">
                            <strong>{{ $money($row['repayment_amount']) }}</strong>
                            @if(!$row['included'])
                                <div class="small text-muted">Trước ngày tính · không trừ</div>
                            @elseif($row['remaining'] !== null)
                                <div class="small {{ $row['remaining'] > 0 ? 'text-danger' : 'text-success' }}">
                                    {{ $row['remaining'] < 0 ? 'Thu vượt' : 'Còn lại' }} {{ $money(abs($row['remaining'])) }}
                                </div>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="text-muted">Chưa có khoản thu công nợ đã thanh toán đủ.</td></tr>
                @endforelse
            </tbody>
            <tfoot>
                <tr><th scope="row" colspan="3">Tổng công nợ đã thu{{ !empty($repaymentPlan['start']) ? ' từ ngày đã chọn' : '' }}</th><td class="text-end fw-semibold">{{ $money($collected) }}</td></tr>
                @if($remainingDebt !== null)
                    <tr class="table-light fw-bold">
                        <th scope="row" colspan="3">Công nợ còn lại (nợ cũ)</th>
                        <td class="text-end {{ $remainingDebt > 0 ? 'text-danger' : 'text-success' }}">
                            {{ $money(max(0, $remainingDebt)) }}
                            @if($remainingDebt < 0)<div class="small">Thu vượt {{ $money(-$remainingDebt) }}</div>@endif
                        </td>
                    </tr>
                @endif
            </tfoot>
        </table>
    </div>
</section>

@push('scripts')
<script src="{{ asset('js/debt-money.js') }}?v={{ filemtime(public_path('js/debt-money.js')) }}"></script>
@endpush
