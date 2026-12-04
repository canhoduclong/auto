<?php

namespace Tests\Unit;

use App\Http\Controllers\OrderController;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Role;
use App\Models\User;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class WarehouseQuantityDefaultsTest extends TestCase
{
    public function test_sale_order_uses_each_product_default_and_honors_an_explicit_override(): void
    {
        $default = $this->newOrder([]);
        self::assertTrue($default->allowsWarehouseQuantityChange(1));
        self::assertFalse($default->allowsWarehouseQuantityChange(2));
        self::assertNull($default->packingSizesForProduct(1));

        $override = $this->newOrder(['warehouse_quantity_overrides' => [1 => false, 2 => true]]);
        self::assertFalse($override->allowsWarehouseQuantityChange(1));
        self::assertTrue($override->allowsWarehouseQuantityChange(2));
    }

    public function test_template_defaults_to_allowing_quantity_changes_and_preserves_saved_permissions(): void
    {
        $default = $this->newOrder(['warehouse_quantity_from_template' => true]);
        self::assertTrue($default->allowsWarehouseQuantityChange(1));
        self::assertTrue($default->allowsWarehouseQuantityChange(2));

        $configured = $this->newOrder([
            'warehouse_quantity_from_template' => true,
            'warehouse_product_permissions' => [1 => ['quantity' => false, 'sizes' => [2]]],
        ]);
        self::assertFalse($configured->allowsWarehouseQuantityChange(1));
        self::assertTrue($configured->allowsWarehouseQuantityChange(2));
        self::assertSame([2], $configured->packingSizesForProduct(1));
    }

    private function newOrder(array $orderData): Order
    {
        $controller = new ReflectionClass(OrderController::class);
        $actor = (new User)->setRelation('roles', collect([new Role(['name' => 'sale'])]));
        $items = [];
        foreach ([1 => true, 2 => false] as $productId => $enabled) {
            $product = new Product(['warehouse_quantity_change_default' => $enabled]);
            $variant = (new ProductVariant)->forceFill(['product_id' => $productId])->setRelation('product', $product);
            $items[] = ['variant' => $variant];
        }

        $permissions = $controller->getMethod('warehousePermissionsForNewOrder')
            ->invoke($controller->newInstanceWithoutConstructor(), $items, $orderData, $actor);

        return new Order(['warehouse_product_permissions' => $permissions]);
    }
}
