<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            $orderIds = DB::table('orders')
                ->whereIn('status', ['approved', 'ready_to_pack', 'packing'])
                ->whereNull('trash_at')
                ->where(fn ($q) => $q->whereNull('is_return_order')->orWhere('is_return_order', false))
                ->where('needs_operational_completion', false)
                ->whereNotNull('delivered_at')
                ->whereExists(fn ($q) => $q->selectRaw('1')->from('accounting_reconciliations as r')
                    ->whereColumn('r.order_id', 'orders.id')
                    ->where('r.status', 'confirmed')
                    ->whereColumn('r.confirmed_at', '>=', 'orders.delivered_at'))
                ->pluck('id');

            if ($orderIds->isEmpty()) {
                return;
            }

            $itemIds = DB::table('order_items')->whereIn('order_id', $orderIds)->pluck('id');
            $inventoryIds = $itemIds->isEmpty()
                ? collect()
                : DB::table('inventory_reservations')
                    ->whereIn('order_item_id', $itemIds)
                    ->pluck('inventory_id')
                    ->unique();

            if ($itemIds->isNotEmpty()) {
                // These orders are already delivered/reconciled. Their stale packing
                // holds must not reduce stock available to active orders.
                DB::table('inventory_reservations')->whereIn('order_item_id', $itemIds)->delete();
            }

            DB::table('orders')->whereIn('id', $orderIds)->update(['status' => 'completed']);

            foreach ($inventoryIds as $inventoryId) {
                $held = (float) DB::table('inventory_reservations')
                    ->where('inventory_id', $inventoryId)
                    ->sum('quantity');
                DB::table('inventories')->where('id', $inventoryId)->update(['reserved_quantity' => $held]);
            }
        });
    }

    public function down(): void
    {
        // Reverting the schema must not reopen delivered orders.
    }
};
