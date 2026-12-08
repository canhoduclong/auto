<tr data-sale-change-order="{{ $changedOrder->id }}" data-sequence="{{ $changedOrder->daily_sequence }}">
    @if(isset($canSelectSaleChange))
        <td>
            @if($canSelectSaleChange)
                <input type="checkbox" class="form-check-input" data-sale-change-select
                    value="{{ $changedOrder->id }}" data-through-id="{{ $changedOrder->sale_changes_latest_id }}"
                    aria-label="Chọn đơn {{ $changedOrder->code ?: '#'.$changedOrder->id }}">
            @endif
        </td>
    @endif
    <td>{{ $changedOrder->daily_sequence ?? '—' }}</td>
    <td>
        @if(isset($displayedSaleChanges) && $changedOrder->sale_changes_confirmed)
            <i class="bi bi-check-circle-fill text-success me-1" aria-hidden="true"></i>
            <span class="visually-hidden">Đã xác nhận tất cả thay đổi của đơn</span>
        @endif
        {{ $changedOrder->customer?->name ?? '—' }}
    </td>
    <td>
        <a href="#order-card-{{ $changedOrder->id }}" onclick="event.preventDefault(); document.getElementById('order-card-{{ $changedOrder->id }}')?.scrollIntoView({behavior: 'smooth', block: 'start'});">
            @foreach($displayedSaleChanges ?? $changedOrder->sale_changes_pending as $change)
                <span class="d-block">{{ $change->user?->name ?? 'Sale' }} · {{ $change->created_at->format('d/m H:i') }}: {{ $change->note }}</span>
            @endforeach
        </a>
    </td>
</tr>
