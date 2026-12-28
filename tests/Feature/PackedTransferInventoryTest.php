<?php
namespace Tests\Feature;

use App\Models\{Inventory, InventoryDocument, InventoryReservation, Order, OrderItem, User, WarehouseTransfer};
use App\Http\Controllers\ShipperDashboardController;
use App\Services\PackedInventoryService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};
use PHPUnit\Framework\TestCase;

class PackedTransferInventoryTest extends TestCase
{
    private $app;
    private array $tables = ['inventories', 'inventory_reservations', 'inventory_movements', 'product_variants', 'products', 'warehouses'];
    protected function setUp(): void
    {
        parent::setUp();
        $this->app = require dirname(__DIR__, 2).'/bootstrap/app.php';
        $this->app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        // MySQL temporary tables shadow real tables only on this connection.
        foreach ($this->tables as $name) Schema::create($name, function (Blueprint $t) use ($name) {
            $t->temporary(); $t->id(); $t->timestamps();
            if ($name === 'inventories') {
                $t->integer('warehouse_id'); $t->integer('product_variant_id');
                $t->double('quantity'); $t->double('reserved_quantity')->default(0);
            } elseif ($name === 'inventory_reservations') {
                $t->integer('order_item_id'); $t->integer('inventory_id'); $t->double('quantity');
                $t->unsignedBigInteger('received_transfer_id')->nullable(); $t->timestamp('reserved_at')->nullable(); $t->timestamp('packed_at')->nullable(); $t->double('packed_weight_kg')->nullable();
            } elseif ($name === 'inventory_movements') {
                $t->integer('inventory_id'); $t->double('quantity'); $t->string('type');
                $t->string('reference_type'); $t->integer('reference_id'); $t->integer('user_id')->nullable();
            } elseif ($name === 'product_variants') {
                $t->double('stock')->default(0); $t->integer('product_id'); $t->string('name'); $t->string('sku');
            } else {
                $t->string('name');
                if ($name === 'products') $t->string('unit');
            }
        });
        DB::table('products')->insert(['id'=>1,'name'=>'Vịt nguyên con','unit'=>'con']);
        DB::table('product_variants')->insert(['id'=>1,'stock'=>10,'product_id'=>1,'name'=>'Size 2,4','sku'=>'VIT-24']);
        DB::table('warehouses')->insert([['id'=>1,'name'=>'Kho Chiến Lược'],['id'=>2,'name'=>'Kho Long An']]);
        DB::table('inventories')->insert([
            ['id'=>1,'warehouse_id'=>1,'product_variant_id'=>1,'quantity'=>5,'reserved_quantity'=>5],
            ['id'=>2,'warehouse_id'=>2,'product_variant_id'=>1,'quantity'=>5,'reserved_quantity'=>0],
        ]);
        DB::table('inventory_reservations')->insert(['inventory_id'=>1,'order_item_id'=>10,'quantity'=>5,'packed_at'=>now()]);
        $user = new User; $user->id=7; auth()->setUser($user);
    }
    protected function tearDown(): void
    {
        foreach ($this->tables as $table) DB::statement('DROP TEMPORARY TABLE IF EXISTS `'.$table.'`');
        $this->app->flush(); restore_error_handler(); restore_exception_handler(); parent::tearDown();
    }
    public function test_delivered_reconciled_order_is_restored_and_cannot_reenter_packing(): void
    {
        foreach ([
            'orders' => 'status varchar(60), delivered_at datetime, trash_at datetime, is_return_order tinyint, needs_operational_completion tinyint default 0, amount_due decimal',
            'accounting_reconciliations' => 'order_id int, status varchar(60), confirmed_at datetime',
            'order_items' => 'order_id int',
        ] as $table => $columns) {
            DB::statement("CREATE TEMPORARY TABLE $table (id BIGINT AUTO_INCREMENT PRIMARY KEY, created_at datetime, updated_at datetime, $columns)");
            $this->tables[] = $table;
        }
        foreach ([1, 2, 3, 4, 5] as $id) {
            DB::table('orders')->insert(['id' => $id, 'status' => 'approved', 'amount_due' => 4494800,
                'delivered_at' => $id === 3 ? null : '2026-09-14 13:21:34', 'needs_operational_completion' => $id === 4,
                'is_return_order' => $id === 5]);
            DB::table('accounting_reconciliations')->insert(['order_id' => $id, 'status' => $id === 2 ? 'pending' : 'confirmed',
                'confirmed_at' => '2026-09-14 15:10:32']);
        }
        DB::table('orders')->insert(['id' => 6, 'status' => 'completed', 'delivered_at' => '2026-09-14 13:21:34',
            'needs_operational_completion' => false, 'is_return_order' => false]);
        DB::table('accounting_reconciliations')->insert(['order_id' => 6, 'status' => 'confirmed',
            'confirmed_at' => '2026-09-14 15:10:32']);
        DB::table('order_items')->insert(['id' => 1849, 'order_id' => 1]);
        DB::table('order_items')->insert(['id' => 1850, 'order_id' => 6]);
        DB::table('inventories')->insert([
            'id' => 7, 'warehouse_id' => 1, 'product_variant_id' => 1,
            'quantity' => 24, 'reserved_quantity' => 24,
        ]);
        DB::table('inventory_reservations')->delete();
        DB::table('inventory_reservations')->insert(['order_item_id' => 1849, 'inventory_id' => 7, 'quantity' => 24]);
        DB::table('inventory_reservations')->insert(['order_item_id' => 1850, 'inventory_id' => 7, 'quantity' => 24]);
        $order = Order::findOrFail(1);
        try {
            app(\App\Services\PackedOrderWorkflow::class)->assertCanStart($order);
            self::fail('Reconciled order accepted for packing');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) {
            self::assertSame(422, $error->getStatusCode());
        }
        $migration = require database_path('migrations/2026_12_24_100000_restore_completed_status_for_reconciled_packing_orders.php');
        $migration->up();
        $migration->up();
        $cleanupMigration = require database_path('migrations/2026_12_24_100001_release_reconciled_completed_order_reservations.php');
        $cleanupMigration->up();
        self::assertSame(['completed', 'approved', 'approved', 'approved', 'approved'], DB::table('orders')->whereIn('id', [1, 2, 3, 4, 5])->orderBy('id')->pluck('status')->all());
        self::assertSame(4494800, (int) $order->refresh()->amount_due);
        self::assertSame(0, DB::table('inventory_reservations')->count());
        self::assertSame(0, (int) DB::table('inventories')->where('id', 7)->value('reserved_quantity'));
        self::assertFalse(Order::findOrFail(2)->packingClosedByAccounting());
        self::assertFalse(Order::findOrFail(4)->packingClosedByAccounting());
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $order->update(['status' => Order::STATUS_APPROVED]);
    }

