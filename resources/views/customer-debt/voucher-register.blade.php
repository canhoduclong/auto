@php
    $currency = fn ($amount) => number_format($amount, 0, ',', '.').' đ';
    $types = \App\Services\CustomerDebtVouchers::TYPES;
    $statuses = \App\Services\CustomerDebtVouchers::STATUSES;
    $identity = $selected['customer_id'] ? ['system_customer' => $selected['customer_id']] : ['customer' => $selected['key']];
    $voucherUrl = fn ($row, $extra = []) => ['voucher' => $row['id']] + $extra + $identity;
    $editing = $voucherRegister['editing'];
    $editPurchases = $voucherRegister['editPurchases'];
    $selectPurchases = !$editing || $editPurchases;
    $rows = $voucherRegister['rows'];
    $purchases = $voucherRegister['purchases'];
    $selectedPurchases = $voucherRegister['selectedPurchases'];
    $today = today()->toDateString();
    $paymentRequest = !$editing && old('type', request('new_voucher', 'receipt')) === 'payment-request';
    $amountOnly = $paymentRequest && (bool) old('amount_only');
@endphp
<section class="debt-cycle-card mb-3" id="debt-vouchers" aria-labelledby="debt-vouchers-title">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <h3 class="h6 mb-0" id="debt-vouchers-title">Phiếu thu và đề nghị thanh toán</h3>
        <a class="btn btn-sm btn-primary" href="{{ request()->fullUrlWithQuery(['new_voucher' => 'receipt', 'edit_voucher' => null, 'voucher_selected' => null]) }}#debt-voucher-editor">Tạo phiếu mới</a>
    </div>
    <p class="small">Tổng công nợ cần thu <strong>{{ $currency($voucherRegister['totalReceivable']) }}</strong></p>
    @include('customer-debt.voucher-debt-review')
    @include('customer-debt.voucher-other-discounts')

    @error('purchase_dates')
        <p class="alert alert-warning" role="alert">{{ $message }}</p>
    @enderror
    <div class="row g-3 mb-4" data-voucher-workspace>
        <dialog class="border rounded shadow p-3" style="width:min(32rem, 95vw); margin:auto" data-voucher-hold-dialog aria-labelledby="debt-voucher-hold-title">
            <h4 class="h6" id="debt-voucher-hold-title">Khoanh nợ chưa thanh toán</h4>
            <p class="small text-muted mb-3" data-voucher-hold-context></p>
            <form method="POST" action="{{ route('customer-debt.vouchers.debt-review') }}" class="d-grid gap-3" data-voucher-hold-form>
                @csrf
                @foreach($identity as $field => $value)
                    <input type="hidden" name="{{ $field }}" value="{{ $value }}">
                @endforeach
                <input type="hidden" name="revision" value="{{ $voucherRegister['revision'] }}">
                <input type="hidden" name="review_dates[]" data-voucher-hold-date>
                <label>
                    <span class="form-label">Số tiền khoanh (đ)</span>
                    <input class="form-control" type="number" name="review_amount" min="1" step="1" required>
                </label>
                <label>
                    <span class="form-label">Hướng xử lý</span>
                    <select class="form-select" name="review_type" required>
                        @foreach(\App\Services\CustomerDebtVouchers::REVIEW_TYPES as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <label>
                    <span class="form-label">Lý do</span>
                    <textarea class="form-control" name="review_note" rows="2" maxlength="1000" required></textarea>
                </label>
                <div class="d-flex gap-2">
                    <button class="btn btn-sm btn-warning">Xác nhận khoanh nợ</button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-voucher-hold-close>Hủy</button>
                </div>
            </form>
        </dialog>
        @unless($editing)
            <dialog class="border rounded shadow p-3" style="width:min(36rem, 95vw); max-height:85vh; margin:auto" data-voucher-picker aria-labelledby="debt-voucher-picker-title">
                <div class="d-flex justify-content-between align-items-center gap-2 mb-3">
                    <h4 class="h6 mb-0" id="debt-voucher-picker-title">Chọn Bill theo ngày</h4>
                    <form method="dialog"><button class="btn btn-sm btn-outline-secondary">Đóng</button></form>
                </div>
                <p class="small text-muted" data-voucher-picker-context></p>
                <label class="d-block mb-2">
                    <span class="form-label">Tìm theo ngày mua</span>
                    <input type="search" class="form-control form-control-sm" placeholder="dd/mm/yyyy" data-voucher-picker-search>
                </label>
                <div class="list-group" data-voucher-picker-results></div>
                <form method="POST" action="{{ route('customer-debt.vouchers.transfer-payment') }}" data-voucher-transfer-form hidden>
                    @csrf
                    @foreach($identity as $field => $value)
                        <input type="hidden" name="{{ $field }}" value="{{ $value }}">
                    @endforeach
                    <input type="hidden" name="revision" value="{{ $voucherRegister['revision'] }}">
                    <input type="hidden" name="paid_date">
                    <input type="hidden" name="open_date">
                </form>
            </dialog>
            <script type="application/json" data-voucher-picker-data>@json($voucherRegister['purchaseChoices'])</script>
        @endunless

        <div class="col-xl-6">@include('customer-debt.voucher-purchases')</div>
        <div class="col-xl-6">
    <details class="border rounded p-3" id="debt-voucher-editor" open>
        <summary class="fw-semibold">{{ $editing ? 'Cập nhật '.$editing['number'] : 'Lập phiếu mới' }}</summary>
        <form method="POST" action="{{ route('customer-debt.vouchers.save') }}" enctype="multipart/form-data" class="row g-3 mt-1" @if($selectPurchases) data-voucher-create @endif>
            @csrf
            @foreach($identity as $field => $value)
                <input type="hidden" name="{{ $field }}" value="{{ $value }}">
            @endforeach
            <input type="hidden" name="revision" value="{{ $voucherRegister['revision'] }}">
            @if($editing)
                <input type="hidden" name="voucher_id" value="{{ $editing['id'] }}">
                <p class="small mb-0">{{ $types[$editing['type']] }}
                    @if(!empty($editing['amount_only']))
                        · Theo số tiền
                    @elseif(!$editPurchases)
                        · Chốt đến {{ \Carbon\Carbon::parse($editing['through'])->format('d/m/Y') }}
                    @endif
                </p>
                @if(!empty($editing['amount_only']))
                    <div class="col-12 d-flex flex-wrap gap-2">
                        <a class="btn btn-sm btn-outline-primary" target="_blank" rel="noopener" href="{{ route('customer-debt.vouchers.print', $voucherUrl($editing)) }}">In đề nghị</a>
                        <a class="btn btn-sm btn-outline-primary" target="_blank" rel="noopener" href="{{ route('customer-debt.vouchers.print-receipt', $voucherUrl($editing)) }}">In phiếu thu</a>
                    </div>
                @endif
            @else
                <label class="col-sm-6">
                    <span class="form-label">Loại phiếu</span>
                    <select name="type" class="form-select" required>
                        @foreach($types as $key => $label)
                            <option value="{{ $key }}" @selected(old('type', request('new_voucher', 'receipt')) === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="col-sm-6" data-voucher-cutoff @if($amountOnly || $selectedPurchases->isNotEmpty()) hidden @endif>
                    <span class="form-label">Chốt công nợ đến ngày</span>
                    <input name="through" type="date" class="form-control" value="{{ old('through', $today) }}" max="{{ $today }}" required @disabled($amountOnly || $selectedPurchases->isNotEmpty())>
                </label>
                <div class="col-12" data-voucher-amount-only-option @unless($paymentRequest) hidden @endunless>
                    <label class="form-check-label">
                        <input class="form-check-input me-1" type="checkbox" name="amount_only" value="1" @checked($amountOnly) @disabled(!$paymentRequest)>
                        Lập đề nghị và phiếu thu theo số tiền, không gắn đơn mua
                    </label>
                    <div class="form-text">Sau khi lưu, bạn có thể in cả hai phiếu. Xác nhận tiền thu khi khách đã thanh toán.</div>
                </div>
            @endif
            <div class="col-12" data-voucher-purchase-selection @if($amountOnly) hidden @endif>
                @if($selectPurchases)
                    @if($editPurchases)
                        <input type="hidden" name="edit_purchase_days" value="1">
                        <p class="small text-muted mb-1">Bạn có thể bỏ hết các Bill rồi lưu cập nhật. Phiếu vẫn giữ số phiếu và chứng từ.</p>
                    @endif
                    <strong class="small">Ngày mua đã chọn</strong>
                    <ul class="list-unstyled small mb-0 mt-1" data-voucher-selected-list></ul>
                    <div data-voucher-purchase-fields></div>
                    <output class="small" aria-live="polite" data-voucher-purchase-total></output>
                @endif
            </div>
            <label class="col-sm-6">
                <span class="form-label">Số phiếu</span>
                <input name="number" class="form-control" maxlength="50" value="{{ old('number', $editing['number'] ?? '') }}" placeholder="Tự cấp nếu để trống">
            </label>
            <label class="col-sm-6" data-voucher-calculated-amount @if($amountOnly) hidden @endif>
                <span class="form-label">{{ isset($editing['fixed_amount']) ? 'Số tiền đề nghị (đ)' : 'Phải thu theo ngày mua đã chọn (đ)' }}</span>
                <input type="number" class="form-control" value="{{ $editing['new_amount'] ?? '' }}" readonly data-voucher-amount>
            </label>
            @if(!$editing)
                @php($oldFixedAmount = old('fixed_amount'))
                <label class="col-sm-6" data-voucher-fixed-amount @unless($paymentRequest) hidden @endunless>
                    <span class="form-label">Số tiền đề nghị (đ)</span>
                    <input name="fixed_amount" type="text" inputmode="numeric" class="form-control" maxlength="19"
                           value="{{ is_numeric($oldFixedAmount) ? number_format((int) $oldFixedAmount, 0, ',', '.') : (is_string($oldFixedAmount) ? $oldFixedAmount : '') }}"
                           placeholder="Để trống để lấy toàn bộ số phải thu" @disabled(!$paymentRequest) @required($amountOnly)>
                    <span class="form-text" data-voucher-date-amount-help @if($amountOnly) hidden @endif>Hệ thống phân bổ số tiền từ ngày mua cũ nhất trong phạm vi đã chọn.</span>
                    @error('fixed_amount')<span class="text-danger small d-block">{{ $message }}</span>@enderror
                </label>
            @endif
            @if(!$editing || isset($editing['total_debt_at_issue']))
                @php($totalDebt = $editing['total_debt_at_issue'] ?? (int) $voucherRegister['purchaseTotals']['remaining'])
                <div class="col-12" data-voucher-debt-summary="{{ $totalDebt }}" @unless($editing) hidden @endunless aria-live="polite">
                    <dl class="d-flex flex-wrap gap-3 rounded bg-light p-2 mb-0 small">
                        <div>
                            <dt>Tổng công nợ{{ $editing ? ' khi lập phiếu' : '' }}</dt>
                            <dd class="mb-0">{{ $currency($totalDebt) }}</dd>
                        </div>
                        <div>
                            <dt>Công nợ còn lại ngoài đề nghị</dt>
                            <dd class="mb-0" data-voucher-debt-after>{{ $editing ? $currency(max(0, $totalDebt - $editing['fixed_amount'])) : '—' }}</dd>
                        </div>
                    </dl>
                </div>
            @endif
            @if($voucherRegister['repaymentPlan'] || !empty($editing['repayment_amount']))
                <label class="col-sm-6" data-voucher-payment-field @if($amountOnly) hidden @endif>
                    <span class="form-label">Thu nợ cũ (theo dõi riêng)</span>
                    <input name="repayment_amount" type="number" min="0" max="999999999999999" step="1" class="form-control"
                        value="{{ old('repayment_amount', $editing['repayment_amount'] ?? 0) }}" @disabled($amountOnly)>
                    <span class="small text-muted">Chỉ nhập phần thu nợ cũ có trong phiếu. Để 0 nếu đã ghi nhận theo đơn hàng. Khoản này không điều chỉnh số dư đối chiếu.</span>
                    @error('repayment_amount')<span class="text-danger small d-block">{{ $message }}</span>@enderror
                </label>
            @endif
            <label class="col-sm-6" data-voucher-payment-field @if($amountOnly) hidden @endif>
                <span class="form-label">Tiền xác nhận trên phiếu thu (đ)</span>
                <input id="debt-voucher-paid" name="paid" type="number" min="0" max="999999999999999" step="1" class="form-control" value="{{ old('paid', $editing['paid'] ?? 0) }}" required @disabled($amountOnly)>
            </label>
            <label class="col-sm-6" data-voucher-payment-field @if($amountOnly) hidden @endif>
                <span class="form-label">Hình thức thu</span>
                <select name="method" class="form-select" @disabled($amountOnly)>
                    <option value="">Chưa ghi nhận</option>
                    <option value="cash" @selected(old('method', $editing['method'] ?? null) === 'cash')>Tiền mặt</option>
                    <option value="transfer" @selected(old('method', $editing['method'] ?? null) === 'transfer')>Chuyển khoản</option>
                </select>
            </label>
            <label class="col-md-6" data-voucher-payment-field @if($amountOnly) hidden @endif>
                <span class="form-label">Chứng từ thanh toán</span>
                <input name="documents[]" class="form-control" type="file" accept=".pdf,.jpg,.jpeg,.png,.webp" multiple @disabled($amountOnly)>
                <span class="small text-muted">Cần chứng từ khi ghi nhận đã thu đủ. Tối đa 10 tệp mỗi lần, 10 MB/tệp.</span>
            </label>
            <label class="col-md-6">
                <span class="form-label">Ghi chú</span>
                <textarea name="note" class="form-control" rows="2" maxlength="1500">{{ old('note', $editing['note'] ?? '') }}</textarea>
            </label>
            @if(!$editing)
                <div class="col-12 small text-muted" data-voucher-date-amount-help @if($amountOnly) hidden @endif>
                    Số phải thu lấy từ số còn lại sau phân bổ thanh toán của các ngày mua đã chọn. Khi chưa chọn ngày mua, phiếu lấy các ngày còn phải thu đến ngày chốt.
                </div>
            @endif
            <div class="col-12 d-flex flex-wrap gap-2">
                <button class="btn btn-sm btn-primary">{{ $editing ? 'Lưu cập nhật' : 'Lưu phiếu mới' }}</button>
                @if($editing)
                    <a class="btn btn-sm btn-light" href="{{ request()->fullUrlWithQuery(['edit_voucher' => null, 'new_voucher' => null]) }}#debt-vouchers">Đóng cập nhật</a>
                @endif
            </div>
        </form>
    </details>
        </div>
    </div>
    @if($selectPurchases)
        <script type="application/json" data-voucher-cutoff-amounts>@json($voucherRegister['cutoffAmounts'])</script>
        <script type="application/json" data-voucher-selected-data>{!! json_encode($selectedPurchases, JSON_HEX_TAG | JSON_THROW_ON_ERROR) !!}</script>
    @endif

    <div class="table-responsive">
        <table class="table table-sm align-middle">
            <thead><tr>
                <th scope="col">Số phiếu</th><th scope="col">Ngày tạo phiếu</th><th scope="col">Ngày mua / chốt</th><th scope="col">Trạng thái</th>
                <th scope="col" class="text-end">Phải thu</th>
                <th scope="col" class="text-end">Đã xác nhận</th><th scope="col" class="text-end">Còn phải thu</th>
                <th scope="col">Chứng từ</th><th scope="col">Thao tác</th>
            </tr></thead>
            <tbody>
            @forelse($rows as $row)
                <tr>
                    <td><strong>{{ $row['number'] }}</strong><div class="small text-muted">{{ $types[$row['type']] }}</div></td>
                    <td class="text-nowrap">{{ !empty($row['created_at']) ? \Carbon\Carbon::parse($row['created_at'])->timezone(config('app.display_timezone'))->format('d/m/Y') : '—' }}</td>
                    <td class="text-nowrap">
                        @if(($row['by_purchase_days'] ?? false) && empty($row['purchase_days']))
                            Chưa có Bill
                        @elseif(count($row['purchase_days'] ?? []) > 1)
                            {{ count($row['purchase_days']) }} ngày mua
                        @else
                            {{ \Carbon\Carbon::parse(empty($row['purchase_days']) ? $row['through'] : array_key_first($row['purchase_days']))->format('d/m/Y') }}
                        @endif
                    </td>
                    <td>
                        <span class="badge {{ ['paid' => 'bg-success', 'partial' => 'bg-warning text-dark', 'settled' => 'bg-secondary'][$row['status']] ?? 'bg-light text-dark' }}">{{ $row['status'] === 'settled' && ($row['by_purchase_days'] ?? false) && empty($row['purchase_days']) ? 'Chờ bổ sung Bill' : $statuses[$row['status']] }}</span>
                    </td>
                    <td class="text-end text-nowrap">{{ $currency($row['total']) }}</td>
                    <td class="text-end text-nowrap">{{ $currency($row['paid']) }}</td>
                    <td class="text-end text-nowrap">{{ $currency($row['remaining']) }}</td>
                    <td>
                        @forelse($row['documents'] as $file)
                            <div><a href="{{ route('customer-debt.vouchers.documents.download', $voucherUrl($row, ['document' => $file['id']])) }}">{{ $file['name'] }}</a></div>
                        @empty
                            <span class="text-muted">Chưa có</span>
                        @endforelse
                    </td>
                    <td class="text-nowrap">
                        <a class="btn btn-sm btn-outline-primary" href="{{ request()->fullUrlWithQuery(['edit_voucher' => $row['id'], 'new_voucher' => null]) }}#debt-voucher-editor">Cập nhật</a>
                        <a class="btn btn-sm btn-light" target="_blank" rel="noopener" href="{{ route('customer-debt.vouchers.print', $voucherUrl($row)) }}">In phiếu</a>
                        @if($row['type'] === 'payment-request')
                            <a class="btn btn-sm btn-outline-primary" target="_blank" rel="noopener" href="{{ route('customer-debt.vouchers.print-receipt', $voucherUrl($row)) }}">In phiếu thu</a>
                            <a class="btn btn-sm btn-outline-secondary" href="{{ request()->fullUrlWithQuery(['edit_voucher' => $row['id'], 'new_voucher' => null]) }}#debt-voucher-paid">Ghi nhận tiền về</a>
                            @if($row['paid'] > 0)
                                <a class="btn btn-sm btn-outline-secondary" target="_blank" rel="noopener" href="{{ route('customer-debt.vouchers.print-payment-confirmation', $voucherUrl($row)) }}">In xác nhận đã nhận tiền</a>
                            @endif
                        @endif
                        <form class="d-inline" method="POST" action="{{ route('customer-debt.vouchers.void', ['voucher' => $row['id']]) }}"
                            onsubmit="return confirm('Gỡ phiếu này khỏi sổ phiếu? Các ngày mua đủ điều kiện sẽ được chọn lại để lập phiếu mới.')">
                            @csrf
                            @method('DELETE')
                            @foreach($identity as $field => $value)
                                <input type="hidden" name="{{ $field }}" value="{{ $value }}">
                            @endforeach
                            <input type="hidden" name="revision" value="{{ $voucherRegister['revision'] }}">
                            <button class="btn btn-sm btn-outline-danger" type="submit" aria-label="Gỡ phiếu {{ $row['number'] }}">Gỡ phiếu</button>
                        </form>
                    </td>
                </tr>
            @empty
                <tr><td colspan="9" class="text-muted">Chưa có phiếu trong danh sách này.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    {{ $rows->links() }}
    @include('customer-debt.voucher-transfer-differences')
</section>

@once
    @push('scripts')
        <script src="{{ asset('js/customer-debt-voucher-selector.js') }}?v={{ filemtime(public_path('js/customer-debt-voucher-selector.js')) }}"></script>
    @endpush
@endonce
