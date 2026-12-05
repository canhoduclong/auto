<div class="card border-0 shadow-sm">
    <div class="card-header bg-white d-flex flex-wrap justify-content-between gap-2">
        <span class="fw-semibold">Lịch sử lấy hàng</span>
        <span class="text-muted">{{ number_format($purchaseItems->total(), 0, ',', '.') }} dòng sản phẩm</span>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light">
                <tr>
                    <th>Ngày đặt</th>
                    <th>Đơn hàng</th>
                    <th>Sản phẩm</th>
                    <th class="text-end">Số lượng / khối lượng</th>
                    <th class="text-end">Đơn giá bán</th>
                    <th class="text-end">Thành tiền</th>
                </tr>
            </thead>
            <tbody>
                @forelse($purchaseItems as $item)
                    @php($order = $item->order)
                    <tr>
                        <td>{{ $order->created_at?->format('d/m/Y H:i') }}</td>
                        <td>
                            <a href="{{ route('orders.show', $order) }}">{{ $order->code ?: '#'.$order->id }}</a>
                            <div class="small text-muted">{{ \App\Models\Order::statusOptions()[$order->status] ?? $order->status }}</div>
                        </td>
                        <td>
                            {{ $item->display_name }}
                            @if($item->variant?->variant_name)
                                <div class="small text-muted">{{ $item->variant->variant_name }}</div>
                            @endif
                        </td>
                        <td class="text-end">
                            {{ $item->displayLabelForStage($order->status) }}
                            <div class="small text-muted">{{ $item->displaySourceForStage($order->status) }}</div>
                        </td>
                        <td class="text-end">{{ number_format($item->price, 0, ',', '.') }} đ/{{ $item->display_total_unit }}</td>
                        <td class="text-end">{{ number_format($item->lineTotalForStage($order->status), 0, ',', '.') }} đ</td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="text-center text-muted py-4">Không có dòng lấy hàng trong khoảng đã lọc.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if($purchaseItems->hasPages())
        <div class="card-footer bg-white">{{ $purchaseItems->links() }}</div>
    @endif
</div>