    public function test_bag_counts_depend_on_product_unit_and_ignore_old_piece_counts(): void
    {
        $order = new Order(['package_count' => 8]);
        $items = collect(['kg', 'bo', 'con', 'cai', 'Cái'])->map(function ($unit) {
            $item = new OrderItem(['package_count' => 2]);
            $item->setRelation('product', new \App\Models\Product(['unit' => $unit]));

            return $item;
        });
        $order->setRelation('items', $items);
        self::assertSame([true, true, true, false, false], $items->map->usesBagCount()->all());
        self::assertSame(6, $order->packingBagCount());
        $order->setRelation('items', $items->slice(3));
        self::assertNull($order->packingBagCount());
    }

    public function test_packing_saves_bags_per_line_and_the_delivery_note_total(): void
    {
        foreach ([
            'orders' => 'status varchar(60), code varchar(60), package_count int, packing_specification text',
            'order_items' => 'order_id int, product_id int default 1, package_count int',
            'order_histories' => 'order_id int, action varchar(80), role varchar(60), user_id int, status_before varchar(60), status_after varchar(60), note text, source varchar(60)',
        ] as $table => $columns) {
            DB::statement("CREATE TEMPORARY TABLE $table (id BIGINT AUTO_INCREMENT PRIMARY KEY, created_at datetime, updated_at datetime, $columns)");
            $this->tables[] = $table;
        }
        auth()->user()->setRelation('roles', collect());
        DB::table('orders')->insert(['id' => 1, 'status' => 'packing', 'code' => 'TEST']);
        DB::table('order_items')->insert(['id' => 10, 'order_id' => 1]);
        $save = function ($counts, $total = null, $partial = false) {
            $request = \Illuminate\Http\Request::create('/', 'POST', [
                'packing_details' => 1, 'partial_bags' => (int) $partial, 'item_package_counts' => $counts, 'package_count' => $total,
            ], [], [], ['HTTP_ACCEPT' => 'application/json']);
            return Order::withoutEvents(fn () => app(\App\Http\Controllers\WarehouseDashboardController::class)
                ->updateLogistics($request, Order::findOrFail(1))->getData(true)['order']['package_count']);
        };
        self::assertSame(4, $save([10 => '4']));
        self::assertSame(4, OrderItem::findOrFail(10)->package_count);
        DB::table('order_items')->insert(['id' => 11, 'order_id' => 1]);
        self::assertSame(5, $save([11 => '1'], partial: true));
        self::assertSame(4, OrderItem::findOrFail(10)->package_count);
        self::assertSame(3, $save([10 => '2'], partial: true));
        self::assertSame(1, OrderItem::findOrFail(11)->package_count);
        self::assertSame(7, $save([10 => '4', 11 => '3']));
        self::assertSame(7, Order::findOrFail(1)->package_count);
        self::assertSame(5, $save([10 => null, 11 => null], 5));
        self::assertNull(OrderItem::findOrFail(10)->package_count);

        DB::table('products')->insert(['id' => 2, 'name' => 'Thùng xốp', 'unit' => 'cai']);
        DB::table('order_items')->where('id', 11)->update(['product_id' => 2, 'package_count' => 1]);
        self::assertSame(4, $save([10 => '4'], partial: true));
        self::assertSame(4, Order::findOrFail(1)->packingBagCount());
        try {
            $save([11 => '3'], partial: true);
            self::fail('Piece products cannot be packed by bag.');
        } catch (\Illuminate\Validation\ValidationException $error) {
            self::assertArrayHasKey('item_package_counts', $error->errors());
        }
        DB::table('order_items')->where('id', 10)->delete();
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $save([11 => '1'], partial: true);
    }

