<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Services\CompletedSalesJournalService;
use App\Services\OrderFeeService;
use App\Services\WarehousePackedOrderService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\TestCase;

class OrderEntryFeesTest extends TestCase
{
    private $app;

    protected function setUp(): void
    {
        $this->app = require dirname(__DIR__, 2).'/bootstrap/app.php';
        $this->app->make(Kernel::class)->bootstrap();
    }

    protected function tearDown(): void
    {
        DB::statement('DROP TEMPORARY TABLE IF EXISTS order_fees');
        $this->app->flush();
        restore_error_handler();
        restore_exception_handler();
        parent::tearDown();
    }

    public function test_multiple_charges_and_discounts_survive_packing_and_reconcile_to_journal(): void
    {
        DB::statement('CREATE TEMPORARY TABLE order_fees (
            id BIGINT AUTO_INCREMENT PRIMARY KEY, order_id BIGINT, fee_code VARCHAR(80),
            fee_name VARCHAR(150), direction VARCHAR(20), calculation_type VARCHAR(20),
            amount DECIMAL(15,2), base_amount DECIMAL(15,2), rate DECIMAL(15,2),
            created_at TIMESTAMP NULL, updated_at TIMESTAMP NULL, UNIQUE (order_id,fee_code))');
        $order = (new Order)->forceFill([
            'id' => 42, 'created_at' => now(), 'order_discount' => 100000, 'extra_discount_total' => 100000,
            'charge_vat' => true, 'vat_percent' => 8, 'vat_amount' => 72000,
            'collect_customer_shipping_fee' => true, 'customer_shipping_fee' => 20000,
            'charge_shipping_fee' => false, 'shipping_fee' => 20000,
        ]);
        $item = new OrderItem(['quantity' => 10, 'price' => 100000, 'is_priced_by_kg' => false]);
        $item->setRelation('variant', null)->setRelation('product', new Product(['name' => 'Hàng mẫu']));
        $order->setRelation('items', new Collection([$item]))->setRelation('customer', null)
            ->setRelation('user', null)->setRelation('adjustments', collect());

        $input = ['manual_fees' => [
            1 => ['name' => 'Bốc xếp', 'direction' => 'charge', 'amount' => '30000'],
            3 => ['name' => 'Khách thân thiết', 'direction' => 'discount', 'amount' => '15000'],
        ]];
        $validated = Validator::make($input, OrderFeeService::ENTRY_RULES)->validate();
        $rows = app(OrderFeeService::class)->manualRows($validated['manual_fees'], 900000);
        $order->additionalFees()->createMany($rows);
        self::assertSame(15000.0, OrderFeeService::net($order->additionalFees));
        $summary = app(WarehousePackedOrderService::class)->summary($order);
        self::assertSame(1007000.0, $summary['total']);
        $journal = app(CompletedSalesJournalService::class);
        $entries = (new \ReflectionMethod($journal, 'rowsForOrder'))->invoke($journal, $order);
        self::assertSame(-15000.0, $entries->firstWhere('unit', 'Khách thân thiết')->total_amount);
        self::assertSame($summary['total'], $entries->sum('total_amount'));
    }

    public function test_invalid_fee_inputs_are_rejected(): void
    {
        $fee = ['name' => 'Bốc xếp', 'direction' => 'charge', 'amount' => 10000];
        foreach ([['amount' => -10], ['amount' => 0], ['amount' => 1.5], ['direction' => 'other'], ['name' => ' '], ['fee_code' => 'vat']] as $invalid) {
            self::assertTrue(Validator::make(['manual_fees' => [$invalid + $fee]], OrderFeeService::ENTRY_RULES)->fails());
        }
        self::assertSame(0.0, OrderFeeService::net([]));
    }
}
