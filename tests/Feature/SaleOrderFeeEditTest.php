<?php
namespace Tests\Feature;

use App\Models\{Order, OrderItem, ProductVariant};
use App\Services\SaleOrderFeeEditService;
use PHPUnit\Framework\TestCase;

class SaleOrderFeeEditTest extends TestCase
{
    private function fixture(string $status = 'approved'): array
    {
        $order = new Order(['status' => $status, 'customer_id' => 5, 'order_discount' => 0, 'warehouse_can_adjust' => false]);
        $item = new OrderItem(['product_id' => 3, 'product_variant_id' => 10, 'quantity' => 20, 'price' => 64000, 'total_weight' => 52, 'actual_weight' => 53, 'packed_weight' => 53]);
        $order->setRelation('items', collect([$item]));
        $variant = new ProductVariant(['id' => 10, 'product_id' => 3, 'size' => 2.6]);
        $variant->setRelation('latestPriceRule', (object) ['price' => 65000]);
        return [$order, collect([10 => $variant]), ['customer_id' => '5', 'order_discount' => '0', 'order_discount_type' => 'decrease', 'items' => [['variant_id' => 10, 'quantity' => 20]], 'item_discount' => [10 => 1000], 'charge_vat' => 1, 'vat_percent' => 8, 'collect_customer_shipping_fee' => 1, 'customer_shipping_fee' => 170000]];
    }

    public function test_fee_edit_only_allowed_before_warehouse_acceptance(): void
    {
        foreach (['approved', 'ready_to_pack', 'packing', 'packed', 'packed_waiting_pickup', 'delivering', 'delivered'] as $status) {
            [$order, $variants, $input] = $this->fixture($status);
            $input += ['warehouse_note' => 'Đóng riêng', 'vat_unit' => 'fixed'];
            $input['warehouse_product_permissions'] = [3 => ['quantity' => '0', 'sizes' => ['2.60']]];
            self::assertSame(in_array($status, ['approved', 'ready_to_pack'], true), (new SaleOrderFeeEditService)->isFeeOnlyEdit($order, $input, $variants));
        }
    }

    public function test_sale_actions_follow_warehouse_acceptance_and_undo(): void
    {
        $order = new Order(['status' => 'ready_to_pack']);
        $order->setRelation('histories', collect());
        self::assertTrue($order->canBeCancelled());
        self::assertTrue($order->canBeDirectlyEditedByOwner());
        $order->histories->push((object) ['id' => 1, 'action' => 'start_packing']);
        self::assertFalse($order->canBeCancelled());
        self::assertFalse($order->canBeDirectlyEditedByOwner());
        $order->status = 'cancelled';
        self::assertFalse($order->canTrashByOwner());
        $order->histories->push((object) ['id' => 2, 'action' => 'undo_start_packing']);
        self::assertTrue($order->canTrashByOwner());
        $order->status = 'ready_to_pack';
        self::assertTrue($order->canBeCancelled());
        self::assertTrue($order->canBeDirectlyEditedByOwner());
        $order->copied_from_order_id = 10;
        foreach (['packing','packed','packed_waiting_pickup','picked_up','shipping','in_delivery','delivering','delivered','completed'] as $status) {
            $order->status = $status;
            self::assertFalse($order->canBeCancelled());
            self::assertFalse($order->canBeDirectlyEditedByOwner());
            self::assertFalse($order->canTrashByOwner());
        }
        $order->status = 'packing';
        self::assertTrue($order->canBeCancelled(true));
    }