    public function test_received_order_requires_explicit_admin_reopening_and_records_both_specifications(): void
    {
        foreach ([
            'orders' => 'status varchar(60), delivery_status varchar(60), warehouse_id int, skip_auto_cancel tinyint, packing_specification text, trash_at datetime',
            'order_items' => 'order_id int, product_id int, product_variant_id int, quantity int, packed_weight decimal',
            'order_item_packing_size_allocations' => 'order_item_id int',
            'order_histories' => 'order_id int, action varchar(80), role varchar(60), user_id int, status_before varchar(60), status_after varchar(60), note text, source varchar(60)',
            'accounting_reconciliations' => 'order_id int, status varchar(60)',
            'warehouse_transfers' => 'order_id int, source_warehouse_id int, target_warehouse_id int, status varchar(60), import_document_id int, received_by int, received_at datetime, received_weights text, received_total_weight double, packed_total_weight double, weight_loss double, note text',
            'inventory_documents' => 'type varchar(50), document_date date, warehouse_id int, notes text, shipping_fee double, user_id int',
            'inventory_document_items' => 'inventory_document_id int, product_variant_id int, quantity int, unit_cost double',
        ] as $table => $columns) {
            DB::statement("CREATE TEMPORARY TABLE $table (id BIGINT AUTO_INCREMENT PRIMARY KEY, created_at datetime, updated_at datetime, $columns)");
            $this->tables[] = $table;
        }
        DB::table('orders')->insert(['id'=>1, 'warehouse_id'=>1, 'status'=>Order::STATUS_PACKING, 'skip_auto_cancel'=>1, 'packing_specification'=>'5 con/bọc']);
        DB::table('order_items')->insert(['id'=>10, 'order_id'=>1, 'product_id'=>1, 'product_variant_id'=>1, 'quantity'=>5, 'packed_weight'=>12]);
        DB::table('warehouse_transfers')->insert(['id'=>9, 'order_id'=>1, 'source_warehouse_id'=>1, 'target_warehouse_id'=>2,
            'status'=>WarehouseTransfer::STATUS_DELIVERED_WAITING_RECEIVE, 'packed_total_weight'=>12]);
        Order::withoutEvents(function () {
            $workflow = app(\App\Services\PackedOrderWorkflow::class);
            $order = Order::findOrFail(1);
            auth()->user()->warehouse_id = 2;
            $request = \Illuminate\Http\Request::create('/', 'POST', [
                'item_weights' => [['order_item_id'=>10, 'received_weight'=>12]],
            ], [], [], ['HTTP_ACCEPT'=>'application/json']);
            $controller = app(\App\Http\Controllers\WarehouseDashboardController::class);
            $response = $controller->confirmTransferReceipt($request, WarehouseTransfer::findOrFail(9));
            self::assertSame(200, $response->getStatusCode(), $response->getContent());
            self::assertSame(422, $controller->confirmTransferReceipt($request, WarehouseTransfer::findOrFail(9))->getStatusCode());
            self::assertSame(1, DB::table('inventory_documents')->count());
            self::assertSame(Order::STATUS_READY_TO_SHIP, $order->refresh()->status);
            self::assertEquals(2, $order->warehouse_id);
            $note = $order->histories()->first()->note;
            self::assertStringContainsString('Kho Chiến Lược', $note);
            self::assertStringContainsString('Kho Long An', $note);
            $actor = auth()->user();
            $actor->setRelation('roles', collect([(object)['name'=>'warehouse']]));
            try {
                $workflow->reopen($order, $actor, 'Đổi quy cách');
                self::fail('Kho không được tự mở lại đơn.');
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                self::assertSame(403, $e->getStatusCode());
            }
            try {
                $workflow->assertCanStart($order);
                self::fail('Không được nhận đóng lại trực tiếp.');
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                self::assertSame(422, $e->getStatusCode());
            }
            $actor->setRelation('roles', collect([(object)['name'=>'admin']]));
            foreach (['in_transit', 'delivering', 'missing_reason'] as $case) {
                DB::table('orders')->where('id', 1)->update(['delivery_status'=>$case === 'delivering' ? 'delivering' : null]);
                DB::table('warehouse_transfers')->where('id', 9)->update([
                    'status'=>$case === 'in_transit' ? WarehouseTransfer::STATUS_IN_TRANSIT : WarehouseTransfer::STATUS_RECEIVED_COMPLETED,
                ]);
                try {
                    $workflow->reopen($order, $actor, $case === 'missing_reason' ? ' ' : 'Đổi quy cách');
                    self::fail('Không được mở lại đơn trong trường hợp '.$case);
                } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                    self::assertSame(422, $e->getStatusCode());
                }
                self::assertSame(Order::STATUS_READY_TO_SHIP, $order->refresh()->status);
                self::assertSame(1, $order->histories()->count());
            }
            $workflow->reopen($order, $actor, 'Đổi quy cách');
            self::assertSame(Order::STATUS_PACKING, $order->refresh()->status);
            $entry = $order->histories()->latest('id')->first();
            self::assertStringContainsString('5 con/bọc', $entry->note);
            self::assertStringContainsString('Đổi quy cách', $entry->note);
            $order->packing_specification = '1 con/bọc';
            $after = $workflow->completionNote($order);
            self::assertStringContainsString('lần mở #'.$entry->id, $after);
            self::assertStringContainsString('1 con/bọc', $after);
        });
    }
    private function order(): Order
    {
        $o = new Order(['status'=>'packed','warehouse_id'=>2]); $o->id=1;
        $i = new OrderItem(['product_variant_id'=>1,'quantity'=>5,'packed_weight'=>12]); $i->id=10;
        $o->setRelation('items',collect([$i])); return $o;
    }
    private function receive(Order $o, ?int $exportId=null): void
    {
        $t = new WarehouseTransfer(['source_warehouse_id'=>1,'target_warehouse_id'=>2,'export_document_id'=>$exportId]); $t->id=9;
        DB::transaction(fn()=>(new PackedInventoryService)->receiveTransfer($o,$t));
    }
    public function test_mobile_pickup_payload_keeps_transfer_and_packing_blocked(): void
    {
        $order = $this->order();
        $order->shipper_id = 7;
        $order->pickup_schedule_action = 'schedule_confirmed';
        $controller = new \App\Http\Controllers\Api\Mobile\ShipperApiController;
        $attach = new \ReflectionMethod($controller, 'attachPickupStatus');
        foreach ([
            ['approved', false, false],
            ['packing', false, false],
            ['packed', true, false],
            ['packed_waiting_pickup', false, true],
        ] as [$status, $transfer, $allowed]) {
            $order->status = $status;
            $order->pickup_transfer_pending = $transfer;
            $attach->invoke($controller, collect([$order]));
            self::assertSame($allowed, $order->can_accept_pickup);
            self::assertSame($transfer, $order->pickup_in_transfer);
        }
    }

    public function test_pickup_reason_distinguishes_packing_overdue_and_revoked_schedules(): void
    {
        $pickup = new \App\Services\ShipperPickupStatus;
        $order = $this->order();
        $order->shipper_id = 7;
        $order->status = Order::STATUS_PACKING;
        self::assertStringContainsString('Kho đang đóng hàng', $pickup->issue($order));
        self::assertFalse($pickup->canAccept($order));

        $order->status = Order::STATUS_OVERDUE_DELIVERY;
        self::assertStringContainsString('Quá giờ giao hàng', $pickup->issue($order));
        self::assertFalse($pickup->canAccept($order));

        $order->status = Order::STATUS_READY_TO_SHIP;
        $order->pickup_schedule_action = 'schedule_revoked';
        self::assertStringContainsString('thu hồi', $pickup->issue($order));
        self::assertFalse($pickup->canAccept($order));

        $order->pickup_schedule_action = 'schedule_confirmed';
        $order->pickup_latest_failure = 'shipper_pickup_stock_failed';
        self::assertStringContainsString('thiếu tồn kho', $pickup->issue($order));
        self::assertTrue($pickup->canAccept($order));

        $order->pickup_transfer_pending = true;
        self::assertStringContainsString('điều chuyển kho', $pickup->issue($order));
        self::assertFalse($pickup->canAccept($order));
    }

    public function test_legacy_reserved_transfer_is_moved_once_and_can_be_picked_up(): void
    {
        $o=$this->order(); $this->receive($o);
        self::assertEquals(0,Inventory::find(1)->quantity);
        self::assertEquals(5,Inventory::find(2)->reserved_quantity);
        self::assertNotNull(InventoryReservation::first()->packed_at);
        $doc=new InventoryDocument; $doc->id=99;
        DB::transaction(fn()=>(new \ReflectionMethod(ShipperDashboardController::class,'deductStockForAcceptedOrderItem'))->invoke(new ShipperDashboardController,$o,$doc,$o->items->first(),2));
        self::assertEquals(0,Inventory::find(2)->quantity);
        self::assertSame(0,InventoryReservation::count());
        self::assertEquals(-5,DB::table('inventory_movements')->where('reference_type',InventoryDocument::class)->sum('quantity'));
    }
    public function test_already_exported_legacy_reservation_does_not_deduct_source_twice(): void
    {
        DB::table('inventories')->where('id',1)->update(['quantity'=>0]);
        DB::table('inventory_movements')->insert(['inventory_id'=>1,'quantity'=>-5,'type'=>'export','reference_type'=>InventoryDocument::class,'reference_id'=>99]);
        $this->receive($this->order(),99);
        self::assertEquals(0,Inventory::find(1)->quantity);
        self::assertEquals(5,Inventory::find(2)->reserved_quantity);
        self::assertSame(1,DB::table('inventory_movements')->count());
    }
    public function test_new_transfer_without_source_reservation_still_seals_received_goods(): void
    {
        DB::table('inventory_reservations')->delete();
        $this->receive($this->order());
        self::assertEquals(5,Inventory::find(2)->reserved_quantity);
        self::assertNotNull(InventoryReservation::first()->packed_at);
    }
    public function test_adjustment_cannot_take_packed_goods(): void
    {
        $this->expectException(\RuntimeException::class);
        Inventory::find(1)->update(['quantity'=>4]);
    }
    public function test_transfer_pickup_uses_own_reservation_when_available_stock_is_zero(): void
    {
        $o=$this->order(); $doc=new InventoryDocument; $doc->id=99;
        DB::transaction(fn()=>(new \ReflectionMethod(ShipperDashboardController::class,'deductStockForWarehouseTransferItem'))->invoke(new ShipperDashboardController,$o,$doc,$o->items->first(),1));
        self::assertEquals(0,Inventory::find(1)->quantity);
        self::assertEquals(0,Inventory::find(1)->reserved_quantity);
        self::assertSame(0,InventoryReservation::count());
    }
    public function test_cancel_releases_packed_goods_without_increasing_physical_stock(): void
    {
        DB::transaction(fn()=>(new \ReflectionMethod(\App\Http\Controllers\OrderController::class,'releaseReservedStockForOrder'))->invoke(new \App\Http\Controllers\OrderController,$this->order()));
        self::assertEquals(5,Inventory::find(1)->quantity);
        self::assertEquals(0,Inventory::find(1)->reserved_quantity);
        self::assertSame(0,InventoryReservation::count());
    }
    public function test_pickup_keeps_other_orders_packed_goods_untouched(): void
    {
        DB::table('inventories')->where('id',1)->update(['quantity'=>8,'reserved_quantity'=>8]);
        DB::table('inventory_reservations')->insert(['inventory_id'=>1,'order_item_id'=>11,'quantity'=>3,'packed_at'=>now()]);
        $o=$this->order(); $doc=new InventoryDocument; $doc->id=99;
        DB::transaction(fn()=>(new \ReflectionMethod(ShipperDashboardController::class,'deductStockForWarehouseTransferItem'))->invoke(new ShipperDashboardController,$o,$doc,$o->items->first(),1));
        self::assertEquals(3,Inventory::find(1)->quantity);
        self::assertEquals(3,Inventory::find(1)->reserved_quantity);
        self::assertEquals(3,InventoryReservation::where('order_item_id',11)->sum('quantity'));
    }
    public function test_insufficient_legacy_source_rolls_back_instead_of_inventing_stock(): void
    {
        DB::table('inventories')->where('id',1)->update(['quantity'=>2]);
        try {
            $this->receive($this->order());
            self::fail('Invalid legacy source accepted');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Tồn kho gửi không đủ',$e->getMessage());
        }
        self::assertEquals(2,Inventory::find(1)->quantity);
        self::assertEquals(5,InventoryReservation::where('inventory_id',1)->sum('quantity'));
        self::assertEquals(0,Inventory::find(2)->reserved_quantity);
    }

    public function test_sealing_rejects_existing_over_reservation(): void
    {
        DB::table('inventories')->where('id',1)->update(['quantity'=>2]);
        $o=$this->order(); $o->items->first()->setRelation('packingSizeAllocations',collect());
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Tồn thực tế 2 con · Tổng đang giữ cho các đơn 5 con · Thiếu 3 con');
        DB::transaction(fn()=>(new PackedInventoryService)->seal($o,1));
    }
    public function test_sealing_identifies_transferred_hold_at_wrong_warehouse(): void
    {
        DB::table('inventory_reservations')->where('order_item_id', 10)->update([
            'inventory_id' => 2, 'quantity' => 3, 'received_transfer_id' => 9,
        ]);
        $order = $this->order();
        $order->code = 'ORD-TEST';
        $order->items->first()->setRelation('packingSizeAllocations', collect());

        try {
            DB::transaction(fn () => (new PackedInventoryService)->seal($order, 1, '2026-11-26'));
            self::fail('Expected the sealed transfer mismatch to block completion.');
        } catch (\RuntimeException $error) {
            $message = $error->getMessage();
            foreach (['ORD-TEST', 'Kho Chiến Lược', '26/11/2026', 'nhận điều chuyển #9', 'VIT-24',
                'Cần 5 con', 'Giữ tại kho đóng 0 con', 'Thiếu giữ 5 con', 'Tồn khả dụng hiện tại 5 con',
                'Giữ 3 con tại Kho Long An'] as $fragment) {
                self::assertStringContainsString($fragment, $message);
            }
        }
        self::assertEquals(3, InventoryReservation::where('order_item_id', 10)->sole()->quantity);
    }

    public function test_sealing_explains_available_stock_shortage_before_holding_items(): void
    {
        DB::table('inventories')->where('id', 1)->update(['quantity' => 2]);
        DB::table('inventory_reservations')->where('order_item_id', 10)->update(['quantity' => 1, 'packed_at' => null]);
        $order = $this->order();
        $order->items->first()->setRelation('packingSizeAllocations', collect());

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Cần 5 con · Có thể giữ 2 con · Thiếu 3 con');
        DB::transaction(fn () => (new PackedInventoryService)->seal($order, 1));
    }

    public function test_sealing_rebuilds_stale_unpacked_holds_without_changing_physical_stock(): void
    {
        DB::table('inventories')->where('id', 1)->update(['quantity' => 35, 'reserved_quantity' => 28]);
        DB::table('inventories')->where('id', 2)->update(['quantity' => 20, 'reserved_quantity' => 10]);
        DB::table('inventory_reservations')->where('order_item_id', 10)->update(['quantity' => 25, 'packed_at' => null]);
        DB::table('inventory_reservations')->insert([
            ['inventory_id' => 1, 'order_item_id' => 11, 'quantity' => 3, 'packed_at' => now()],
            ['inventory_id' => 2, 'order_item_id' => 10, 'quantity' => 10, 'packed_at' => null],
        ]);
        $order = $this->order();
        $order->items->first()->setRelation('packingSizeAllocations', collect());

        DB::transaction(fn () => (new PackedInventoryService)->seal($order, 1));

        $orderHold = InventoryReservation::where('order_item_id', 10)->sole();
        self::assertEquals(1, $orderHold->inventory_id);
        self::assertEquals(5, $orderHold->quantity);
        self::assertEquals(12, $orderHold->packed_weight_kg);
        self::assertEquals(8, Inventory::find(1)->reserved_quantity);
        self::assertEquals(0, Inventory::find(2)->reserved_quantity);
        self::assertEquals(35, Inventory::find(1)->quantity);
        self::assertEquals(20, Inventory::find(2)->quantity);
        self::assertEquals(3, InventoryReservation::where('order_item_id', 11)->sum('quantity'));
    }

    public function test_sealing_preserves_packed_weight_and_refreshes_reserved_total(): void
    {
        DB::table('inventories')->where('id',1)->update(['reserved_quantity'=>0]);
        $o=$this->order(); $o->items->first()->setRelation('packingSizeAllocations',collect());
        DB::transaction(fn()=>(new PackedInventoryService)->seal($o,1));
        self::assertEquals(5,Inventory::find(1)->reserved_quantity);
        self::assertEquals(12,InventoryReservation::first()->packed_weight_kg);
        self::assertNotNull(InventoryReservation::first()->packed_at);
    }

    public function test_legacy_reservation_can_use_real_free_stock_in_another_row(): void
    {
        DB::table('inventories')->where('id',1)->update(['quantity'=>2]);
        DB::table('inventories')->insert(['id'=>3,'warehouse_id'=>1,'product_variant_id'=>1,'quantity'=>3,'reserved_quantity'=>0]);
        $o=$this->order(); $doc=new InventoryDocument; $doc->id=99;
        DB::transaction(fn()=>(new \ReflectionMethod(ShipperDashboardController::class,'deductStockForAcceptedOrderItem'))->invoke(new ShipperDashboardController,$o,$doc,$o->items->first(),1));
        self::assertEquals(0,Inventory::find(1)->quantity);
        self::assertEquals(0,Inventory::find(3)->quantity);
        self::assertSame(0,InventoryReservation::count());
        self::assertEquals(-5,DB::table('inventory_movements')->sum('quantity'));
    }
    public function test_duplicate_legacy_reservations_export_only_order_quantity(): void
    {
        DB::table('inventory_reservations')->insert(['inventory_id'=>1,'order_item_id'=>10,'quantity'=>5,'packed_at'=>now()]);
        $o=$this->order(); $doc=new InventoryDocument; $doc->id=99;
        DB::transaction(fn()=>(new \ReflectionMethod(ShipperDashboardController::class,'deductStockForAcceptedOrderItem'))->invoke(new ShipperDashboardController,$o,$doc,$o->items->first(),1));
        self::assertEquals(0,Inventory::find(1)->quantity);
        self::assertSame(0,InventoryReservation::count());
        self::assertEquals(-5,DB::table('inventory_movements')->sum('quantity'));
    }
    public function test_short_stock_does_not_take_another_orders_sealed_goods_and_rolls_back(): void
    {
        DB::table('inventory_reservations')->insert(['inventory_id'=>1,'order_item_id'=>11,'quantity'=>3,'packed_at'=>now()]);
        $o=$this->order(); $doc=new InventoryDocument; $doc->id=99;
        try {
            DB::transaction(fn()=>(new \ReflectionMethod(ShipperDashboardController::class,'deductStockForAcceptedOrderItem'))->invoke(new ShipperDashboardController,$o,$doc,$o->items->first(),1));
            self::fail('Short stock accepted');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Không đủ tồn kho',$e->getMessage());
        }
        self::assertEquals(5,Inventory::find(1)->quantity);
        self::assertEquals(3,InventoryReservation::where('order_item_id',11)->sum('quantity'));
        self::assertSame(0,DB::table('inventory_movements')->count());
    }

    public function test_incoming_order_does_not_require_existing_free_stock_or_cover_old_deficit(): void
    {
        DB::table('inventory_reservations')->delete();
        DB::table('inventories')->where('id',1)->update(['quantity'=>0,'reserved_quantity'=>0]);
        DB::table('inventories')->where('id',2)->update(['quantity'=>0,'reserved_quantity'=>7]);
        DB::table('inventory_reservations')->insert(['inventory_id'=>2,'order_item_id'=>11,'quantity'=>7,'packed_at'=>now()]);
        // These are the five physical goods arriving with this order, not shelf stock.
        Inventory::find(2)->increment('quantity',5);
        $o=$this->order(); $this->receive($o);
        $held=InventoryReservation::where('order_item_id',10)->first();
        self::assertEquals(5,$held->quantity);
        self::assertEquals(9,$held->received_transfer_id);
        self::assertEquals(12,Inventory::find(2)->reserved_quantity);
        $doc=new InventoryDocument; $doc->id=99;
        DB::transaction(fn()=>(new \ReflectionMethod(ShipperDashboardController::class,'deductStockForAcceptedOrderItem'))->invoke(new ShipperDashboardController,$o,$doc,$o->items->first(),2));
        self::assertEquals(0,Inventory::find(2)->quantity);
        self::assertEquals(7,InventoryReservation::where('order_item_id',11)->sum('quantity'));
        self::assertSame(0,InventoryReservation::where('order_item_id',10)->count());
    }
    public function test_received_order_gets_exactly_one_hold_even_when_legacy_target_holds_are_duplicated(): void
    {
        DB::table('inventory_reservations')->delete();
        foreach([5,5] as $qty)DB::table('inventory_reservations')->insert(['inventory_id'=>2,'order_item_id'=>10,'quantity'=>$qty,'packed_at'=>now()]);
        $this->receive($this->order());
        self::assertSame(1,InventoryReservation::where('order_item_id',10)->count());
        self::assertEquals(5,InventoryReservation::where('order_item_id',10)->sum('quantity'));
        self::assertEquals(5,Inventory::find(2)->quantity);
    }
    public function test_received_weight_is_kept_with_the_order(): void
    {
        $o=$this->order();
        $t=new WarehouseTransfer(['source_warehouse_id'=>1,'target_warehouse_id'=>2,'received_weights'=>[['order_item_id'=>10,'received_weight'=>11.8]]]);$t->id=9;
        DB::transaction(fn()=>(new PackedInventoryService)->receiveTransfer($o,$t));
        self::assertEquals(11.8,InventoryReservation::where('order_item_id',10)->value('packed_weight_kg'));
    }

    public function test_cancel_received_order_releases_arriving_goods_to_available_stock(): void
    {
        $o=$this->order();$this->receive($o);
        DB::transaction(fn()=>(new \ReflectionMethod(\App\Http\Controllers\OrderController::class,'releaseReservedStockForOrder'))->invoke(new \App\Http\Controllers\OrderController,$o));
        self::assertEquals(5,Inventory::find(2)->quantity);
        self::assertEquals(0,Inventory::find(2)->reserved_quantity);
        self::assertEquals(5,Inventory::find(2)->available);
    }
    public function test_edit_cannot_bypass_seal_by_resetting_the_reserved_counter(): void
    {
        $this->expectException(\RuntimeException::class);
        Inventory::find(1)->update(['quantity'=>0,'reserved_quantity'=>0]);
    }

}
