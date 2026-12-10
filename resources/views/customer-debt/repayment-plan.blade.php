@php
    $identity = $selected['customer_id'] ? ['system_customer' => $selected['customer_id']] : ['customer' => $selected['key']];
    $money = fn ($amount) => number_format($amount, 0, ',', '.').' đ';
@endphp
<section class="debt-cycle-card mb-3" id="debt-repayment-plan" aria-labelledby="debt-repayment-plan-title">
    <h3 class="h6" id="debt-repayment-plan-title">Phương án trả nợ</h3>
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
            <span class="form-label">Số tiền thu công nợ mặc định (đ)</span>
            <input class="form-control" type="text" inputmode="numeric" name="repayment_default"
                data-debt-money pattern="[0-9]{1,3}(\.[0-9]{3}){0,4}|[0-9]{1,15}"
                value="{{ old('repayment_default', $repaymentPlan['amount'] ?? '') }}">
        </label>
        <div class="col-12">
            <button class="btn btn-primary btn-sm">Lưu phương án</button>
        </div>
    </form>

    <h4 class="h6">Danh sách trả nợ</h4>
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0">
            <thead><tr>
                <th scope="col">Số phiếu</th>
                <th scope="col">Loại phiếu</th>
                <th scope="col">Ngày ghi nhận thu đủ</th>
                <th scope="col" class="text-end">Công nợ thu</th>
            </tr></thead>
            <tbody>
                @forelse($repaymentHistory as $row)
                    <tr>
                        <td><a href="{{ route('customer-debt.vouchers.print', ['voucher' => $row['id']] + $identity) }}">{{ $row['number'] }}</a></td>
                        <td>{{ \App\Services\CustomerDebtVouchers::TYPES[$row['type']] }}</td>
                        <td>{{ \Carbon\Carbon::parse($row['repayment_paid_at'])->timezone(config('app.display_timezone'))->format('d/m/Y H:i') }}</td>
                        <td class="text-end">{{ $money($row['repayment_amount']) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="text-muted">Chưa có khoản thu công nợ đã thanh toán đủ.</td></tr>
                @endforelse
            </tbody>
            @if($repaymentHistory->isNotEmpty())
                <tfoot><tr><th scope="row" colspan="3">Tổng công nợ đã thu</th><td class="text-end fw-semibold">{{ $money($repaymentHistory->sum('repayment_amount')) }}</td></tr></tfoot>
            @endif
        </table>
    </div>
</section>

@push('scripts')
<script src="{{ asset('js/debt-money.js') }}?v={{ filemtime(public_path('js/debt-money.js')) }}"></script>
@endpush
