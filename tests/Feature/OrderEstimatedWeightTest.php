<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use App\Support\OrderEstimatedLine;
use App\Support\OrderPriceBounds;
use PHPUnit\Framework\TestCase;

class OrderEstimatedWeightTest extends TestCase
{
    public function test_163_items_at_size_2_5_can_be_priced_using_406_kg(): void
    {
        $amounts = OrderEstimatedLine::amounts(163, 406, true, 65000, 2000, 'decrease');
        self::assertSame(63000.0, $amounts['price']);
        self::assertSame(25578000.0, $amounts['total']);
        self::assertSame(26390000.0, $amounts['subtotal']);
        self::assertSame(812000.0, $amounts['discount_total']);
        $item = new OrderItem(['quantity' => 163, 'unit_weight' => 2.5, 'total_weight' => 406, 'is_priced_by_kg' => true]);
        self::assertSame(406.0, $item->display_total_value);
        self::assertSame(2.5, $item->effective_unit_weight);
    }

    public function test_customer_price_adjustments_precede_order_discounts_and_respect_the_floor(): void
    {
        $minimum = OrderPriceBounds::minimum(60000);
        self::assertSame(65000.0, OrderPriceBounds::forCustomer(62000, $minimum, 3000));
        self::assertSame(60000.0, OrderPriceBounds::forCustomer(62000, $minimum, -2000));
        self::assertSame(48000.0, OrderPriceBounds::forCustomer(62000, $minimum, -20000));
        self::assertSame(62000.0, OrderPriceBounds::forCustomer(62000, $minimum, 0));

        $base = OrderPriceBounds::forCustomer(62000, $minimum, -2000);
        $amounts = OrderEstimatedLine::amounts(2, 5, true, $base, 1000, 'decrease');
        self::assertSame(59000.0, $amounts['price']);
        self::assertSame(295000.0, $amounts['total']);
    }

    public function test_piece_pricing_keeps_quantity_as_billing_basis(): void
    {
        $amounts = OrderEstimatedLine::amounts(163, 406, false, 63000, 1000, 'increase');
        self::assertSame(10432000.0, $amounts['total']);
        self::assertSame(-163000.0, $amounts['discount_total']);
        $item = new OrderItem(['quantity' => 163, 'unit_weight' => 2.5, 'total_weight' => 406, 'is_priced_by_kg' => false]);
        self::assertSame(163.0, $item->display_total_value);
    }

    public function test_three_decimal_weight_is_not_rounded_via_unit_weight(): void
    {
        $amounts = OrderEstimatedLine::amounts(163, 406.123, true, 63000, 0, 'decrease');
        self::assertSame(25585749.0, $amounts['total']);
    }

    public function test_older_items_without_total_weight_still_use_size_times_quantity(): void
    {
        $item = new OrderItem(['quantity' => 163, 'unit_weight' => 2.5, 'is_priced_by_kg' => true]);
        self::assertSame(407.5, $item->display_total_value);
    }

    public function test_zero_legacy_weight_falls_back_and_measured_weights_keep_priority(): void
    {
        $item = new OrderItem(['quantity' => 163, 'unit_weight' => 2.5, 'total_weight' => 0, 'is_priced_by_kg' => true]);
        self::assertSame(407.5, $item->display_total_value);
        $item->total_weight = 406;
        $item->packed_weight = 405;
        $item->actual_weight = 404;
        self::assertSame(406.0, $item->displayValueForStage('pending'));
        self::assertSame(405.0, $item->displayValueForStage('packed'));
        self::assertSame(404.0, $item->displayValueForStage('delivered'));
    }
    public function test_accounting_shows_packed_quantity_when_warehouse_quantity_changes_are_allowed(): void
    {
        $order = new Order;
        $order->warehouse_can_adjust = true;
        $item = new OrderItem(['product_id' => 8, 'quantity' => 150, 'packed_quantity' => 145]);

        self::assertSame(145.0, $item->accountingPackedQuantity($order));
        $order->warehouse_product_permissions = [8 => ['quantity' => false], 9 => ['quantity' => true]];
        self::assertNull($item->accountingPackedQuantity($order));

        $item->product_id = 9;
        self::assertSame(145.0, $item->accountingPackedQuantity($order));
        $item->packed_quantity = null;
        self::assertNull($item->accountingPackedQuantity($order));
    }

    public function test_accounting_keeps_factory_delivery_and_pricing_weights_separate(): void
    {
        $order = new Order;
        $order->status = Order::STATUS_APPROVED;
        $item = new OrderItem(['quantity' => 30, 'total_weight' => 82.5, 'actual_weight' => 83.4, 'is_priced_by_kg' => true]);
        self::assertSame(['packed_weight' => null, 'delivered_weight' => null], $item->accountingWeights($order));
        self::assertSame(['packed_weight' => 83.4, 'delivered_weight' => null], $item->accountingWeights($order, true));
        self::assertSame(83.4, $item->reconciliation_pricing_quantity);

        $order->status = Order::STATUS_DELIVERED;
        self::assertSame(['packed_weight' => null, 'delivered_weight' => null], $item->accountingWeights($order, true));
        $item->packed_weight = 83.4;
        $item->delivered_weight = 82.5;
        $item->actual_weight = 82.5;
        self::assertSame(['packed_weight' => 83.4, 'delivered_weight' => 82.5], $item->accountingWeights($order, true));
        self::assertSame(82.5, $item->reconciliation_pricing_quantity);
    }

    public function test_piece_units_ignore_legacy_kg_flag_and_price_by_count(): void
    {
        foreach (['cai', 'cái', 'bo', 'banh'] as $unit) {
            $item = new OrderItem(['quantity' => 3, 'unit_weight' => 2, 'total_weight' => 6, 'is_priced_by_kg' => true]);
            $item->setRelation('product', new \App\Models\Product(['unit' => $unit]));
            self::assertFalse($item->effective_priced_by_kg);
            self::assertSame(3.0, $item->display_total_value);
        }
    }

    public function test_explicit_quantity_pricing_and_kg_pricing_remain_distinct(): void
    {
        $item = new OrderItem(['is_priced_by_kg' => false]);
        $item->setRelation('product', new \App\Models\Product(['unit' => 'con']));
        self::assertFalse($item->effective_priced_by_kg);
        $item->is_priced_by_kg = true;
        self::assertTrue($item->effective_priced_by_kg);
    }

    public function test_packing_uses_bill_weight_instead_of_recalculating_size_times_quantity(): void
    {
        $item = new OrderItem(['quantity' => 43, 'unit_weight' => 2.2, 'total_weight' => 87.5]);
        self::assertSame(87.5, $item->required_packing_weight);
        $item->actual_weight = 90;
        self::assertSame(87.5, $item->required_packing_weight);
        $item->total_weight = null;
        self::assertSame(94.6, $item->required_packing_weight);
    }

}
