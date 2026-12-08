<button type="button" class="btn btn-outline-danger btn-sm" id="warehouse-overdue-trigger"
    data-bs-toggle="modal" data-bs-target="#warehouse-overdue-modal" @disabled($overdueOrders->isEmpty())>
    Đơn giao trễ <span class="badge bg-danger ms-1" data-overdue-count>{{ $overdueOrders->count() }}</span>
</button>

<div class="modal fade" id="warehouse-overdue-modal" tabindex="-1" aria-labelledby="warehouse-overdue-title" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <form class="modal-content" id="warehouse-overdue-form" action="{{ route('warehouse.orders.resume-overdue-deliveries') }}" method="POST">
            @csrf
            <input type="hidden" name="date" value="{{ $selectedDate }}">
            <div class="modal-header">
                <h2 class="modal-title fs-5" id="warehouse-overdue-title">Danh sách đơn giao trễ</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
            </div>
            <div class="modal-body">
                <div class="form-check mb-3">
                    <input type="checkbox" class="form-check-input" id="warehouse-overdue-all" @disabled($overdueOrders->isEmpty())>
                    <label class="form-check-label fw-semibold" for="warehouse-overdue-all">Chọn tất cả</label>
                </div>
                <div class="list-group" id="warehouse-overdue-rows">
                    @foreach($overdueOrders as $overdueOrder)
                        <label class="list-group-item d-flex align-items-center gap-3">
                            <input type="checkbox" name="order_ids[]" value="{{ $overdueOrder->id }}" class="form-check-input mt-0">
                            <span>
                                <strong class="d-block">{{ $overdueOrder->customer?->name ?? 'Khách hàng' }}</strong>
                                <small class="text-muted">{{ $overdueOrder->code ?: '#'.$overdueOrder->id }}
                                    · Ngày giao {{ $overdueOrder->delivery_date?->format('d/m/Y') ?? 'chưa cập nhật' }}</small>
                            </span>
                        </label>
                    @endforeach
                </div>
                <p class="text-muted mb-0 mt-2" id="warehouse-overdue-empty" @if($overdueOrders->isNotEmpty()) hidden @endif>Không còn đơn giao trễ trong bộ lọc này.</p>
            </div>
            <div class="alert mx-3 mt-2 mb-2" id="warehouse-overdue-result" role="status" aria-atomic="true" hidden></div>
            <div class="modal-footer">
                <span class="small text-muted me-auto" id="warehouse-overdue-selected" aria-live="polite">Đã chọn 0 đơn</span>
                <button type="button" class="btn btn-outline-secondary" id="warehouse-overdue-close" data-bs-dismiss="modal">Đóng</button>
                <button type="submit" class="btn btn-success" disabled>
                    <span class="spinner-border spinner-border-sm me-1" data-overdue-spinner aria-hidden="true" hidden></span>
                    <span data-overdue-submit-label>Cho phép tiếp tục giao</span>
                </button>
            </div>
        </form>
    </div>
</div>
