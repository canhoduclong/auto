@php
    $confirmed = $order->accountingReconciliation?->status === \App\Models\AccountingReconciliation::STATUS_CONFIRMED;
    [$ready, $reason] = $eligibility[$order->id] ?? [false, null];
    $debt = $oldDebtCollections->get($order->id);
    $reference = ($order->code ?: '#'.$order->id).' · '.($order->customer?->name ?: $order->recipient_name);
@endphp
<div class="order-accounting d-grid gap-1">
    @if($confirmed)
        <span class="text-success fw-semibold">Đã xác nhận doanh thu</span>
    @elseif($ready)
        <button type="button" class="btn btn-sm btn-primary" data-account-url="{{ route('accounting.reconciliation.confirm', $order) }}"
            data-prompt="Xác nhận đối soát và ghi nhận doanh thu cho đơn {{ $reference }}?"
            data-done="Đã xác nhận doanh thu">Xác nhận</button>
    @elseif($reason)
        <small class="text-warning-emphasis">{{ $reason }}</small>
    @else
        <small class="text-muted">{{ in_array($order->status, ['cancelled','canceled','rejected']) ? 'Không đối soát' : 'Chưa giao thành công' }}</small>
    @endif
    @if(($debt['amount'] ?? 0) > 0)
        @php($oldMoney = number_format($debt['amount'], 0, ',', '.').' đ')
        @if($debt['approved'])
            <small class="text-success" title="{{ $debt['approved_at'] }}">Đã thu nợ cũ · {{ $oldMoney }}</small>
        @elseif($debt['can_approve'])
            <button type="button" class="btn btn-sm btn-outline-success" data-account-url="{{ route('accounting.reconciliation.old-debt.approve', $order) }}"
                data-amount="{{ $debt['amount'] }}" data-prompt="Xác nhận đã thu {{ $oldMoney }} nợ cũ cho đơn {{ $reference }}? Khoản này được theo dõi riêng."
                data-done="Đã thu nợ cũ · {{ $oldMoney }}">Xác nhận công nợ cũ<br><strong>{{ $oldMoney }}</strong></button>
        @else
            <small class="text-muted">Nợ cũ dự thu · {{ $oldMoney }}</small>
        @endif
    @endif
    <small role="alert" class="text-danger"></small>
</div>
