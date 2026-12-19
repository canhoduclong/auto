<?php

namespace App\Support;

use App\Models\Order;
use App\Models\OrderAdjustment;

final class OrderReconciliation
{
    public static function eligibility(Order $order): array
    {
        if (in_array((string) $order->status, ['cancelled', 'canceled', 'rejected'], true)) {
            return [false, 'Đơn đã hủy hoặc bị từ chối.'];
        }

        if (! in_array((string) $order->status, ['delivered', 'completed'], true)) {
            return [false, 'Chưa giao thành công.'];
        }

        $blocking = [OrderAdjustment::STATUS_PENDING_APPROVAL, OrderAdjustment::STATUS_APPROVED];
        $pending = $order->relationLoaded('adjustments')
            ? $order->adjustments->whereIn('status', $blocking)->isNotEmpty()
            : $order->adjustments()->whereIn('status', $blocking)->exists();
        if ($pending) {
            return [false, 'Đơn có yêu cầu điều chỉnh chưa xử lý xong. Vui lòng duyệt hoặc từ chối yêu cầu trước khi xác nhận doanh thu.'];
        }

        if (! $order->accounting_sales_import_batch_id && \App\Support\AccountingChargeAmounts::forOrder($order) === null) {
            return [false, 'Đơn chưa có đủ khối lượng tại kho, thực giao hoặc điều chỉnh đã xác nhận.'];
        }

        $pendingReturn = $order->returnRecords
            ->filter(fn ($return) => ! in_array((string) $return->status, ['warehouse_confirmed', 'completed', 'cancelled', 'rejected'], true))
            ->first();
        if ($pendingReturn) {
            return [false, 'Kho chưa xử lý xong hàng trả.'];
        }

        return [true, null];
    }
}
