<?php

namespace App\Services;

use App\Models\Order;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseTransfer;
use Illuminate\Support\Facades\DB;

class PackedOrderWorkflow
{
    public function assertCanStart(Order $order): void
    {
        abort_if($order->packingClosedByAccounting(),
            422, 'Đơn đã xác nhận doanh thu, không cần đóng hàng lại.');
        abort_if($order->deliveryHasStarted() || $order->warehouseTransfers()
            ->where('status', '!=', WarehouseTransfer::STATUS_CANCELLED)->exists(),
            422, 'Đơn đã chuyển kho hoặc giao hàng, không thể nhận đóng lại trực tiếp.');
    }

    public function snapshot(Order $order): string
    {
        $order->loadMissing('items.packingSizeAllocations.variant', 'items.variant', 'items.product');
        $warehouse = Warehouse::find($order->warehouse_id)?->name ?? 'Kho';
        $lines = $order->items->map(function ($item) {
            $sizes = $item->packingSizeAllocations->map(fn ($row) =>
                ($row->variant?->size ?: $row->variant?->name ?: '#'.$row->product_variant_id).' × '.$row->quantity
            )->implode(', ');
            $weight = $item->warehouse_packed_weight;
            return ($item->product?->name ?: 'SP #'.$item->product_id)
                .' · size '.($sizes ?: ($item->variant?->size ?: $item->variant?->name ?: '#'.$item->product_variant_id).' × '.($item->packed_quantity ?? $item->quantity))
                .($weight !== null ? ' · '.$weight.' kg' : '')
                .($item->package_count ? ' · '.$item->package_count.' bọc' : '');
        });

        return $warehouse.' #'.$order->warehouse_id.' · '.($order->package_count ?: '—').' bọc'
            .' · Quy cách: '.($order->packing_specification ?: 'chưa ghi').' · '.$lines->implode(' | ');
    }

    // Only for a sealed order transfer, never for a transfer of loose inventory.
    // Both receiving controllers hold the transfer and order locks until commit.
    public function received(Order $order, WarehouseTransfer $transfer, string $role): void
    {
        $before = $order->status;
        if ($transfer->status !== WarehouseTransfer::STATUS_RECEIVED_COMPLETED || !$transfer->import_document_id
            || (int) $transfer->order_id !== (int) $order->id || $order->trash_at || $order->deliveryHasStarted()
            || !in_array($before, [Order::STATUS_APPROVED, Order::STATUS_READY_TO_PACK, Order::STATUS_PACKING,
                Order::STATUS_PACKED, Order::STATUS_READY_TO_SHIP, 'ready_to_ship', 'picking'], true)) {
            abort(422, 'Trạng thái đơn không phù hợp để nhập kho điều chuyển. Vui lòng kiểm tra lại.');
        }
        $order->update(['warehouse_id' => $transfer->target_warehouse_id, 'status' => Order::STATUS_READY_TO_SHIP]);
        $order->histories()->create([
            'action' => $role === 'package' ? 'package_received_order_transfer' : 'warehouse_transfer_received',
            'user_id' => $transfer->received_by, 'role' => $role,
            'status_before' => $before, 'status_after' => $order->status,
            'note' => 'Nhận đơn đã đóng gói theo phiếu #'.$transfer->id.' từ '.$transfer->sourceWarehouse?->name
                .' #'.$transfer->source_warehouse_id.' đến '.$transfer->targetWarehouse?->name.' #'.$transfer->target_warehouse_id
                .' · Phiếu nhập #'.$transfer->import_document_id.' · Gửi '.$transfer->packed_total_weight
                .' kg · Nhận '.$transfer->received_total_weight.' kg · Hao hụt '.$transfer->weight_loss.' kg · Chờ lấy hàng.',
        ]);
    }

    public function reopen(Order $order, User $actor, string $reason): void
    {
        abort_unless($actor->hasRole('admin'), 403);
        abort_if(trim($reason) === '', 422, 'Cần ghi lý do đóng lại.');
        DB::transaction(function () use ($order, $actor, $reason) {
            $locked = Order::lockForUpdate()->findOrFail($order->id);
            abort_unless(in_array($locked->status, [Order::STATUS_PACKED, Order::STATUS_READY_TO_SHIP], true)
                && !$locked->trash_at && !$locked->deliveryHasStarted() && $locked->canProcessPackingOnCurrentRun()
                && !$locked->accountingReconciliation()->where('status', 'confirmed')->exists(),
                422, 'Đơn không còn đủ điều kiện mở lại đóng gói.');
            $transfer = $locked->warehouseTransfers()->where('status', '!=', WarehouseTransfer::STATUS_CANCELLED)->latest('id')->first();
            abort_if($transfer && ($transfer->status !== WarehouseTransfer::STATUS_RECEIVED_COMPLETED
                || !$transfer->import_document_id || (int) $transfer->target_warehouse_id !== (int) $locked->warehouse_id),
                422, 'Chỉ mở lại sau khi kho đích đã tiếp nhận đơn.');
            $locked->histories()->create([
                'action' => 'admin_reopen_packing', 'user_id' => $actor->id, 'role' => 'admin',
                'status_before' => $locked->status, 'status_after' => Order::STATUS_PACKING,
                'note' => 'Admin cho phép đóng lại · Lý do: '.$reason
                    .($transfer ? ' · Đã chuyển từ '.$transfer->sourceWarehouse?->name.' #'.$transfer->source_warehouse_id.' theo phiếu #'.$transfer->id : '')
                    .' · Trước khi đóng lại: '.$this->snapshot($locked),
            ]);
            $locked->update(['status' => Order::STATUS_PACKING]);
        });
    }

    public function completionNote(Order $order): string
    {
        $last = $order->histories()->whereIn('action', ['admin_reopen_packing', 'complete_packing', 'warehouse_complete_packing'])->latest('id')->first();
        $label = $last?->action === 'admin_reopen_packing' ? 'Hoàn tất đóng lại theo lần mở #'.$last->id : 'Hoàn thành đóng gói';
        return $label.' · '.$this->snapshot($order).' · Sẵn sàng giao hàng';
    }
}