    public function test_goods_price_weight_policy_and_recipient_changes_do_not_bypass_workflow(): void
    {
        [$order, $variants, $input] = $this->fixture();
        $changes = [
            ['items' => [['variant_id' => 10, 'quantity' => 21]]],
            ['items' => [['variant_id' => 10, 'quantity' => 20], ['variant_id' => 11, 'quantity' => 1]]],
            ['items' => [['variant_id' => 10, 'quantity' => 20], ['variant_id' => 10, 'quantity' => 20]]],
            ['item_discount' => [10 => 2000]], ['item_total_weight' => [10 => 55]],
            ['recipient_address' => 'Địa chỉ mới'],
            ['warehouse_product_permissions' => [3 => ['quantity' => '1', 'sizes' => [2.6]]]],
            ['warehouse_product_permissions' => [3 => ['quantity' => '0', 'sizes' => [2.6, 2.7]]]],
        ];
        foreach ($changes as $change) self::assertFalse((new SaleOrderFeeEditService)->isFeeOnlyEdit($order, array_replace($input, $change), $variants));
    }
    public function test_fee_totals_preserve_weights_status_and_payment_balance(): void
    {
        $order = new class extends Order {
            public function save(array $options = []) { return true; }
            public function transactions() {
                return new class {
                    private string $type;
                    public function where($key, $value) { $this->type = $value; return $this; }
                    public function sum($column) { return $this->type === 'payment' ? 1000000 : 100000; }
                };
            }
        };
        $order->forceFill(['status' => 'packed', 'total' => 3392000, 'extra_discount_total' => 0, 'vat_amount' => 0, 'collect_customer_shipping_fee' => false]);
        $item = new OrderItem(['product_variant_id' => 10, 'quantity' => 20, 'total' => 3392000, 'total_weight' => 52, 'actual_weight' => 53, 'packed_weight' => 53]);
        $order->setRelation('items', collect([$item]));
        (new SaleOrderFeeEditService)->updateFees($order, ['charge_vat' => 1, 'vat_percent' => 8, 'collect_customer_shipping_fee' => 1, 'customer_shipping_fee' => 170000]);
        self::assertEquals(271360, $order->vat_amount);
        self::assertEquals(3833360, $order->total);
        self::assertEquals(2933360, $order->amount_due);
        self::assertSame('packed', $order->status);
        self::assertEquals(53, $item->actual_weight);
        self::assertEquals(53, $item->packed_weight);
        self::assertEquals(52, $item->total_weight);
        (new SaleOrderFeeEditService)->updateFees($order, ['charge_vat' => 0, 'collect_customer_shipping_fee' => 0]);
        self::assertEquals(3392000, $order->total);
        self::assertEquals(2492000, $order->amount_due);
        $order->delivery_time_note = 'Gọi trước khi giao';
        $service = new SaleOrderFeeEditService;
        $fees = ['charge_vat' => 1, 'vat_unit' => 'fixed', 'vat_percent' => 50000,
            'remove_foam_fee' => true, 'collect_customer_shipping_fee' => 0, 'charge_foam_box_fee' => 1, 'foam_box_price' => 20000, 'warehouse_note' => 'Đóng riêng'];
        $service->updateFees($order, $fees);
        $service->updateFees($order, $fees);
        self::assertFalse($order->charge_foam_box_fee);
        self::assertEquals(3442000, $order->total);
        self::assertEquals(2542000, $order->amount_due);
        self::assertSame('Đóng riêng', $order->warehouse_note);
        $service->updateFees($order, ['charge_vat' => 0, 'charge_foam_box_fee' => 0, 'warehouse_note' => null]);
        self::assertNull($order->warehouse_note);
        self::assertSame('Gọi trước khi giao', $order->delivery_time_note);
        self::assertEquals(3392000, $order->total);
        self::assertSame('packed', $order->status);
    }

    public function test_fee_only_order_observer_changes_do_not_create_warehouse_confirmation(): void
    {
        $service = new class extends \App\Services\WarehouseSaleChangeService {
            public array $recorded = [];
            public function shouldTrack(Order $order): bool { return true; }
            public function record(Order $order, string $note): void { $this->recorded[] = $note; }
        };
        $order = new Order(['status' => 'packed', 'vat_amount' => 0, 'total' => 100]);
        $order->syncOriginal();
        $order->vat_amount = 8;
        $order->total = 108;
        $order->syncChanges();
        $service->recordOrderChanges($order);
        self::assertCount(0, $service->recorded);
        $order->recipient_address = 'Địa chỉ mới';
        $order->syncChanges();
        $service->recordOrderChanges($order);
        self::assertCount(1, $service->recorded);
    }
}
