<?php
namespace App\Services;

use App\Exceptions\PackingSurplusException;
use App\Models\{Order, Inventory, InventoryDocument, InventoryMovement, InventoryReservation, ProductVariant, Warehouse, WarehouseTransfer};
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;

class PackedInventoryService
{
    /** Call after importing the goods, inside the receiving transaction. */
    public function receiveTransfer(Order $order, WarehouseTransfer $transfer): void
    {
        $exported = InventoryMovement::query()
            ->join('inventories', 'inventories.id', '=', 'inventory_movements.inventory_id')
            ->where('reference_type', InventoryDocument::class)
            ->where('reference_id', $transfer->export_document_id ?? 0)
            ->selectRaw('inventories.product_variant_id, -SUM(inventory_movements.quantity) as exported')
            ->groupBy('inventories.product_variant_id')->pluck('exported', 'product_variant_id');

        foreach ($order->items as $item) {
            if (!$item->product_variant_id || $item->quantity <= 0) continue;
            $rows = InventoryReservation::where('order_item_id', $item->id)->lockForUpdate()->get();
            foreach ($rows as $row) {
                $source = Inventory::whereKey($row->inventory_id)->lockForUpdate()->firstOrFail();
                if ((int) $source->warehouse_id === (int) $transfer->target_warehouse_id) continue;
                if ((int) $source->warehouse_id !== (int) $transfer->source_warehouse_id) {
                    throw new \RuntimeException('Hàng giữ riêng của đơn nằm ngoài kho gửi; cần đối soát trước khi nhập.');
                }
                // Legacy pickup may already have exported stock without consuming its reservation.
                $alreadyExported = min((float) $row->quantity, max(0, (float) $exported->get($source->product_variant_id, 0)));
                $exported->put($source->product_variant_id, (float) $exported->get($source->product_variant_id, 0) - $alreadyExported);
                $deduct = (float) $row->quantity - $alreadyExported;
                if ((float) $source->quantity < $deduct) {
                    throw new \RuntimeException('Tồn kho gửi không đủ để chuyển phần hàng giữ riêng; cần đối soát.');
                }
                $row->delete();
                $source->quantity -= $deduct;
                $source->reserved_quantity = $source->reservations()->sum('quantity');
                $source->save();
                if ($deduct > 0) InventoryMovement::create([
                    'inventory_id' => $source->id, 'quantity' => -$deduct, 'type' => 'transfer_out',
                    'reference_type' => WarehouseTransfer::class, 'reference_id' => $transfer->id,
                    'user_id' => Auth::id() ?: $transfer->received_by ?: $transfer->shipper_id,
                ]);
            }

            $target = Inventory::where('warehouse_id', $transfer->target_warehouse_id)
                ->where('product_variant_id', $item->product_variant_id)->lockForUpdate()->firstOrFail();
            // The caller has imported the goods accompanying this order.
            // Its reservation does not depend on pre-existing free stock here.
            $heldRows = $target->reservations()->where('order_item_id', $item->id)->lockForUpdate()->get();
            $reservation = $heldRows->first() ?: new InventoryReservation([
                'inventory_id' => $target->id, 'order_item_id' => $item->id, 'reserved_at' => now(),
            ]);
            foreach ($heldRows->skip(1) as $duplicate) $duplicate->delete();
            $weightRow = collect($transfer->received_weights ?? [])->firstWhere('order_item_id', $item->id);
            $weight = max(0, (float) ($weightRow['received_weight'] ?? $item->packed_weight ?? $item->actual_weight ?? 0));
            $reservation->quantity = (float) $item->quantity;
            $reservation->forceFill(['packed_at' => now(), 'packed_weight_kg' => $weight,
                'received_transfer_id' => $transfer->id]);
            $reservation->save();
            $target->reserved_quantity = $target->reservations()->sum('quantity');
            $target->save();
            \App\Models\ProductVariant::whereKey($item->product_variant_id)->update([
                'stock' => Inventory::where('product_variant_id', $item->product_variant_id)->sum('quantity'),
            ]);
        }
    }

