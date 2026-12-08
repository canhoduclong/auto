<button type="button" class="btn btn-outline-danger btn-sm" id="delivery-overdue-trigger"
    data-bs-toggle="modal" data-bs-target="#delivery-overdue-modal" @disabled($overdueOrders->isEmpty())>
    Đơn giao trễ <span class="badge bg-danger ms-1" data-overdue-count>{{ $overdueOrders->count() }}</span>
</button>