    /** Must be called in the transaction which completes packing. */
    public function seal(Order $order, int $warehouseId, ?string $packingDate = null, ?string $surplusConfirmation = null): array
    {
        $order->loadMissing('items.packingSizeAllocations');
        $plans = [];
        $surpluses = [];
        $messages = [];
        foreach ($order->items->sortBy('id') as $item) {
            if (!$item->product_variant_id) continue;
            $allRows = InventoryReservation::where('order_item_id', $item->id)
                ->with('inventory')->orderBy('id')->lockForUpdate()->get();
            $requirements = ($item->packingSizeAllocations->sum('quantity') === (int) $item->quantity
                ? $item->packingSizeAllocations->groupBy('product_variant_id')->map(fn ($group) => $group->sum('quantity'))
                : collect([$item->product_variant_id => $item->quantity]))
                ->filter(fn ($quantity) => $quantity > 0)->map(fn ($quantity) => (float) $quantity)->sortKeys();
            $rows = $allRows->filter(fn ($row) => (int) $row->inventory->warehouse_id === $warehouseId);
            $held = $rows->groupBy(fn ($row) => $row->inventory->product_variant_id)
                ->map(fn ($group) => (float) $group->sum('quantity'))->sortKeys();
            $rebuild = $held->all() !== $requirements->all() || $rows->count() !== $allRows->count();
            if ($rebuild && $allRows->contains(fn ($row) => $row->packed_at || $row->received_transfer_id)) {
                $message = $this->reservationMismatchMessage($order, $item->id, $warehouseId, $packingDate, $allRows, $requirements, $held);
                $sameVariants = $held->keys()->all() === $requirements->keys()->all();
                if ($rows->count() !== $allRows->count() || !$sameVariants
                    || $requirements->contains(fn ($quantity, $variantId) => $held[$variantId] < $quantity)) {
                    throw new \RuntimeException($message);
                }
                $surpluses[$item->id] = [
                    'required' => $requirements->all(),
                    'holds' => $rows->map(fn ($row) => [$row->id, $row->inventory_id, (float) $row->quantity])->values()->all(),
                ];
                $messages[] = $message;
                $rebuild = false;
            }
            $plans[] = compact('item', 'allRows', 'rows', 'requirements', 'rebuild');
        }

        if ($surpluses !== []) {
            $confirmation = hash('sha256', json_encode([$order->id, $warehouseId, $packingDate, $surpluses], JSON_THROW_ON_ERROR));
            if ($surplusConfirmation === null || !hash_equals($confirmation, $surplusConfirmation)) {
                throw new PackingSurplusException(implode("\n", $messages)
                    ."\nNếu số dư thực tế còn tại kho, chọn Nhập kho phần dư và hoàn thành.", $confirmation);
            }
        } elseif ($surplusConfirmation !== null) {
            throw new \RuntimeException('Phần dư của đơn đã thay đổi. Vui lòng kiểm tra lại trước khi hoàn thành đóng hàng.');
        }

        $returned = [];
        foreach ($plans as ['item' => $item, 'allRows' => $allRows, 'rows' => $rows, 'requirements' => $requirements, 'rebuild' => $rebuild]) {
            $affectedInventories = collect();
            if ($rebuild) {
                $rows = $this->replaceUnsealedReservations($order, $item->id, $warehouseId, $packingDate, $allRows, $requirements);
            } elseif (isset($surpluses[$item->id])) {
                $affectedInventories = $rows->pluck('inventory_id');
                foreach ($rows->groupBy(fn ($row) => $row->inventory->product_variant_id) as $variantId => $variantRows) {
                    $excess = (float) $variantRows->sum('quantity') - $requirements[$variantId];
                    if ($excess <= 0) continue;
                    $returned[] = $this->variantLabel((int) $variantId).' · '.$this->quantity($excess, (int) $variantId).' · Dòng hàng #'.$item->id;
                    foreach ($variantRows->reverse() as $row) {
                        if ($excess <= 0) break;
                        $released = min($excess, (float) $row->quantity);
                        $excess -= $released;
                        $row->quantity -= $released;
                        if ($row->quantity <= 0) {
                            $row->delete();
                        } else {
                            $row->save();
                        }
                    }
                }
                $rows = $rows->filter(fn ($row) => $row->exists);
            }
            foreach ($rows->pluck('inventory_id')->merge($affectedInventories)->unique()->sort() as $inventoryId) {
                $inventory = Inventory::whereKey($inventoryId)->lockForUpdate()->firstOrFail();
                $reserved = (float) $inventory->reservations()->sum('quantity');
                if ((float) $inventory->quantity < $reserved) {
                    $variantId = (int) $inventory->product_variant_id;
                    throw new \RuntimeException($this->packingContext($order, $item->id, $warehouseId, $packingDate)
                        .' Đối chiếu tồn kho thực tế: '.$this->variantLabel($variantId).' · Tồn thực tế '
                        .$this->quantity((float) $inventory->quantity, $variantId).' · Tổng đang giữ cho các đơn '
                        .$this->quantity($reserved, $variantId).' · Thiếu '.$this->quantity($reserved - (float) $inventory->quantity, $variantId)
                        .'. Kiểm tra bảng Tồn kho và các lượt giữ hàng trước khi chốt.');
                }
                $inventory->reserved_quantity = $reserved;
                $inventory->save();
            }
            $weight = max(0, (float)($item->packed_weight ?? $item->actual_weight ?? $item->total_weight ?? 0));
            foreach ($rows as $row) {
                $row->forceFill(['packed_at' => now(), 'packed_weight_kg' => $item->quantity > 0 ? round($weight*$row->quantity/$item->quantity,3) : 0])->save();
            }
        }

        return $returned;
    }

    private function replaceUnsealedReservations(Order $order, int $itemId, int $warehouseId, ?string $packingDate, Collection $oldRows, Collection $requirements): Collection
    {
        $inventories = Inventory::query()->where(function ($query) use ($oldRows, $warehouseId, $requirements) {
            $query->whereIn('id', $oldRows->pluck('inventory_id'))
                ->orWhere(fn ($query) => $query->where('warehouse_id', $warehouseId)
                    ->whereIn('product_variant_id', $requirements->keys()));
        })->orderBy('id')->lockForUpdate()->get();
        $oldByInventory = $oldRows->groupBy('inventory_id');
        $plan = [];
        $remainingRequirements = clone $requirements;
        foreach ($inventories as $inventory) {
            $otherReserved = (float) $inventory->reservations()->where('order_item_id', '<>', $itemId)->sum('quantity');
            $variantId = $inventory->product_variant_id;
            $quantity = (int) $inventory->warehouse_id === $warehouseId
                ? min((float) $remainingRequirements->get($variantId, 0), max(0, (float) $inventory->quantity - $otherReserved))
                : 0.0;
            if ($quantity > 0) {
                $remainingRequirements->put($variantId, (float) $remainingRequirements[$variantId] - $quantity);
            }
            $plan[$inventory->id] = [$otherReserved, $quantity];
        }
        $shortages = $remainingRequirements->filter(fn ($remaining) => $remaining > 0.0001)
            ->map(fn ($remaining, $variantId) => $this->variantLabel((int) $variantId)
                .' · Cần '.$this->quantity($requirements[$variantId], (int) $variantId)
                .' · Có thể giữ '.$this->quantity($requirements[$variantId] - $remaining, (int) $variantId)
                .' · Thiếu '.$this->quantity($remaining, (int) $variantId));
        if ($shortages->isNotEmpty()) {
            throw new \RuntimeException($this->packingContext($order, $itemId, $warehouseId, $packingDate)
                ."\nGiữ hàng trước khi chốt:\n".$shortages->implode("\n")
                ."\nKiểm tra tồn khả dụng, nhập bổ sung hoặc điều chuyển hàng về kho đóng.");
        }

        $rows = collect();
        foreach ($inventories as $inventory) {
            foreach ($oldByInventory->get($inventory->id, []) as $row) {
                $row->delete();
            }
            [$otherReserved, $quantity] = $plan[$inventory->id];
            if ($quantity > 0) {
                $rows->push(InventoryReservation::create([
                    'order_item_id' => $itemId, 'inventory_id' => $inventory->id,
                    'quantity' => $quantity, 'reserved_at' => now(),
                ]));
            }
            $inventory->update(['reserved_quantity' => $otherReserved + $quantity]);
        }

        return $rows;
    }

    private function reservationMismatchMessage(Order $order, int $itemId, int $warehouseId, ?string $packingDate, Collection $rows, Collection $requirements, Collection $held): string
    {
        $variants = $requirements->keys()->merge($held->keys())->unique();
        $available = Inventory::query()->where('warehouse_id', $warehouseId)->whereIn('product_variant_id', $variants)
            ->withSum('reservations', 'quantity')->get()->groupBy('product_variant_id')
            ->map(fn ($inventories) => $inventories->sum(fn ($inventory) => max(0, (float) $inventory->quantity - (float) $inventory->reservations_sum_quantity)));
        $details = [];
        foreach ($variants as $variantId) {
            $needed = $requirements->get($variantId, 0);
            $reserved = $held->get($variantId, 0);
            if ($needed !== $reserved) {
                $delta = abs($needed - $reserved);
                $details[] = $this->variantLabel((int) $variantId).' · Cần '.$this->quantity($needed, (int) $variantId)
                    .' · Giữ tại kho đóng '.$this->quantity($reserved, (int) $variantId)
                    .' · '.($needed > $reserved ? 'Thiếu giữ ' : 'Dư giữ ').$this->quantity($delta, (int) $variantId)
                    .' · Tồn khả dụng hiện tại '.$this->quantity($available->get($variantId, 0), (int) $variantId);
            }
        }
        foreach ($rows->where('inventory.warehouse_id', '!=', $warehouseId) as $row) {
            $variantId = (int) $row->inventory->product_variant_id;
            $details[] = $this->variantLabel($variantId).' · Giữ '.$this->quantity((float) $row->quantity, $variantId)
                .' tại '.$this->warehouseLabel((int) $row->inventory->warehouse_id);
        }
        $transfers = $rows->pluck('received_transfer_id')->filter()->unique();
        $stage = $transfers->isNotEmpty()
            ? 'Đối chiếu giữ hàng sau khi nhận điều chuyển #'.$transfers->implode(', #')
            : 'Đối chiếu giữ hàng đã đóng';

        return $this->packingContext($order, $itemId, $warehouseId, $packingDate).' '."\n".$stage.":\n".implode("\n", $details)
            ."\nKiểm tra cơ cấu mã/size thực đóng và lượt giữ hàng của đơn. Nếu lệch kho, kiểm tra phiếu nhận điều chuyển.";
    }

    private function packingContext(Order $order, int $itemId, int $warehouseId, ?string $packingDate): string
    {
        $date = $packingDate ? ' · Ngày đóng '.\Carbon\Carbon::parse($packingDate)->format('d/m/Y') : '';

        return 'Chốt đóng hàng đơn #'.($order->code ?: $order->id).' · '.$this->warehouseLabel($warehouseId)
            .$date.' · Dòng hàng #'.$itemId.'.';
    }

    private function warehouseLabel(int $warehouseId): string
    {
        return Warehouse::query()->whereKey($warehouseId)->value('name') ?: 'Kho #'.$warehouseId;
    }

    private function quantity(float $quantity, int $variantId): string
    {
        $unit = ProductVariant::with('product:id,unit')->find($variantId)?->product?->unit_label;
        $value = rtrim(rtrim(number_format($quantity, 3, ',', '.'), '0'), ',');

        return $value.' '.($unit ? mb_strtolower($unit) : 'đơn vị');
    }

    private function variantLabel(int $variantId): string
    {
        $variant = ProductVariant::with('product:id,name')->find($variantId);
        if (! $variant) {
            return 'biến thể #'.$variantId;
        }

        $parts = array_filter([$variant->product?->name, $variant->name], fn ($value) => trim((string) $value) !== '');
        $label = implode(' - ', array_unique($parts)) ?: 'Biến thể #'.$variantId;

        return $variant->sku ? $label.' (SKU: '.$variant->sku.')' : $label;
    }

}
