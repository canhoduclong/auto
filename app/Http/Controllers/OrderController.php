<?php

namespace App\Http\Controllers;

use App\Enums\DeliveryStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Customer;
use App\Models\CustomerPromotion;
use App\Models\Inventory;
use App\Models\InventoryMovement;
use App\Models\InventoryReservation;
use App\Models\Order;
use App\Models\OrderHistory;
use App\Models\ProductVariant;
use App\Models\Team;
use App\Models\Transaction;
use App\Models\TruckStation;
use App\Models\User;
use App\Models\UserProductVariantPreference;
use App\Models\Warehouse;
use App\Support\ProductVariantSorter;
use App\Models\Setting;
use App\Services\ApprovalService;
use App\Services\CustomerPriorityService;
use App\Services\OrderOldDebtCollection;
use App\Services\ShipperAssignmentService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
 

class OrderController extends Controller
{
    private static array $tableColumnsCache = [];
    protected $settings;

    public function __construct()
    {
        $this->settings = Cache::remember('settings', 60, function () {
            return Setting::all()->keyBy('key');
        });
    }
    private function tableColumns(string $table): array
    {
        if (!array_key_exists($table, self::$tableColumnsCache)) {
            self::$tableColumnsCache[$table] = Schema::getColumnListing($table);
        }

        return self::$tableColumnsCache[$table];
    }

    private function hasColumn(string $table, string $column): bool
    {
        return in_array($column, $this->tableColumns($table), true);
    }

    private function filterExistingColumns(string $table, array $data): array
    {
        $columns = array_flip($this->tableColumns($table));

        return array_filter(
            $data,
            static fn ($key): bool => isset($columns[$key]),
            ARRAY_FILTER_USE_KEY
        );
    }

    private function resolveCustomerShippingFee(?Customer $customer): ?float
    {
        if (!$customer || $customer->shipping_fee === null) {
            return null;
        }

        return round((float) $customer->shipping_fee, 2);
    }

    private function hasAnyRole(User $user, array $roles): bool
    {
        $roleNames = $user->roles->pluck('name')->map(fn ($name) => strtolower((string) $name))->all();
        foreach ($roles as $role) {
            if (in_array(strtolower($role), $roleNames, true)) {
                return true;
            }
        }

        return false;
    }

    private function currentRoleLabel(?User $user = null): ?string
    {
        $actor = $user ?: auth()->user();
        if (!$actor) {
            return null;
        }

        return $actor->roles->pluck('name')->first();
    }

    private function resolveOrderDeliveryTime(?int $customerId, ?string $requestedDeliveryTime): ?string
    {
        $requested = trim((string) ($requestedDeliveryTime ?? ''));
        if ($requested !== '') {
            return $requested;
        }

        if (!$customerId) {
            return null;
        }

        return Customer::query()->where('id', $customerId)->value('delivery_time');
    }

    private function normalizeDiscountType(?string $type): string
    {
        return strtolower((string) $type) === 'increase' ? 'increase' : 'decrease';
    }

    private function resolveVariantKg(ProductVariant $variant): float
    {
        return $variant->order_unit_weight;
    }

    private function resolveVariantPricedByKg(ProductVariant $variant): bool
    {
        if ($variant->is_priced_by_kg !== null) {
            return (bool) $variant->is_priced_by_kg;
        }

        return (bool) ($variant->product?->is_priced_by_kg ?? true);
    }

    private function logOrderHistory(Order $order, string $action, ?string $statusBefore, ?string $statusAfter, ?string $note = null, ?User $user = null): void
    {
        $actor = $user ?: auth()->user();

        OrderHistory::create([
            'order_id' => $order->id,
            'action' => $action,
            'user_id' => $actor?->id,
            'role' => $this->currentRoleLabel($actor),
            'status_before' => $statusBefore,
            'status_after' => $statusAfter,
            'note' => $note,
        ]);
    }

    private function applyRoleScope(Builder $query, User $user): void
    {
        if ($this->hasAnyRole($user, ['admin'])) {
            return;
        }

        if ($this->hasAnyRole($user, ['sale'])) {
            $query->where('user_id', $user->id);
            return;
        }

        if ($this->hasAnyRole($user, ['leader_sale', 'leader', 'sale_manager'])) {
            $teamId = $user->team_id;
            if (!$teamId) {
                $query->where(function (Builder $sub) use ($user) {
                    $sub->where('status', 'pending_leader_approval')
                        ->orWhereHas('approvals', function (Builder $q) use ($user) {
                            $q->where('approved_by', $user->id);
                        });
                });
                return;
            }

            $query->where(function (Builder $sub) use ($user) {
                $sub->where('status', 'pending_leader_approval')
                    ->orWhereHas('approvals', function (Builder $q) use ($user) {
                        $q->where('approved_by', $user->id);
                    })
                    ->orWhereHas('user.roles', function (Builder $q) {
                        $q->where('name', 'sale');
                    });
            });

            $query->whereHas('user', function (Builder $q) use ($teamId) {
                $q->where('team_id', $teamId);
            });
            return;
        }

        if ($this->hasAnyRole($user, ['manager_sale', 'manager', 'director'])) {
            $teamId = $user->team_id;
            if (!$teamId) {
                $query->where(function (Builder $sub) use ($user) {
                    $sub->whereIn('status', ['pending_manager_approval', 'approved', 'packing', 'packed', 'shipping', 'delivered', 'completed'])
                        ->orWhereHas('approvals', function (Builder $q) use ($user) {
                            $q->where('approved_by', $user->id);
                        });
                });
                return;
            }

            $query->where(function (Builder $sub) use ($user) {
                $sub->whereIn('status', ['pending_manager_approval', 'approved', 'packing', 'packed', 'shipping', 'delivered', 'completed'])
                    ->orWhereHas('approvals', function (Builder $q) use ($user) {
                        $q->where('approved_by', $user->id);
                    });
            });

            $query->whereHas('user', function (Builder $q) use ($teamId) {
                $q->where('team_id', $teamId);
            });
            return;
        }

        if ($this->hasAnyRole($user, ['warehouse'])) {
            $query->whereIn('status', ['pending_warehouse_approval', 'approved', 'packing', 'packed']);
            return;
        }

        if ($this->hasAnyRole($user, ['shipper'])) {
            $query->whereIn('status', ['pending_shipper_approval', 'packed', 'shipping', 'delivered', 'completed', 'returned']);
            return;
        }

        $query->where('user_id', $user->id);
    }

    public function createNewOrderForm(Request $request)
    {
        $settings   = $this->settings;
        $variantId = $request->input('variant_id');
        
        if (!$variantId) {
            return redirect()->route('orders.index')->with('error', __('orders.messages.no_variant_id'));
        }

        
        $variant = ProductVariant::query()
            ->withAvailableStock()
            ->with(['product.avatar.media', 'mediaLink.media'])
            ->find($variantId);

        if (!$variant) {
            return redirect()->route('orders.index')->with('error', __('orders.messages.variant_not_found'));
        }

        if ($variant->available_stock < 1) {
            return redirect()->route('orders.index')->with('error', __('orders.runtime.insufficient_stock', [
                'sku' => $variant->sku,
                'available' => 0,
            ]));
        }

        $customerQuery = Customer::query();
        if (Schema::hasColumn('customers', 'is_pinned')) {
            $customerQuery->orderByDesc('is_pinned');
        }
        if (Schema::hasColumn('customers', 'sort_order')) {
            $customerQuery->orderByRaw('CASE WHEN sort_order IS NULL OR sort_order = 0 THEN 1 ELSE 0 END')
                ->orderBy('sort_order');
        }
        $customers = $customerQuery->orderBy('name')->paginate(10);

        // IMPORTANT: Set the base path for the pagination links to our AJAX endpoint.
        $customers->setPath(route('orders.ajax_customer_search'));

        return view('orders.create_new', compact('variant', 'customers', 'settings' ));
    }

    public function ajaxCustomerSearch(Request $request)
    {
        $query = Customer::query();

        if ($request->has('search') && $request->input('search') != '') {
            $searchTerm = $request->input('search');
            $query->where(function ($q) use ($searchTerm) {
                $q->where('name', 'like', "%{$searchTerm}%")
                  ->orWhere('email', 'like', "%{$searchTerm}%")
                  ->orWhere('phone', 'like', "%{$searchTerm}%");
            });
        }

        if (Schema::hasColumn('customers', 'is_pinned')) {
            $query->orderByDesc('is_pinned');
        }
        if (Schema::hasColumn('customers', 'sort_order')) {
            $query->orderByRaw('CASE WHEN sort_order IS NULL OR sort_order = 0 THEN 1 ELSE 0 END')
                ->orderBy('sort_order');
        }

        $customers = $query->orderBy('name')->paginate(10);

        return response()->json([
            'html' => view('orders._customer_list', compact('customers'))->render()
        ]);
    }

    public function ajaxVariantSearch(Request $request)
    {
        if ($request->input('view') === 'products') {
            return app(OrderAjaxController::class)->variantsAjax($request);
        }

        $perPage = $request->input('per_page', 5);
        // Safeguard against excessively large values
        if ($perPage > 50) {
            $perPage = 50;
        }

        $query = ProductVariant::query()
            ->withAvailableStock()
            ->with(['product.avatar.media', 'latestPriceRule', 'mediaLink.media'])
            ->where('product_variants.status', true)
            ->whereHas('product', function ($productQuery) {
                $productQuery->where('products.status', true);
            });

        if (!$request->boolean('allow_backorder')) {
            $query->inStock();
        }

        if ($request->has('search') && $request->input('search') != '') {
            $searchTerm = $request->input('search');
            $query->where(function ($searchQuery) use ($searchTerm) {
                $searchQuery->where('product_variants.sku', 'like', "%{$searchTerm}%")
                    ->orWhere('product_variants.name', 'like', "%{$searchTerm}%")
                    ->orWhereHas('product', function ($q) use ($searchTerm) {
                        $q->where('name', 'like', "%{$searchTerm}%");
                    });
            });
        }

        // Exclude variants that are already in the cart.
        $excludeIds = $request->input('exclude_ids', []);
        if (is_string($excludeIds)) {
            $excludeIds = array_filter(explode(',', $excludeIds));
        }
        if (is_array($excludeIds) && !empty($excludeIds)) {
            $excludeIds = array_values(array_filter(array_map('intval', $excludeIds)));
            if (!empty($excludeIds)) {
                $query->whereNotIn('product_variants.id', $excludeIds);
            }
        }

        $sortBy = (string) $request->input('sort_by', 'preferred');
        $sortDir = strtolower((string) $request->input('sort_dir', 'desc')) === 'asc' ? 'asc' : 'desc';
        ProductVariantSorter::joinProductSort($query, auth()->id());
        ProductVariantSorter::applyUserPreferencePrefix($query, auth()->id());

        if ($sortBy === 'sku') {
            $query->orderBy('product_variants.sku', $sortDir)->orderBy('product_variants.id', 'desc');
        } elseif ($sortBy === 'stock') {
            $query->orderBy('available_stock', $sortDir)->orderBy('product_variants.id', 'desc');
        } else {
            ProductVariantSorter::applyAdminFallback($query)
                ->orderByRaw("LOWER(COALESCE(sort_products.name, '')) ASC")
                ->orderByRaw("LOWER(COALESCE(NULLIF(product_variants.name, ''), product_variants.sku, '')) ASC")
                ->orderBy('product_variants.id');
        }

        $variants = $query->paginate($perPage);

        return response()->json([
            'html' => view('orders._variant_search_results', compact('variants'))->render()
        ]);
    }

    public function updateVariantPreference(Request $request, ProductVariant $variant)
    {
        $validated = $request->validate([
            'is_pinned' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:999999'],
        ]);

        $preference = UserProductVariantPreference::query()->firstOrNew([
            'user_id' => (int) auth()->id(),
            'product_variant_id' => (int) $variant->id,
        ]);

        if (array_key_exists('is_pinned', $validated)) {
            $preference->is_pinned = (bool) $validated['is_pinned'];
        }
        if (array_key_exists('sort_order', $validated)) {
            $preference->sort_order = $validated['sort_order'] !== null ? (int) $validated['sort_order'] : null;
        }

        $preference->save();

        return response()->json([
            'success' => true,
            'variant_id' => (int) $variant->id,
            'is_pinned' => (bool) $preference->is_pinned,
            'sort_order' => $preference->sort_order,
        ]);
    }

    public function storeANewOrder(Request $request, ApprovalService $approvalService)
    {
        $validated = $request->validate([
            ...\App\Services\OrderFeeService::ENTRY_RULES,
            'vat_percent' => 'nullable|numeric|decimal:0,2|min:0|max:100',
            'customer_shipping_fee' => 'nullable|integer|min:0|max:999999999999',
            'items' => 'required|array|min:1',
            'items.*.variant_id' => 'required|exists:product_variants,id',
            'items.*.quantity' => 'required|integer|min:1',
            'customer_id' => 'required|exists:customers,id',
            'delivery_time' => 'required|date_format:H:i',
            'delivery_time_note' => 'nullable|string|max:1000',
            'recipient_name' => 'required|string|max:255',
            'recipient_phone' => 'required|string|max:50',
            'recipient_email' => 'nullable|email|max:255',
            'recipient_address' => 'required|string|max:1000',
            'note' => 'nullable|string|max:2000',
            'use_truck_station' => 'nullable|boolean',
            'truck_station_id' => 'nullable|integer|exists:truck_stations,id',
            'truck_station_name' => 'nullable|string|max:255',
            'truck_station_address' => 'nullable|string|max:255',
            'truck_station_phone' => 'nullable|string|max:30',
            'truck_receive_time' => 'nullable|string|max:255',
            'item_discount' => 'nullable|array',
            'item_discount.*' => 'nullable|numeric|min:0',
            'item_discount_type' => 'nullable|array',
            'item_discount_type.*' => 'nullable|in:decrease,increase',
            'item_total_weight' => 'nullable|array',
            'item_total_weight.*' => 'nullable|numeric|between:0.001,99999999',
            'item_weight' => 'nullable|array',
            'item_weight.*' => 'nullable|numeric|min:0',
            'order_discount' => 'nullable|numeric|min:0',
            'order_discount_type' => 'nullable|in:decrease,increase',
            'warehouse_can_adjust' => 'nullable|boolean',
            'warehouse_allowed_sizes' => 'nullable|array',
            'warehouse_allowed_sizes.*' => 'required|numeric|gt:0',
            'warehouse_product_permissions' => ['nullable', 'array'],
            'warehouse_product_permissions.*.quantity' => ['required', 'boolean'],
            'warehouse_product_permissions.*.sizes' => ['nullable', 'array'],
            'warehouse_product_permissions.*.sizes.*' => ['numeric', 'gt:0'],
        ]);

        $customerId = (int) $request->input('customer_id');
        $orderDeliveryTime = $this->resolveOrderDeliveryTime(
            $customerId,
            $request->input('delivery_time')
        );

        $items = collect($request->input('items'))->map(function ($item) use ($request) {
            $variantId = (int) ($item['variant_id'] ?? 0);

            return [
                'variant_id' => $variantId,
                'quantity' => (int) ($item['quantity'] ?? 0),
                'price' => isset($item['price']) ? (float) $item['price'] : null,
                'base_price' => isset($item['base_price']) ? (float) $item['base_price'] : null,
                'unit_discount' => (float) $request->input('item_discount.' . $variantId, 0),
                'unit_discount_type' => $this->normalizeDiscountType($request->input('item_discount_type.' . $variantId)),
                'total_weight' => $request->input('item_total_weight.' . $variantId),
                'unit_weight' => $request->input('item_weight.' . $variantId) !== null ? (float) $request->input('item_weight.' . $variantId) : null,
            ];
        })->values()->all();

        $useTruckStation = $request->boolean('use_truck_station');

        try {
            $order = $this->createOrderWithUnifiedStockFlow(
                items: $items,
                orderData: [
                    'customer_id' => $customerId,
                    'user_id' => auth()->id(),
                    'recipient_name' => $request->input('recipient_name'),
                    'recipient_phone' => $request->input('recipient_phone'),
                    'recipient_email' => $request->input('recipient_email'),
                    'recipient_address' => $request->input('recipient_address'),
                    'delivery_time' => $orderDeliveryTime,
                    'delivery_time_note' => $request->input('delivery_time_note') ?: Customer::query()->whereKey($customerId)->value('delivery_time_note'),
                    'note' => $request->input('note'),
                    'use_truck_station' => $useTruckStation,
                    'truck_station_id' => $useTruckStation ? $request->input('truck_station_id') : null,
                    'truck_station_name' => $useTruckStation ? $request->input('truck_station_name') : null,
                    'truck_station_address' => $useTruckStation ? $request->input('truck_station_address') : null,
                    'truck_station_phone' => $useTruckStation ? $request->input('truck_station_phone') : null,
                    'truck_receive_time' => $useTruckStation ? $request->input('truck_receive_time') : null,
                    'status' => OrderStatus::Pending->value,
                    'payment_status' => PaymentStatus::Unpaid->value,
                    'delivery_status' => DeliveryStatus::NotShipped->value,
                    'allow_backorder' => $request->boolean('allow_backorder'),
                    'manual_fees' => $validated['manual_fees'] ?? [],
                    'charge_vat' => ($validated['vat_percent'] ?? 0) > 0,
                    'vat_percent' => $validated['vat_percent'] ?? 0,
                    // An explicit customer charge replaces the legacy default, even at zero.
                    ...($request->has('customer_shipping_fee') ? [
                        'charge_shipping_fee' => false,
                        'collect_customer_shipping_fee' => ($validated['customer_shipping_fee'] ?? 0) > 0,
                        'customer_shipping_fee' => $validated['customer_shipping_fee'] ?? 0,
                    ] : []),
                    'order_discount' => max(0, (float) $request->input('order_discount', 0)),
                    'order_discount_type' => $this->normalizeDiscountType($request->input('order_discount_type')),
                    'warehouse_product_permissions' => $request->input('warehouse_product_permissions'),
                    'warehouse_can_adjust' => $request->boolean('warehouse_can_adjust'),
                    'warehouse_allowed_sizes' => ($request->input('warehouse_allowed_sizes') ?: []),
                ],
                approvalService: $approvalService
            );
        } catch (\Throwable $e) {
            return back()->with('error', $e->getMessage())->withInput();
        }

        return redirect()->route('site.orders.show', $order)->with('success', __('orders.messages.created'));
    }
    public function storeNewOrder(Request $request, ApprovalService $approvalService)
    {
        $request->validate([
            'items' => 'required|array|min:1',
            'items.*.variant_id' => 'required|exists:product_variants,id',
            'items.*.quantity' => 'required|integer|min:1',
            'customer_id' => 'required|exists:customers,id',
            'delivery_time' => 'required|date_format:H:i',
            'delivery_time_note' => 'nullable|string|max:1000',
            'item_discount' => 'nullable|array',
            'item_discount.*' => 'nullable|numeric|min:0',
            'item_discount_type' => 'nullable|array',
            'item_discount_type.*' => 'nullable|in:decrease,increase',
            'item_weight' => 'nullable|array',
            'item_weight.*' => 'nullable|numeric|min:0',
            'order_discount' => 'nullable|numeric|min:0',
            'order_discount_type' => 'nullable|in:decrease,increase',
        ]);

        $customerId = (int) $request->input('customer_id');
        $orderDeliveryTime = $this->resolveOrderDeliveryTime(
            $customerId,
            $request->input('delivery_time')
        );

        $items = collect($request->input('items'))->map(function ($item) use ($request) {
            $variantId = (int) ($item['variant_id'] ?? 0);

            return [
                'variant_id' => $variantId,
                'quantity' => (int) ($item['quantity'] ?? 0),
                'price' => isset($item['price']) ? (float) $item['price'] : null,
                'base_price' => isset($item['base_price']) ? (float) $item['base_price'] : null,
                'unit_discount' => (float) $request->input('item_discount.' . $variantId, 0),
                'unit_discount_type' => $this->normalizeDiscountType($request->input('item_discount_type.' . $variantId)),
                'unit_weight' => $request->input('item_weight.' . $variantId) !== null ? (float) $request->input('item_weight.' . $variantId) : null,
            ];
        })->values()->all();

        try {
            $order = $this->createOrderWithUnifiedStockFlow(
                items: $items,
                orderData: [
                    'customer_id' => $customerId,
                    'user_id' => auth()->id(),
                    'delivery_time' => $orderDeliveryTime,
                    'delivery_time_note' => $request->input('delivery_time_note') ?: Customer::query()->whereKey($customerId)->value('delivery_time_note'),
                    'status' => OrderStatus::Pending->value,
                    'payment_status' => PaymentStatus::Unpaid->value,
                    'delivery_status' => DeliveryStatus::NotShipped->value,
                    'allow_backorder' => $request->boolean('allow_backorder'),
                    'order_discount' => max(0, (float) $request->input('order_discount', 0)),
                    'order_discount_type' => $this->normalizeDiscountType($request->input('order_discount_type')),
                ],
                approvalService: $approvalService
            );
        } catch (\Throwable $e) {
            return back()->with('error', $e->getMessage())->withInput();
        }

        return redirect()->route('orders.show', $order)->with('success', __('orders.messages.created'));
    }

    public function storeFromCart(Request $request, ApprovalService $approvalService)
    {
        if (!auth()->check()) {
            return redirect()->route('login')->with('error', __('orders.messages.login_required'));
        }
        $request->validate([
            'recipient_name' => 'required|string|max:255',
            'recipient_phone' => 'required|string|max:50',
            'recipient_address' => 'required|string|max:1000',
            'recipient_email' => 'nullable|email|max:255',
            'customer_id' => 'nullable|integer|exists:customers,id',
            'delivery_time' => 'required|date_format:H:i',
            'delivery_time_note' => 'nullable|string|max:1000',
            'item_discount' => 'nullable|array',
            'item_discount.*' => 'nullable|numeric|min:0',
            'item_discount_type' => 'nullable|array',
            'item_discount_type.*' => 'nullable|in:decrease,increase',
            'item_weight' => 'nullable|array',
            'item_weight.*' => 'nullable|numeric|min:0',
            'order_discount' => 'nullable|numeric|min:0',
            'order_discount_type' => 'nullable|in:decrease,increase',
        ]);

        $cart = session()->get('cart', []);
        if (empty($cart)) {
            return redirect()->route('cart.show')->with('error', __('orders.messages.cart_empty'));
        }

        if (auth()->user()->hasRole('warehouse') && !auth()->user()->warehouse_id) {
            return redirect()->route('cart.show')->with('error', __('orders.messages.warehouse_unassigned'));
        }

        $authUser = auth()->user();
        $customer = null;

        $selectedCustomerId = (int) $request->input('customer_id', 0);
        if ($selectedCustomerId > 0) {
            $selectedCustomer = Customer::query()
                ->where('id', $selectedCustomerId)
                ->where(function ($q) use ($authUser) {
                    $q->where('user_id', $authUser->id)
                        ->orWhere('assigned_to', $authUser->id)
                        ->orWhereHas('orders', fn ($orders) => $orders->where('user_id', $authUser->id));
                })
                ->first();

            if ($selectedCustomer) {
                // If user selected a valid customer from their own list, always use it.
                $customer = $selectedCustomer;
            }
        }

        if (!$customer) {
            // user_id is unique on customers table, so fallback to one customer per user.
            $customer = Customer::firstOrNew(['user_id' => $authUser->id]);

            $incomingEmail = trim((string) ($request->input('recipient_email') ?: $authUser->email ?: ''));
            if ($incomingEmail !== '') {
                $emailTakenByOther = Customer::query()
                    ->where('email', $incomingEmail)
                    ->when($customer->exists, function ($q) use ($customer) {
                        $q->where('id', '!=', $customer->id);
                    })
                    ->exists();

                if (!$emailTakenByOther) {
                    $customer->email = $incomingEmail;
                }
            }

            $customer->user_id = $authUser->id;
            $customer->assigned_to = $authUser->id;
            $customer->name = $request->input('recipient_name');
            $customer->phone = $request->input('recipient_phone');
            $customer->address = $request->input('recipient_address');
            $customer->note = $request->input('note');
            if ($request->filled('delivery_time')) {
                $customer->delivery_time = $request->input('delivery_time');
            }
            $customer->save();
        }

        $orderDeliveryTime = $this->resolveOrderDeliveryTime(
            (int) $customer->id,
            $request->input('delivery_time')
        );

        $items = [];
        $variantDefaults = ProductVariant::query()
            ->whereIn('id', array_map('intval', array_keys($cart)))
            ->get(['id', 'size'])
            ->keyBy('id');

        foreach ($cart as $variantId => $details) {
            $basePrice = (float) ($details['price'] ?? 0);
            $unitDiscount = (float) $request->input('item_discount.' . $variantId, 0);
            $unitDiscount = max(0, $unitDiscount);
            $unitDiscountType = $this->normalizeDiscountType($request->input('item_discount_type.' . $variantId));

            $defaultWeight = (float) ($details['unit_weight'] ?? 0);
            if ($defaultWeight <= 0) {
                $defaultWeight = $this->parseWeightToKg($variantDefaults->get((int) $variantId)?->size);
            }

            $unitWeight = (float) $request->input('item_weight.' . $variantId, $defaultWeight);
            $unitWeight = max(0, round($unitWeight, 3));

            $items[] = [
                'variant_id' => (int) $variantId,
                'quantity' => (int) ($details['quantity'] ?? 0),
                'base_price' => $basePrice,
                'unit_discount' => $unitDiscount,
                'unit_discount_type' => $unitDiscountType,
                'price' => null,
                'unit_weight' => $unitWeight,
            ];
        }

        try {
            $order = $this->createOrderWithUnifiedStockFlow(
                items: $items,
                orderData: [
                    'customer_id' => $customer->id,
                    'user_id' => auth()->id() ?? null,
                    'recipient_name' => $request->recipient_name,
                    'recipient_phone' => $request->recipient_phone,
                    'recipient_address' => $request->recipient_address,
                    'delivery_time' => $orderDeliveryTime,
                    'delivery_time_note' => $request->input('delivery_time_note') ?: $customer->delivery_time_note,
                    'note' => $request->note,
                    'order_discount' => (float) $request->input('order_discount', 0),
                    'order_discount_type' => $this->normalizeDiscountType($request->input('order_discount_type')),
                    'allow_backorder' => true,
                    'status' => OrderStatus::Pending->value,
                    'payment_status' => PaymentStatus::Unpaid->value,
                    'delivery_status' => DeliveryStatus::NotShipped->value,
                ],
                approvalService: $approvalService
            );
            
        } catch (\Throwable $e) {
            return redirect()->route('cart.show')->with('error', $e->getMessage());
        }

        session()->forget('cart');

        return redirect()->route('site.orders.show', $order->id)->with('success', __('orders.messages.created'));
        
    }

    /**
     * Create an order from the inline wizard on the daily monitoring page.
     * Prices and weights are resolved again on the server by the unified flow;
     * the browser only sends variant IDs and quantities.
     */
    public function storeFromMonitoring(Request $request, ApprovalService $approvalService)
    {
        $validated = $request->validate([
            'order_discount' => ['nullable', 'numeric', 'min:0', 'max:999999999999.99'],
            'creation_token' => ['nullable', 'uuid'],
            'customer_id' => ['required', 'integer', 'exists:customers,id'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.variant_id' => ['required', 'integer', 'distinct', 'exists:product_variants,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'items.*.unit_discount' => ['nullable', 'numeric', 'min:0'],
            'items.*.unit_discount_type' => ['nullable', Rule::in(['decrease', 'increase'])],
            'items.*.total_weight' => ['nullable', 'numeric', 'between:0.001,99999999'],
            'delivery_time' => ['nullable', 'string', 'max:255'],
            'delivery_time_note' => ['nullable', 'string', 'max:1000'],
            'warehouse_note' => ['nullable', 'string', 'max:1000'],
            'recipient_address' => ['nullable', 'string', 'max:1000'],
            'note' => ['nullable', 'string', 'max:2000'],
            'use_truck_station' => ['nullable', 'boolean'],
            'truck_station_id' => ['nullable', 'integer', 'exists:truck_stations,id'],
            'truck_station_name' => ['nullable', 'string', 'max:255'],
            'truck_station_address' => ['nullable', 'string', 'max:255'],
            'truck_station_phone' => ['nullable', 'string', 'max:30'],
            'truck_receive_time' => ['nullable', 'string', 'max:255'],
            'charge_vat' => ['nullable', 'boolean'],
            'vat_percent' => [Rule::requiredIf($request->boolean('charge_vat')), 'nullable', 'numeric', 'gt:0', 'max:100'],
            'collect_customer_shipping_fee' => ['nullable', 'boolean'],
            'customer_shipping_fee' => [Rule::requiredIf($request->boolean('collect_customer_shipping_fee')), 'nullable', 'numeric', 'gt:0', 'max:999999999999.99'],
            'old_debt_amount' => [Rule::requiredIf($request->boolean('remember_old_debt_default')), 'nullable', 'integer', 'min:0', 'max:999999999999999'],
            'remember_old_debt_default' => ['nullable', 'boolean'],
            'business_date' => ['nullable', 'date', 'before_or_equal:today'],
            'warehouse_quantity_overrides' => ['nullable', 'array'],
            'warehouse_quantity_overrides.*' => ['required', 'boolean'],
        ]);

        $customerQuery = Customer::query()->whereKey((int) $validated['customer_id']);
        $currentUser = auth()->user();
        if (!$currentUser?->isAdmin()) {
            $customerQuery->where(function (Builder $query) use ($currentUser): void {
                $query->where('user_id', $currentUser->id)
                    ->orWhere('assigned_to', $currentUser->id)
                    ->orWhereHas('orders', fn (Builder $orders) => $orders->where('user_id', $currentUser->id));
            });
        }
        $customer = $customerQuery->first();
        if (!$customer) {
            return response()->json([
                'success' => false,
                'message' => 'Khách hàng không thuộc phạm vi bạn được phép tạo đơn.',
            ], 403);
        }
        $items = collect($validated['items'])->map(fn (array $item): array => [
            'variant_id' => (int) $item['variant_id'],
            'quantity' => (int) $item['quantity'],
            'base_price' => null,
            'unit_discount' => max(0, (float) ($item['unit_discount'] ?? 0)),
            'unit_discount_type' => $this->normalizeDiscountType($item['unit_discount_type'] ?? null),
            'unit_weight' => null,
            'total_weight' => $item['total_weight'] ?? null,
        ])->values()->all();

        $useTruckStation = (bool) ($validated['use_truck_station'] ?? false);
        $businessDate = $currentUser?->isAdmin() && isset($validated['business_date'])
            ? Carbon::parse($validated['business_date'])->toDateString()
            : now()->toDateString();
        $isBusinessDateException = Order::isNonCurrentBusinessDate($businessDate);
        $businessCreatedAt = $isBusinessDateException
            ? Carbon::parse($businessDate)->endOfDay()
            : now();

        try {
            $order = $this->createOrderWithUnifiedStockFlow(
                items: $items,
                orderData: [
                    'order_discount' => (float) ($validated['order_discount'] ?? 0),
                    'order_discount_type' => 'decrease',
                    'creation_token' => $validated['creation_token'] ?? null,
                    'creation_payload_hash' => hash('sha256', json_encode($validated)),
                    'warehouse_quantity_overrides' => $validated['warehouse_quantity_overrides'] ?? [],
                    'customer_id' => (int) $customer->id,
                    'user_id' => auth()->id(),
                    'recipient_name' => $customer->name,
                    'recipient_phone' => $customer->phone,
                    'recipient_address' => trim((string) ($validated['recipient_address'] ?? '')) ?: $customer->address,
                    'delivery_time' => $this->resolveOrderDeliveryTime(
                        (int) $customer->id,
                        $validated['delivery_time'] ?? null
                    ),
                    'delivery_time_note' => array_key_exists('delivery_time_note', $validated)
                        ? $validated['delivery_time_note'] : $customer->delivery_time_note,
                    'remember_delivery_time_note' => array_key_exists('delivery_time_note', $validated),
                    'note' => $validated['note'] ?? null,
                    'warehouse_note' => $validated['warehouse_note'] ?? null,
                    'use_truck_station' => $useTruckStation,
                    'truck_station_id' => $useTruckStation ? ($validated['truck_station_id'] ?? null) : null,
                    'truck_station_name' => $useTruckStation ? trim((string) ($validated['truck_station_name'] ?? '')) ?: null : null,
                    'truck_station_address' => $useTruckStation ? trim((string) ($validated['truck_station_address'] ?? '')) ?: null : null,
                    'truck_station_phone' => $useTruckStation ? trim((string) ($validated['truck_station_phone'] ?? '')) ?: null : null,
                    'truck_receive_time' => $useTruckStation ? trim((string) ($validated['truck_receive_time'] ?? '')) ?: null : null,
                    // Phí ship do manager/shipper ấn định được lưu ở shipping_fee và không phải khoản thu khách tại đây.
                    'charge_shipping_fee' => false,
                    'shipping_fee' => 0,
                    'charge_vat' => (bool) ($validated['charge_vat'] ?? false),
                    'vat_percent' => (float) ($validated['vat_percent'] ?? 0),
                    'collect_customer_shipping_fee' => (bool) ($validated['collect_customer_shipping_fee'] ?? false),
                    'customer_shipping_fee' => (float) ($validated['customer_shipping_fee'] ?? 0),
                    'old_debt_amount' => isset($validated['old_debt_amount']) ? (int) $validated['old_debt_amount'] : null,
                    'remember_old_debt_default' => (bool) ($validated['remember_old_debt_default'] ?? false),
                    'created_at' => $businessCreatedAt,
                    'delivery_date' => Carbon::parse($businessDate)->addDay()->toDateString(),
                    'skip_auto_cancel' => $isBusinessDateException,
                    'allow_backorder' => true,
                    'status' => OrderStatus::Pending->value,
                    'payment_status' => PaymentStatus::Unpaid->value,
                    'delivery_status' => DeliveryStatus::NotShipped->value,
                ],
                approvalService: $approvalService
            );
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Đã tạo đơn hàng ' . ($order->code ?: ('#' . $order->id))
                . ($isBusinessDateException ? ' cho ngày ' . Carbon::parse($businessDate)->format('d/m/Y') . ' (đơn ngoại lệ).' : '.'),
            'order' => [
                'id' => (int) $order->id,
                'code' => $order->code ?: ('#' . $order->id),
                'customer_name' => $customer->name,
                'total' => (float) $order->total,
                'url' => route('site.orders.show', $order),
            ],
            'monitoring_url' => route('pages.my_orders.monitoring', [
                'tab' => 'today',
                'view' => 'cards',
                'date_field' => 'business_date',
                'date' => $businessDate,
                'highlight' => $order->id,
            ]),
        ], 201);
    }

    private function withLockedOrderForEdit(Order $order, callable $edit): void
    {
        DB::transaction(function () use ($order, $edit) {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            abort_unless($locked->allowsDirectChangesFor(auth()->user()), 403, Order::SALE_LOCK_MESSAGE);
            $edit($locked);
        });
    }

    public function updateDeliveryTime(Request $request, Order $order)
    {
        abort_unless($order->allowsDirectChangesFor(auth()->user()), 403, Order::SALE_LOCK_MESSAGE);
        if (!$this->hasColumn('orders', 'delivery_time')) {
            return back()->with('error', 'Hệ thống chưa có cột giờ giao hàng cho đơn hàng.');
        }

        $user = auth()->user();
        if (!$user) {
            abort(403);
        }

        $isAdmin = $this->hasAnyRole($user, ['admin']);
        $isSale = $this->hasAnyRole($user, ['sale']);
        $isLeaderOrManager = $this->hasAnyRole($user, ['leader_sale', 'leader', 'sale_manager', 'manager_sale', 'manager', 'director']);

        if (!$isAdmin && !$isLeaderOrManager && !($isSale && (int) $order->user_id === (int) $user->id)) {
            abort(403, 'Bạn không có quyền cập nhật giờ giao hàng cho đơn này.');
        }

        if (in_array((string) $order->status, ['completed', 'cancelled', 'returned', 'returned_completed'], true)) {
            return back()->with('error', 'Đơn hàng đã kết thúc, không thể chỉnh giờ giao.');
        }

        $request->validate([
            'delivery_time' => 'required|date_format:H:i',
            'delivery_time_note' => 'nullable|string|max:1000',
        ]);

        $this->withLockedOrderForEdit($order, function (Order $order) use ($request) {
            $statusBefore = (string) $order->status;
            $order->update($this->filterExistingColumns('orders', [
                'delivery_time' => $request->input('delivery_time'),
                'delivery_time_note' => $request->input('delivery_time_note'),
            ]));

            $this->logOrderHistory(
                $order,
                'update_delivery_time',
                $statusBefore,
                $statusBefore,
                'Cap nhat gio giao hang: ' . ((string) ($request->input('delivery_time') ?: 'de trong'))
            );
        });

        return back()->with('success', 'Đã cập nhật giờ giao hàng cho đơn.');
    }

    public function refreshDeliveryFromCustomer(Order $order)
    {
        abort_unless($order->allowsDirectChangesFor(auth()->user()), 403, Order::SALE_LOCK_MESSAGE);
        $user = auth()->user();
        if (!$user) {
            abort(403);
        }

        $canUpdate = $this->hasAnyRole($user, [
            'admin', 'leader_sale', 'leader', 'sale_manager', 'manager_sale', 'manager', 'director',
        ]) || (int) $order->user_id === (int) $user->id;

        if (!$canUpdate) {
            abort(403, 'Bạn không có quyền cập nhật thông tin giao hàng cho đơn này.');
        }

        if (in_array((string) $order->status, [
            Order::STATUS_DELIVERED,
            Order::STATUS_COMPLETED,
            Order::STATUS_CANCELLED,
            Order::STATUS_RETURNED,
            Order::STATUS_RETURNED_COMPLETED,
        ], true)) {
            return back()->with('error', 'Đơn đã kết thúc giao hàng, không thể cập nhật thông tin giao nhận.');
        }

        $order->loadMissing([
            'customer.addresses',
            'customer.truckStation',
        ]);
        $customer = $order->customer;
        if (!$customer) {
            return back()->with('error', 'Đơn hàng không còn thông tin khách hàng để đồng bộ.');
        }

        $defaultAddress = $customer->addresses->firstWhere('is_default', 1)
            ?: $customer->addresses->first();
        $useTruckStation = (bool) $customer->use_truck_station && !empty($customer->truck_station_id);
        $station = $useTruckStation ? $customer->truckStation : null;
        $stationAddress = trim((string) ($customer->truck_station_address ?: $station?->address));
        $recipientAddress = trim((string) ($defaultAddress?->note ?: $customer->address));
        $this->withLockedOrderForEdit($order, function (Order $order) use ($customer, $recipientAddress, $useTruckStation, $station, $stationAddress) {
            $statusBefore = (string) $order->status;

            $order->update($this->filterExistingColumns('orders', [
                'recipient_name' => $customer->name,
                'recipient_phone' => $customer->phone,
                'recipient_email' => $customer->email,
                'recipient_address' => $recipientAddress ?: null,
                'delivery_time' => $customer->delivery_time,
                'delivery_time_note' => $customer->delivery_time_note,
                'use_truck_station' => $useTruckStation,
                'truck_station_id' => $useTruckStation ? $station?->id : null,
                'truck_station_name' => $useTruckStation ? $station?->name : null,
                'truck_station_address' => $useTruckStation ? ($stationAddress ?: null) : null,
                'truck_station_phone' => $useTruckStation ? ($customer->truck_station_phone ?: $station?->phone) : null,
                'truck_receive_time' => $useTruckStation ? $customer->truck_receive_time : null,
            ]));

            $this->logOrderHistory(
                $order->fresh(),
                'refresh_delivery_from_customer',
                $statusBefore,
                $statusBefore,
                'Cập nhật thông tin giao hàng từ hồ sơ khách; không thay đổi trạng thái đơn.'
            );
        });

        return back()->with('success', 'Đã cập nhật thông tin giao hàng mới nhất cho đơn. Trạng thái đơn không thay đổi.');
    }

    public function test(Request $request)
    {
        echo "oks";
    }
    public function index(Request $request)
    {
        $pageSizes = [25, 50, 100, 200];
        $perPage = $request->integer('per_page', 100);
        if (! in_array($perPage, $pageSizes, true)) {
            $perPage = 100;
        }
        $canReconcile = $request->user()->canManageCustomerDebt();
        $query = Order::with('customer', 'user', 'transactions', 'approvals.step.assignee', 'accountingReconciliation');

        if (auth()->check()) {
            $this->applyRoleScope($query, auth()->user());
        }

        if ($request->boolean('my_pending_approval') && auth()->check()) {
            $roleNames = auth()->user()->roles()->pluck('name')->map(fn ($role) => strtolower((string) $role))->values();

            if ($roleNames->isNotEmpty()) {
                $query->awaitingApprovalBy((int) auth()->id(), $roleNames->toArray());
            } else {
                $query->whereRaw('1 = 0');
            }
        }

        // Filtering
        if ($request->filled('code') || $request->filled('q') || $request->filled('search') || $request->filled('keyword')) {
            $code = trim((string) ($request->input('code') ?: $request->input('q') ?: $request->input('search') ?: $request->input('keyword')));
            $cleanCode = ltrim($code, '#');
            $query->where(function ($q) use ($code, $cleanCode) {
                $q->where('code', 'like', '%' . $code . '%')
                  ->orWhere('code', 'like', '%' . $cleanCode . '%')
                  ->orWhere('id', 'like', '%' . $cleanCode . '%');
            });
        }

        if ($request->filled('customer_name')) {
            $customerName = trim((string) $request->input('customer_name'));
            $cleanCustomerName = ltrim($customerName, '#');
            $query->where(function ($q) use ($customerName, $cleanCustomerName) {
                $q->whereHas('customer', function ($sub) use ($customerName) {
                    $sub->where('name', 'like', '%' . $customerName . '%');
                })
                ->orWhere('code', 'like', '%' . $customerName . '%')
                ->orWhere('code', 'like', '%' . $cleanCustomerName . '%')
                ->orWhere('id', 'like', '%' . $cleanCustomerName . '%');
            });
        }

        if ($request->filled('phone_number')) {
            $query->whereHas('customer', function ($q) use ($request) {
                $q->where('phone', 'like', '%' . $request->input('phone_number') . '%');
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('payment_status')) {
            $query->where('payment_status', $request->input('payment_status'));
        }

        if ($request->filled('user_id')) {
            $query->where('user_id', $request->input('user_id'));
        }

        if ($request->filled('team_id')) {
            $teamId = (int) $request->input('team_id');
            $query->whereHas('user', function (Builder $sub) use ($teamId) {
                $sub->where('team_id', $teamId);
            });
        }

        // Count the same visible orders as the list, before applying the selected date range.
        $today = today();
        $counts = (clone $query)->where('created_at', '>=', $today->copy()->subDays(9))
            ->where('created_at', '<', $today->copy()->addDay())
            ->toBase()->selectRaw('DATE(created_at) as order_day, COUNT(*) as quantity')
            ->groupBy('order_day')->pluck('quantity', 'order_day');
        $recentDays = collect(range(0, 9))->map(function ($offset) use ($today, $counts) {
            $day = $today->copy()->subDays($offset);

            return [
                'date' => $day->toDateString(),
                'label' => match ($offset) { 0 => 'Hôm nay', 1 => 'Hôm qua', default => $day->format('d/m') },
                'count' => $counts->get($day->toDateString(), 0),
            ];
        });

        if ($request->filled('from_date')) {
            $query->whereDate('created_at', '>=', $request->input('from_date'));
        }

        if ($request->filled('to_date')) {
            $query->whereDate('created_at', '<=', $request->input('to_date'));
        }
        
        // Statistics
        $statsQuery = clone $query;
        $totalInvoiceAmount = $statsQuery->sum('total');
        $totalPaidAmount = $statsQuery->sum('amount_paid');
        $totalOutstandingAmount = $totalInvoiceAmount - $totalPaidAmount;
        $fullyPaidOrders = (clone $statsQuery)->where('payment_status', 'paid')->count();
        $unpaidOrders = (clone $statsQuery)->where('payment_status', 'unpaid')->count();
        $partiallyPaidOrders = (clone $statsQuery)->whereIn('payment_status', ['partial', 'partially_paid'])->count();

        // Product stats aggregated by filter
        $productStats = DB::table('order_items as oi')
            ->join('products as p', 'p.id', '=', 'oi.product_id')
            ->whereIn('oi.order_id', (clone $statsQuery)->select('id'))
            ->select(
                'oi.product_id',
                'p.name as product_name',
                'p.unit as product_unit',
                DB::raw('SUM(oi.quantity) as total_qty'),
                DB::raw('SUM(oi.total) as total_amount')
            )
            ->groupBy('oi.product_id', 'p.name', 'p.unit')
            ->orderByDesc('total_qty')
            ->get()
            ->map(function ($row) {
                $unit = \App\Enums\ProductUnit::tryFrom((string) $row->product_unit);
                $row->unit_label = $unit?->label() ?? \App\Enums\ProductUnit::CAI->label();
                return $row;
            });

        $orders = $query->latest()->orderByDesc('id')->paginate($perPage)->withQueryString();
        if (!$request->user()->isAdmin() && $request->user()->isSalesFlowRole()) {
            $orders->getCollection()->load(['histories' => fn ($q) => $q->whereIn('action', Order::PACKING_ACTIONS)]);
        }
        $oldDebtCollections = collect();
        $eligibility = [];
        if ($canReconcile) {
            $oldDebtCollections = app(OrderOldDebtCollection::class)->forOrders($orders->getCollection());
            $eligibleOrders = $orders->getCollection()->whereIn('status', [Order::STATUS_DELIVERED, Order::STATUS_COMPLETED])
                ->reject(fn ($order) => $order->accountingReconciliation?->status === \App\Models\AccountingReconciliation::STATUS_CONFIRMED);
            $available = app(\App\Services\AccountingWorkQueueService::class)->revenueOrders()
                ->whereKey($eligibleOrders->modelKeys())->pluck('id')->flip();
            $eligibleOrders->load(['adjustments:id,order_id,status', 'returnRecords', 'items.product', 'items.variant.product', 'additionalFees']);
            foreach ($eligibleOrders as $order) {
                $eligibility[$order->id] = $available->has($order->id)
                    ? \App\Support\OrderReconciliation::eligibility($order)
                    : [false, 'Đơn ngoài danh sách đối soát.'];
            }
        }

        $currentStepByOrder = [];
        $canApproveByOrder = [];
        $authUser = auth()->user();
        $authUser?->loadMissing('roles');

        foreach ($orders as $order) {
            $currentStep = $order->approvals
                ->where('status', 'pending')
                ->sortBy(fn ($approval) => $approval->step->step_order ?? PHP_INT_MAX)
                ->first();

            if ($currentStep?->step?->assigned_user_id && $currentStep->step->parallel) {
                $currentStep = $order->approvals->where('status', 'pending')
                    ->where('step.approval_level', $currentStep->step->approval_level)
                    ->firstWhere('step.assigned_user_id', $authUser->id) ?? $currentStep;
            }
            $currentStepByOrder[$order->id] = $currentStep;

            $canApprove = false;
            if ($authUser && $currentStep?->step) {
                $requiredRole = strtolower((string) $currentStep->step->role_slug);
                $canApprove = $requiredRole === 'assigned_user'
                    ? (int) $currentStep->step->assigned_user_id === (int) $authUser->id
                    : $authUser->roles->contains(
                    fn ($role) => strtolower((string) $role->name) === $requiredRole
                );
            }

            $canApproveByOrder[$order->id] = $canApprove;
        }

        $users = User::orderBy('name')->get();
        $teams = Team::orderBy('name')->get(['id', 'name']);
        $statusOptions = collect(OrderStatus::cases())->mapWithKeys(function ($case) {
            return [$case->value => __('orders.statuses.' . $case->value)];
        });

        return view('orders.index', compact(
            'orders',
            'users',
            'teams',
            'statusOptions',
            'totalInvoiceAmount',
            'totalPaidAmount',
            'totalOutstandingAmount',
            'fullyPaidOrders',
            'unpaidOrders',
            'partiallyPaidOrders',
            'currentStepByOrder',
            'canApproveByOrder',
            'pageSizes', 'recentDays', 'canReconcile', 'oldDebtCollections', 'eligibility', 'productStats'
        ));
    }

    public function show(Order $order)
    {
        $settings   = $this->settings;
         $order->load('items.variant.product', 'customer', 'approvals.step', 'approvals.approver', 'transactions', 'histories.user');
        $order->load('items.variant.product', 'customer', 'approvals.step', 'approvals.approver', 'transactions', 'histories.user');

        $approvalService = app(ApprovalService::class);
        $currentPendingApproval = $approvalService->getCurrentPendingStep($order);
        $canApproveCurrentStep = auth()->check()
            ? $approvalService->canApproveCurrentStep($order, auth()->user())
            : false;

        $authUser = auth()->user();
        $canWarehouse = $authUser ? $this->hasAnyRole($authUser, ['warehouse', 'admin']) : false;
        $canShipper = $authUser ? $this->hasAnyRole($authUser, ['shipper', 'admin']) : false;

        $statusLabels = [
            'pending_leader_approval' => __('orders.statuses.pending_leader_approval'),
            'pending_manager_approval' => __('orders.statuses.pending_manager_approval'),
            'approved' => __('orders.statuses.approved'),
            'packing' => __('orders.statuses.packing'),
            'packed' => __('orders.statuses.packed'),
            'shipping' => __('orders.statuses.shipping'),
            'delivered' => __('orders.statuses.delivered'),
            'completed' => __('orders.statuses.completed'),
            'rejected' => __('orders.statuses.rejected'),
            'returned' => __('orders.statuses.returned'),
            'cancelled' => __('orders.statuses.cancelled'),
        ];

        return view('orders.show', compact('order', 'currentPendingApproval', 'canApproveCurrentStep', 'canWarehouse', 'canShipper', 'statusLabels','settings'));
    }

    public function edit(Order $order)
    {
        abort_unless($order->allowsDirectChangesFor(auth()->user()), 403, Order::SALE_LOCK_MESSAGE);
        $order->load([
            'customer.assignedTo',
            'customer.currentOwner',
            'customer.defaultShipper',
            'items.product',
            'items.variant.product',
            'user.roles',
            'shipper',
            'warehouse',
            'returnWarehouse',
            'histories.user',
            'accountingReconciliation',
        ]);

        $authUser = auth()->user();
        $customerQuery = Customer::query()->with('truckStation')->orderBy('name');

        if ($authUser && !$this->hasAnyRole($authUser, ['admin', 'manager', 'leader'])) {
            $customerQuery->where(function ($query) use ($authUser) {
                $query->where('assigned_to', $authUser->id)
                    ->orWhere(function ($fallbackQuery) use ($authUser) {
                        $fallbackQuery->whereNull('assigned_to')
                            ->where('user_id', $authUser->id);
                    });
            });
        }

        $customers = $customerQuery->get();
        $users = User::orderBy('name')->get();
        $shippers = User::query()
            ->whereHas('roles', fn ($query) => $query->whereIn('name', ['shipper', 'manager_shipper']))
            ->orderBy('name')
            ->get();
        $warehouses = Warehouse::query()->orderBy('name')->get();
        $truckStations = TruckStation::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'address', 'phone']);
        $statusOptions = collect(OrderStatus::cases())->mapWithKeys(function ($case) {
            return [$case->value => __('orders.statuses.' . $case->value)];
        });
        $paymentStatusOptions = collect(PaymentStatus::cases())->mapWithKeys(function ($case) {
            return [$case->value => __('orders.payment_statuses.' . $case->value)];
        });
        $deliveryStatusOptions = collect(DeliveryStatus::cases())->mapWithKeys(function ($case) {
            return [$case->value => __('orders.delivery_statuses.' . $case->value)];
        });

        return view('orders.edit', compact(
            'order',
            'customers',
            'users',
            'shippers',
            'warehouses',
            'truckStations',
            'statusOptions',
            'paymentStatusOptions',
            'deliveryStatusOptions'
        ));
    }

    public function update(Request $request, Order $order)
    {
        abort_unless($order->allowsDirectChangesFor(auth()->user()), 403, Order::SALE_LOCK_MESSAGE);
        $authUser = auth()->user();
        $customerRule = Rule::exists('customers', 'id');

        if ($authUser && !$this->hasAnyRole($authUser, ['admin', 'manager', 'leader'])) {
            $customerRule = $customerRule->where(function ($query) use ($authUser) {
                $query->where('assigned_to', $authUser->id)
                    ->orWhere(function ($fallbackQuery) use ($authUser) {
                        $fallbackQuery->whereNull('assigned_to')
                            ->where('user_id', $authUser->id);
                    });
            });
        }

        $validated = $request->validate([
            'customer_id' => ['required', $customerRule],
            'user_id' => ['required', 'exists:users,id'],
            'shipper_id' => ['nullable', 'exists:users,id'],
            'warehouse_id' => ['nullable', 'exists:warehouses,id'],
            'return_warehouse_id' => ['nullable', 'exists:warehouses,id'],
            'status' => ['nullable', 'string'],
            'payment_status' => ['nullable', Rule::in(array_column(PaymentStatus::cases(), 'value'))],
            'delivery_status' => ['nullable', Rule::in(array_column(DeliveryStatus::cases(), 'value'))],
            'recipient_name' => ['nullable', 'string', 'max:255'],
            'recipient_phone' => ['nullable', 'string', 'max:50'],
            'recipient_email' => ['nullable', 'email', 'max:255'],
            'recipient_address' => ['nullable', 'string', 'max:1000'],
            'note' => ['nullable', 'string', 'max:2000'],
            'delivery_date' => [
                'nullable',
                'date',
                'after_or_equal:'.$order->created_at->toDateString(),
            ],
            'delivery_time' => ['nullable', 'string', 'max:255'],
            'actual_weight' => ['nullable', 'numeric', 'min:0'],
            'charge_shipping_fee' => ['nullable', 'boolean'],
            'shipping_fee' => ['nullable', 'numeric', 'min:0'],
            'charge_foam_box_fee' => ['nullable', 'boolean'],
            'foam_box_price' => ['nullable', 'numeric', 'min:0'],
            'amount_paid' => ['nullable', 'numeric', 'min:0'],
            'collected_amount' => ['nullable', 'numeric', 'min:0'],
            'payment_method' => ['nullable', 'string', 'max:100'],
            'return_reason' => ['nullable', 'string', 'max:500'],
            'shipper_note' => ['nullable', 'string', 'max:1000'],
            'use_truck_station' => ['nullable', 'boolean'],
            'truck_station_id' => ['nullable', 'integer', 'exists:truck_stations,id'],
            'truck_station_name' => ['nullable', 'string', 'max:255'],
            'truck_station_address' => ['nullable', 'string', 'max:255'],
            'truck_station_phone' => ['nullable', 'string', 'max:30'],
            'truck_receive_time' => ['nullable', 'string', 'max:255'],
        ]);

        $useTruckStation = $request->boolean('use_truck_station');
        $station = $useTruckStation && ! empty($validated['truck_station_id'])
            ? TruckStation::query()->find($validated['truck_station_id'])
            : null;

        $statusBefore = (string) $order->status;

        $updates = [
            'customer_id' => (int) $validated['customer_id'],
            'user_id' => (int) $validated['user_id'],
            'shipper_id' => $validated['shipper_id'] ?? null,
            'warehouse_id' => $validated['warehouse_id'] ?? null,
            'return_warehouse_id' => $validated['return_warehouse_id'] ?? null,
            'status' => $validated['status'] ?? $order->status,
            'payment_status' => $validated['payment_status'] ?? $order->payment_status,
            'delivery_status' => $validated['delivery_status'] ?? $order->delivery_status,
            'recipient_name' => $validated['recipient_name'] ?? null,
            'recipient_phone' => $validated['recipient_phone'] ?? null,
            'recipient_email' => $validated['recipient_email'] ?? null,
            'recipient_address' => $validated['recipient_address'] ?? null,
            'note' => $validated['note'] ?? null,
            'delivery_date' => $validated['delivery_date'] ?? null,
            'delivery_time' => $validated['delivery_time'] ?? null,
            'actual_weight' => $validated['actual_weight'] ?? null,
            'charge_shipping_fee' => $request->boolean('charge_shipping_fee'),
            'shipping_fee' => $validated['shipping_fee'] ?? null,
            'charge_foam_box_fee' => $request->boolean('charge_foam_box_fee'),
            'foam_box_price' => $validated['foam_box_price'] ?? null,
            'amount_paid' => $validated['amount_paid'] ?? 0,
            'collected_amount' => $validated['collected_amount'] ?? null,
            'payment_method' => $validated['payment_method'] ?? null,
            'return_reason' => $validated['return_reason'] ?? null,
            'shipper_note' => $validated['shipper_note'] ?? null,
            'use_truck_station' => $useTruckStation,
            'truck_station_id' => $useTruckStation ? ($station?->id) : null,
            'truck_station_name' => $useTruckStation ? (trim((string) ($validated['truck_station_name'] ?? '')) ?: $station?->name) : null,
            'truck_station_address' => $useTruckStation ? (trim((string) ($validated['truck_station_address'] ?? '')) ?: $station?->address) : null,
            'truck_station_phone' => $useTruckStation ? (trim((string) ($validated['truck_station_phone'] ?? '')) ?: $station?->phone) : null,
            'truck_receive_time' => $useTruckStation ? (trim((string) ($validated['truck_receive_time'] ?? '')) ?: null) : null,
        ];

        $this->withLockedOrderForEdit($order, function (Order $order) use ($updates, $statusBefore) {
            abort_if($order->status !== $statusBefore, 409, 'Trạng thái đơn đã thay đổi. Vui lòng tải lại.');
            if ($updates['status'] !== $order->status && in_array($updates['status'], [
                ...Order::AWAITING_APPROVAL, Order::STATUS_APPROVED, Order::STATUS_READY_TO_PACK, Order::STATUS_PACKING, 'picking',
            ], true)) {
                abort_if(in_array($order->status, [Order::STATUS_PACKED, Order::STATUS_READY_TO_SHIP, 'ready_to_ship'], true),
                    422, 'Admin cần dùng chức năng mở lại đóng gói và ghi lý do.');
                app(\App\Services\PackedOrderWorkflow::class)->assertCanStart($order);
            }
            $order->forceFill($this->filterExistingColumns('orders', $updates))->save();

            $this->recalculateOrderTotals($order->fresh('items.variant.product'));
            $this->logOrderHistory($order->fresh(), 'update_order', $statusBefore, (string) $order->fresh()->status, 'Cap nhat thong tin don hang');
        });

        return redirect()->route('orders.edit', $order)->with('success', __('orders.buttons.update'));
    }

    public function listVariant(Order $order)
    {
        $order->load('items.variant.product');
        $items = $order->items;
        $total = (float) $items->sum(function ($item) {
            return (float) ($item->total ?? ((float) $item->quantity * (float) $item->price));
        });

        return view('orders.list_variant', compact('items', 'total'));
    }

    public function addVariant(Request $request, Order $order)
    {
        abort_unless($order->allowsDirectChangesFor(auth()->user()), 403, Order::SALE_LOCK_MESSAGE);
        $validated = $request->validate([
            'variant_id' => ['required', 'exists:product_variants,id'],
        ]);

        $variant = ProductVariant::with(['product', 'latestPriceRule'])->findOrFail((int) $validated['variant_id']);
        $this->withLockedOrderForEdit($order, function (Order $order) use ($variant) {
            $existingItem = $order->items()->where('product_variant_id', $variant->id)->first();

            if ($existingItem) {
                $existingItem->increment('quantity');
                $pricingFactor = (bool) ($existingItem->is_priced_by_kg ?? true)
                    ? max(0.01, (float) ($existingItem->unit_weight ?? 1))
                    : 1;
                $existingItem->update([
                    'total_weight' => round((float) ($existingItem->unit_weight ?? 0) * (int) $existingItem->quantity, 3),
                    'total' => (float) $existingItem->price * (int) $existingItem->quantity * $pricingFactor,
                ]);
            } else {
                $price = (float) ($variant->latestPriceRule?->price ?? $variant->final_price ?? $variant->product?->default_price ?? 0);
                $unitWeight = round(max(0.01, $this->resolveVariantKg($variant)), 3);
                $isPricedByKg = $this->resolveVariantPricedByKg($variant);
                $pricingFactor = $isPricedByKg ? $unitWeight : 1;

                $order->items()->create($this->filterExistingColumns('order_items', [
                    'product_id' => $variant->product_id,
                    'product_variant_id' => $variant->id,
                    'quantity' => 1,
                    'price' => $price,
                    'base_price' => $price,
                    'unit_discount' => 0,
                    'discount_type' => 'decrease',
                    'discount_total' => 0,
                    'unit_weight' => $unitWeight,
                    'is_priced_by_kg' => $isPricedByKg,
                    'total_weight' => round($unitWeight, 3),
                    'total' => $price * $pricingFactor,
                ]));
            }

            $this->recalculateOrderTotals($order->fresh('items.variant.product'));
        });

        return response()->noContent();
    }

    public function removeVariant(Request $request, Order $order)
    {
        abort_unless($order->allowsDirectChangesFor(auth()->user()), 403, Order::SALE_LOCK_MESSAGE);
        $validated = $request->validate([
            'variant_id' => ['required', 'exists:product_variants,id'],
        ]);

        $this->withLockedOrderForEdit($order, function (Order $order) use ($validated) {
            $item = $order->items()->where('product_variant_id', (int) $validated['variant_id'])->first();
            if ($item) {
                $item->delete();
                $this->recalculateOrderTotals($order->fresh('items.variant.product'));
            }
        });

        return response()->noContent();
    }

    public function confirm(Order $order)
    {
        $this->assertValidTransition($order, ['pending'], 'confirmed');
        $order->update(['status' => 'confirmed']);

        return back()->with('success', __('orders.messages.confirmed'));
    }

    public function picking(Order $order)
    {
        if (!auth()->check() || !$this->hasAnyRole(auth()->user(), ['warehouse', 'admin'])) {
            abort(403, __('orders.messages.forbidden_warehouse_picking'));
        }

        DB::transaction(function () use ($order) {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            $this->assertValidTransition($order, ['approved'], 'packing');
            app(\App\Services\PackedOrderWorkflow::class)->assertCanStart($order);
            $order->update(['status' => 'packing']);
            $this->logOrderHistory($order, 'warehouse_confirm_pack', 'approved', 'packing', 'Kho xac nhan bat dau dong hang');
        });

        return back()->with('success', __('orders.messages.picking_started'));
    }

    public function completePacking(Request $request, Order $order)
    {
        if (!auth()->check() || !$this->hasAnyRole(auth()->user(), ['warehouse', 'admin'])) {
            abort(403, __('orders.messages.forbidden_warehouse_complete_packing'));
        }

        $request->validate([
            'packed_image' => 'required|image|max:5120',
            'note' => 'nullable|string|max:1000',
        ]);

        try {
            DB::transaction(function () use ($request, $order) {
                $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
                $this->assertValidTransition($locked, ['packing'], 'packed');
                abort_if($locked->deliveryHasStarted() || $locked->trash_at
                    || $locked->warehouse_id !== $order->warehouse_id, 409, 'Đơn đã thay đổi, vui lòng tải lại.');
                $this->rebuildRestoredOrderStockReservation(
                    $locked,
                    $locked->warehouse_id ? (int) $locked->warehouse_id : null
                );
                $locked->update([
                    'status' => 'packed',
                    'packed_image_path' => $request->file('packed_image')->store('orders/packed', 'public'),
                ]);
                $this->logOrderHistory(
                    $locked, 'warehouse_complete_packing', 'packing', 'packed',
                    app(\App\Services\PackedOrderWorkflow::class)->completionNote($locked).' '.$request->input('note')
                );
            });
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            throw $e;
        } catch (\RuntimeException $e) {
            report($e);
            return back()->with('error', 'Không thể hoàn tất đóng gói. Vui lòng kiểm tra tồn kho và thử lại.');
        }

        return back()->with('success', __('orders.messages.packing_completed'));
    }

    public function pickup(Order $order)
    {
        if (!auth()->check() || !$this->hasAnyRole(auth()->user(), ['shipper', 'admin'])) {
            abort(403, __('orders.messages.forbidden_shipper_pickup'));
        }

        $this->assertValidTransition($order, ['packed'], 'shipping');
        $statusBefore = (string) $order->status;

        DB::transaction(function () use ($order) {
            $this->rebuildRestoredOrderStockReservation(
                $order,
                $order->warehouse_id ? (int) $order->warehouse_id : null
            );
            $this->deductReservedStockForOrder($order);
            $order->update([
                'status' => 'shipping',
                'delivery_status' => DeliveryStatus::Shipping->value,
            ]);
        });

        $this->logOrderHistory($order, 'shipper_pickup', $statusBefore, 'shipping', 'Shipper da lay hang');

        return back()->with('success', __('orders.messages.pickup_confirmed'));
    }

    public function ship(Order $order)
    {
        if (!auth()->check() || !$this->hasAnyRole(auth()->user(), ['shipper', 'admin'])) {
            abort(403, __('orders.messages.forbidden_shipper_shipping'));
        }

        $this->assertValidTransition($order, ['packed'], 'shipping');
        $statusBefore = (string) $order->status;
        $order->update([
            'status' => 'shipping',
            'delivery_status' => DeliveryStatus::Shipping->value,
        ]);
        $this->logOrderHistory($order, 'shipper_start_shipping', $statusBefore, 'shipping', 'Shipper bat dau giao hang');

        return back()->with('success', __('orders.messages.shipping_started'));
    }

    public function markDelivered(Request $request, Order $order)
    {
        if (!auth()->check() || !$this->hasAnyRole(auth()->user(), ['shipper', 'admin'])) {
            abort(403, __('orders.messages.forbidden_shipper_delivered'));
        }

        $request->validate([
            'delivered_image' => 'required|image|max:5120',
            'note' => 'nullable|string|max:1000',
        ]);

        $this->assertValidTransition($order, ['shipping'], 'delivered');
        $statusBefore = (string) $order->status;
        $deliveredImagePath = $request->file('delivered_image')->store('orders/delivered', 'public');

        $order->update([
            'status' => 'delivered',
            'delivery_status' => DeliveryStatus::Delivered->value,
            'delivered_image_path' => $deliveredImagePath,
        ]);

        $this->logOrderHistory($order, 'shipper_delivered', $statusBefore, 'delivered', $request->input('note'));

        return back()->with('success', __('orders.messages.delivered_confirmed'));
    }

    public function completePayment(Request $request, Order $order)
    {
        if (!auth()->check() || !$this->hasAnyRole(auth()->user(), ['shipper', 'admin'])) {
            abort(403, __('orders.messages.forbidden_shipper_complete_payment'));
        }

        $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'receipt_image' => 'required|image|max:5120',
            'delivery_image' => 'nullable|image|max:5120',
            'note' => 'nullable|string|max:255',
        ]);

        $this->assertValidTransition($order, ['delivered'], 'completed');

        $netPaid = (float) $order->transactions()->where('type', 'payment')->sum('amount')
            - (float) $order->transactions()->where('type', 'refund')->sum('amount');
        $amount = (float) $request->input('amount');
        $totalAfterPayment = $netPaid + $amount;

        if ($totalAfterPayment + 0.0001 < (float) $order->total) {
            return back()->with('error', __('orders.messages.insufficient_payment_to_complete'));
        }

        $receiptImagePath = $request->file('receipt_image')->store('orders/receipts', 'public');
        $deliveryImagePath = $request->hasFile('delivery_image')
            ? $request->file('delivery_image')->store('orders/delivery-proof', 'public')
            : $order->delivered_image_path;

        $statusBefore = (string) $order->status;

        DB::transaction(function () use ($order, $amount, $request, $receiptImagePath, $deliveryImagePath) {
            Transaction::create([
                'order_id' => $order->id,
                'customer_id' => $order->customer_id,
                'amount' => $amount,
                'type' => 'payment',
                'method' => 'shipper_collection',
                'note' => $request->input('note'),
                'receipt_image_path' => $receiptImagePath,
                'delivery_image_path' => $deliveryImagePath,
            ]);

            $netPaid = (float) $order->transactions()->where('type', 'payment')->sum('amount')
                - (float) $order->transactions()->where('type', 'refund')->sum('amount');

            $order->update([
                'status' => 'completed',
                'payment_status' => PaymentStatus::Paid->value,
                'amount_paid' => $netPaid,
                'amount_due' => max((float) $order->total - $netPaid, 0),
                'delivered_image_path' => $deliveryImagePath,
            ]);
        });

        $this->logOrderHistory($order->fresh(), 'shipper_complete_payment', $statusBefore, 'completed', $request->input('note'));

        return back()->with('success', __('orders.messages.payment_completed'));
    }

    public function refund(Order $order)
    {
        if (!auth()->check() || !$this->hasAnyRole(auth()->user(), ['shipper', 'admin'])) {
            abort(403, __('orders.messages.forbidden_shipper_refund'));
        }

        if (!in_array((string) $order->status, ['delivered', 'shipping'], true)) {
            return back()->with('error', __('orders.messages.refund_only_after_shipping_or_delivered'));
        }

        $statusBefore = (string) $order->status;
        $order->update(['has_return_order' => true]);
        $this->logOrderHistory($order, 'shipper_refund_request', $statusBefore, $statusBefore, 'Tao don hoan tra tu don goc');

        return redirect()->route('order-returns.create', ['order_id' => $order->id]);
    }

    public function complete(Order $order)
    {
        $this->assertValidTransition($order, ['shipping', 'delivered'], 'completed');
        $statusBefore = (string) $order->status;
        $order->update(['status' => 'completed']);
        $this->logOrderHistory($order, 'manual_complete', $statusBefore, 'completed', 'Cap nhat hoan tat thu cong');

        return back()->with('success', __('orders.messages.completed'));
    }

    public function cancel(Order $order)
    {
        $request = request();
        $user = auth()->user();

        if ($request->routeIs('orders.cancel')) {
            abort_unless($user?->isAdmin(), 403);
        } elseif ($request->routeIs('site.orders.cancel')) {
            if (!$user) {
                abort(403);
            }

            $isAdmin = $this->hasAnyRole($user, ['admin']);
            $isOwner = (int) $order->user_id === (int) $user->id;

            if (!$isAdmin && !$isOwner) {
                abort(403);
            }

        }

        abort_unless($user && ($user->isAdmin() || ((int) $order->user_id === (int) $user->id && $order->saleCanModify())),
            403, Order::SALE_LOCK_MESSAGE);
        $allowed = $user->isAdmin() ? Order::CANCELLABLE_STATUSES : Order::SALE_EDITABLE_STATUSES;

        $validated = $request->validate([
            'cancel_reason' => 'nullable|string|max:2000',
            'cancel_images' => 'nullable|array|max:5',
            'cancel_images.*' => 'image|max:5120',
        ]);

        $this->assertValidTransition($order, $allowed, Order::STATUS_CANCELLED);
        $statusBefore = (string) $order->status;
        $reason = trim((string) ($validated['cancel_reason'] ?? ''));

        $imagePaths = [];
        foreach ($request->file('cancel_images', []) as $file) {
            $imagePaths[] = $file->store('orders/cancel', 'public');
        }

        DB::transaction(function () use ($order, $user, $reason, $imagePaths, &$statusBefore, $allowed) {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            abort_unless($user->isAdmin() || ((int) $order->user_id === (int) $user->id && $order->saleCanModify()), 403, Order::SALE_LOCK_MESSAGE);
            $this->assertValidTransition($order, $allowed, Order::STATUS_CANCELLED);
            $statusBefore = (string) $order->status;
            $this->releaseReservedStockForOrder($order);
            $order->update([
                'status' => 'cancelled',
                'cancelled_by' => $user?->id,
                'cancelled_at' => now(),
                'cancel_reason' => $reason !== '' ? $reason : null,
                'cancel_images' => $imagePaths ?: null,
            ]);
        });

        $this->logOrderHistory(
            $order,
            'cancel_order',
            $statusBefore,
            'cancelled',
            $reason !== '' ? ('Huy don hang: ' . $reason) : 'Huy don hang va giai phong booking'
        );

        return back()->with('success', __('orders.messages.cancelled_and_released'));
    }

    public function restoreCancelled(Request $request, Order $order)
    {
        $admin = $request->user();
        abort_unless($admin?->isAdmin(), 403);

        try {
            $restoredStatus = $this->restoreCancelledOrderRecord($order->id, $admin);
        } catch (\RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        $this->syncDailySequenceAndStockSufficiency($order->created_at ?: now());
        $order->refresh();

        $stockMessage = $order->stock_sufficient === false
            ? ' Đơn đang thiếu tồn khả dụng và đã được đánh dấu chờ bổ sung kho.'
            : ' Booking tồn kho đã được khôi phục.';

        return back()->with('success', "Đã phục hồi đơn về trạng thái {$restoredStatus}.{$stockMessage}");
    }

    public function resumeOverdueDelivery(Request $request, Order $order, ShipperAssignmentService $assignmentService)
    {
        $admin = $request->user();
        abort_unless($admin?->isAdmin(), 403);

        try {
            $restoredStatus = $assignmentService->resumeOverdueOrder($order->id, $admin->id, 'admin');
        } catch (\RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', "Đã cho phép đơn tiếp tục xử lý từ công đoạn {$restoredStatus}. Đơn sẽ không tự chuyển sang quá hạn lần nữa.");
    }

    public function restoreAllCancelledFromMonitoring(Request $request)
    {
        $admin = $request->user();
        abort_unless($admin?->isAdmin(), 403);

        $validated = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'date_field' => ['required', Rule::in(['business_date', 'created_at', 'delivery_date'])],
        ]);

        $ordersQuery = Order::query()
            ->where('status', Order::STATUS_CANCELLED)
            ->whereNull('trash_at');
        $this->applyMonitoringRestoreDateFilter(
            $ordersQuery,
            (string) $validated['date'],
            (string) $validated['date_field']
        );

        $ordersToRestore = $ordersQuery->orderBy('id')->get(['id', 'created_at']);
        $restoredCount = 0;
        $skippedCount = 0;
        $affectedDates = [];

        foreach ($ordersToRestore as $orderToRestore) {
            try {
                $this->restoreCancelledOrderRecord((int) $orderToRestore->id, $admin);
                $restoredCount++;
                if ($orderToRestore->created_at) {
                    $affectedDates[$orderToRestore->created_at->toDateString()] = true;
                }
            } catch (\Throwable) {
                $skippedCount++;
            }
        }

        foreach (array_keys($affectedDates) as $affectedDate) {
            $this->syncDailySequenceAndStockSufficiency($affectedDate, true);
        }

        if ($ordersToRestore->isEmpty()) {
            return back()->with('error', 'Không có đơn đã hủy nào trong ngày đã chọn để phục hồi.');
        }

        $message = "Đã phục hồi {$restoredCount}/{$ordersToRestore->count()} đơn đã hủy trong ngày {$validated['date']}.";
        if ($skippedCount > 0) {
            $message .= " Bỏ qua {$skippedCount} đơn không còn đủ điều kiện phục hồi.";
        }

        return back()->with($restoredCount > 0 ? 'success' : 'error', $message);
    }

    private function restoreCancelledOrderRecord(int $orderId, User $admin): string
    {
        return DB::transaction(function () use ($orderId, $admin): string {
            $lockedOrder = Order::query()->lockForUpdate()->findOrFail($orderId);

            if ($lockedOrder->status !== Order::STATUS_CANCELLED) {
                throw new \RuntimeException('Chỉ có thể phục hồi đơn đang ở trạng thái đã hủy.');
            }

            if ($lockedOrder->trash_at !== null) {
                throw new \RuntimeException('Đơn đã nằm trong thùng rác và không thể phục hồi tại đây.');
            }

            $cancellationHistory = $lockedOrder->histories()
                ->where('status_after', Order::STATUS_CANCELLED)
                ->whereNotNull('status_before')
                ->latest('id')
                ->first();
            $restoredStatus = trim((string) $cancellationHistory?->status_before);

            if (!in_array($restoredStatus, Order::RESTORABLE_AFTER_CANCEL_STATUSES, true)) {
                throw new \RuntimeException('Không xác định được trạng thái hợp lệ của đơn trước khi bị hủy.');
            }

            // Clean up any inconsistent leftovers before rebuilding the booking.
            $this->releaseReservedStockForOrder($lockedOrder);
            $this->reserveStockForOrder(
                $lockedOrder,
                $lockedOrder->warehouse_id ? (int) $lockedOrder->warehouse_id : null,
                true
            );

            $lockedOrder->forceFill([
                'status' => $restoredStatus,
                'cancelled_by' => null,
                'cancelled_at' => null,
                'cancel_reason' => null,
                'cancel_images' => null,
                'skip_auto_cancel' => true,
            ])->save();

            $this->logOrderHistory(
                $lockedOrder,
                'restore_cancelled_order',
                Order::STATUS_CANCELLED,
                $restoredStatus,
                'Admin phục hồi đơn đã hủy; booking phần tồn khả dụng và cho phép bổ sung kho sau',
                $admin
            );

            return $restoredStatus;
        });
    }

    private function applyMonitoringRestoreDateFilter(Builder $query, string $date, string $dateField): void
    {
        if ($dateField === 'created_at') {
            $query->whereDate('created_at', $date);
            return;
        }

        if ($dateField === 'delivery_date') {
            $query->whereDate('delivery_date', $date);
            return;
        }

        $query->where(function (Builder $dateQuery) use ($date): void {
            $dateQuery->where(function (Builder $regularOrders) use ($date): void {
                $regularOrders->whereNull('accounting_sales_import_batch_id')
                    ->whereDate('created_at', $date);
            })->orWhere(function (Builder $importedOrders) use ($date): void {
                $importedOrders->whereNotNull('accounting_sales_import_batch_id')
                    ->whereDate('delivery_date', $date);
            });
        });
    }

    public function updateWarehouseFromMonitoring(Request $request, Order $order)
    {
        $manager = $request->user();
        if (!$manager || !$this->hasAnyRole($manager, ['manager', 'manager_sale', 'director', 'admin'])) {
            abort(403, 'Chỉ manager mới có thể chọn kho đóng hàng.');
        }

        $validated = $request->validate([
            'warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
        ]);
        $warehouse = Warehouse::query()
            ->whereKey((int) $validated['warehouse_id'])
            ->where('status', true)
            ->first();

        if (!$warehouse) {
            return back()->withErrors(['warehouse_id' => 'Kho đã ngừng hoạt động hoặc không tồn tại.']);
        }

        try {
            [$orderDate, $oldWarehouseName] = DB::transaction(function () use ($order, $warehouse, $manager): array {
                $lockedOrder = Order::query()
                    ->with(['items.variant', 'warehouse:id,name'])
                    ->lockForUpdate()
                    ->findOrFail($order->id);

                if (!in_array((string) $lockedOrder->status, Order::WAREHOUSE_ASSIGNABLE_STATUSES, true)) {
                    throw new \RuntimeException('Không thể đổi kho vì đơn đã bắt đầu đóng hàng hoặc đã chuyển sang bước tiếp theo.');
                }

                $status = (string) $lockedOrder->status;
                $oldWarehouseName = $lockedOrder->warehouse?->name ?: 'Chưa chọn kho';

                $this->releaseReservedStockForOrder($lockedOrder);
                $this->reserveStockForOrder($lockedOrder, (int) $warehouse->id, true);
                $lockedOrder->forceFill(['warehouse_id' => $warehouse->id])->save();

                $this->logOrderHistory(
                    $lockedOrder,
                    'manager_assign_packing_warehouse',
                    $status,
                    $status,
                    "Manager đổi kho đóng hàng từ {$oldWarehouseName} sang {$warehouse->name}; giữ phần tồn hiện có và cho phép bổ sung kho sau",
                    $manager
                );

                return [$lockedOrder->created_at ?: now(), $oldWarehouseName];
            });
        } catch (\RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        $this->syncDailySequenceAndStockSufficiency($orderDate);
        $order->refresh();

        $stockMessage = $order->stock_sufficient === false
            ? ' Đơn đang thiếu tồn và có thể tiếp tục sau khi bổ sung kho.'
            : '';

        return back()->with('success', "Đã chuyển kho đóng hàng từ {$oldWarehouseName} sang {$warehouse->name}.{$stockMessage}");
    }

    public function toggleStatus(Request $request, Order $order)
    {
        abort_unless($order->allowsDirectChangesFor(auth()->user()), 403, Order::SALE_LOCK_MESSAGE);
        $request->validate([
            'status' => 'nullable|string',
        ]);

        $targetStatus = $request->input('status');
        if (!$targetStatus) {
            $targetStatus = match ($order->status) {
                'pending' => 'confirmed',
                'confirmed' => 'picking',
                'picking' => 'picked_up',
                'picked_up' => 'shipping',
                'shipping' => 'completed',
                default => $order->status,
            };
        }

        return match ($targetStatus) {
            'confirmed' => $this->confirm($order),
            'picking' => $this->picking($order),
            'picked_up' => $this->pickup($order),
            'shipping' => $this->ship($order),
            'completed' => $this->complete($order),
            'cancelled' => $this->cancel($order),
            default => back()->with('error', __('orders.messages.transition_not_supported')),
        };
    }

    private function getManagedWarehouseId(): ?int
    {
        $user = auth()->user();
        if (!$user || !$user->hasRole('warehouse')) {
            return null;
        }

        return $user->warehouse_id ? (int) $user->warehouse_id : null;
    }

    private function getAvailableStock(int $variantId, ?int $warehouseId): int
    {
        if ($warehouseId) {
            $inventory = Inventory::where('product_variant_id', $variantId)
                ->where('warehouse_id', $warehouseId)
                ->first();

            if (!$inventory) {
                return 0;
            }

            return max(0, (int) $inventory->quantity - (int) $inventory->reserved_quantity);
        }

        return (int) Inventory::where('product_variant_id', $variantId)
            ->selectRaw('COALESCE(SUM(quantity - reserved_quantity), 0) as available_sum')
            ->value('available_sum');
    }

    private function syncVariantStockFromInventories(int $variantId): void
    {
        $totalStock = (int) Inventory::where('product_variant_id', $variantId)->sum('quantity');
        ProductVariant::where('id', $variantId)->update(['stock' => $totalStock]);
    }

    public function createOrderFromSchedule(array $items, array $orderData, ApprovalService $approvalService): Order
    {
        return $this->createOrderWithUnifiedStockFlow($items, $orderData, $approvalService);
    }

    private function warehousePermissionsForNewOrder(array $variantsData, array $orderData, ?User $actor): ?array
    {
        $explicit = $orderData['warehouse_product_permissions'] ?? null;
        $fromTemplate = (bool) ($orderData['warehouse_quantity_from_template'] ?? false);
        $useProductDefaults = empty($orderData['special_pickup'])
            && ($actor?->isSalesFlowRole() || $actor?->isAdmin());
        $overrides = $orderData['warehouse_quantity_overrides'] ?? [];
        if (! $fromTemplate && ! $useProductDefaults && ! $overrides) {
            return $explicit;
        }

        $legacyQuantity = (bool) ($orderData['warehouse_can_adjust'] ?? false);
        $permissions = $explicit ?? [];
        $hasNewPermission = false;
        foreach ($variantsData as ['variant' => $variant]) {
            $productId = (int) $variant->product_id;
            if (isset($permissions[$productId])) {
                continue;
            }

            $quantity = $overrides[$productId] ?? ($fromTemplate || $legacyQuantity
                || ($useProductDefaults && $variant->product?->warehouse_quantity_change_default));
            $permissions[$productId] = $explicit === null
                ? ['quantity' => (bool) $quantity, 'inherit_sizes' => true]
                : ['quantity' => (bool) $quantity, 'sizes' => []];
            $hasNewPermission = $hasNewPermission || (bool) $quantity !== ($explicit === null && $legacyQuantity);
        }

        return $hasNewPermission ? $permissions : $explicit;
    }

    private function createOrderWithUnifiedStockFlow(array $items, array $orderData, ApprovalService $approvalService): Order
    {
        if (auth()->check() && auth()->user()->hasRole('warehouse') && !auth()->user()->warehouse_id) {
            throw new \RuntimeException(__('orders.runtime.warehouse_unassigned'));
        }

        $allowBackorder = (bool) ($orderData['allow_backorder'] ?? false);
        $actorUserId = (int) ($orderData['actor_user_id'] ?? auth()->id() ?? 0);
        $actorUser = $actorUserId > 0 ? User::query()->find($actorUserId) : null;

        // Every interactive order uses today's creation date and tomorrow's
        // delivery date. Only admins may explicitly use the business-date
        // exception exposed by the monitoring order form.
        if ($actorUser && !$actorUser->isAdmin()) {
            unset($orderData['created_at']);
            $orderData['delivery_date'] = now()->addDay()->toDateString();
            $orderData['skip_auto_cancel'] = false;
        }

        return DB::transaction(function () use ($items, $orderData, $approvalService, $allowBackorder, $actorUserId, $actorUser) {
            if (!empty($orderData['creation_token'])) {
                // Serialize retries for this sale; distinct tokens remain distinct orders.
                User::query()->whereKey($actorUserId)->lockForUpdate()->firstOrFail();
                $existing = Order::query()
                    ->where('user_id', !empty($orderData['special_pickup']) ? $orderData['user_id'] : $actorUserId)
                    ->where('creation_token', $orderData['creation_token'])
                    ->first();
                if ($existing) {
                    if ($existing->creation_payload_hash !== $orderData['creation_payload_hash']) {
                        throw new \RuntimeException('Lần gửi này đã tạo đơn với nội dung khác. Vui lòng mở form tạo đơn mới.');
                    }
                    return $existing;
                }
            }

            $customer = null;
            $customerId = (int) ($orderData['customer_id'] ?? 0);
            if ($customerId > 0) {
                $customer = Customer::query()->find($customerId);
                if ($customer && $actorUserId > 0 && !(!empty($orderData['special_pickup']) && $actorUser?->isAdmin())) {
                    app(CustomerPriorityService::class)->assertCanCreateOrder($customer, $actorUserId);
                }
            }

            $items = collect($items)
                ->filter(fn ($item) => (int) ($item['quantity'] ?? 0) > 0)
                ->values();

            if ($items->isEmpty()) {
                throw new \RuntimeException(__('orders.runtime.no_valid_items'));
            }

            $managedWarehouseId = $this->getManagedWarehouseId();
            $variantsData = [];
            $subtotalBeforeDiscount = 0;
            $subtotalAfterItemAdjustment = 0;
            $itemDiscountTotal = 0;
            $totalWeight = 0;
            $promotionDate = (string) ($orderData['delivery_date'] ?? now()->toDateString());
            $activePromotions = $customer
                ? CustomerPromotion::query()
                    ->where('customer_id', $customer->id)
                    ->where('active', true)
                    ->whereDate('starts_at', '<=', $promotionDate)
                    ->where(function ($query) use ($promotionDate): void {
                        $query->whereNull('ends_at')->orWhereDate('ends_at', '>=', $promotionDate);
                    })
                    ->get()
                    ->groupBy('product_id')
                    ->map(fn ($rows) => (float) $rows->max('discount_percent'))
                : collect();

            foreach ($items as $item) {
                $variantId = (int) $item['variant_id'];
                $quantity = (int) $item['quantity'];

                $variant = ProductVariant::with('product')->lockForUpdate()->find($variantId);
                if (!$variant) {
                    throw new \RuntimeException(__('orders.runtime.product_not_found'));
                }

                $availableQty = $this->getAvailableStock($variantId, $managedWarehouseId);
                if (!$allowBackorder && $availableQty < $quantity) {
                    throw new \RuntimeException(__('orders.runtime.insufficient_stock', [
                        'sku' => $variant->sku,
                        'available' => $availableQty,
                    ]));
                }

                $rule = $variant->latestPriceRule;
                $catalogPrice = (float) ($rule?->price ?? $variant->final_price);
                $minPrice = \App\Support\OrderPriceBounds::minimum((float) ($rule?->min_price ?? 0));
                $customerAdjustment = empty($orderData['special_pickup']) ? (int) $customer?->selling_price_markup : 0;
                $basePrice = $variant->isSalePriceFixed()
                    ? $catalogPrice
                    : ($customerAdjustment !== 0
                    ? \App\Support\OrderPriceBounds::forCustomer($catalogPrice, $minPrice, $customerAdjustment)
                    : (float) ($item['base_price'] ?? $catalogPrice));

                $unitDiscount = (float) ($item['unit_discount'] ?? 0);
                $unitDiscountType = $this->normalizeDiscountType($item['unit_discount_type'] ?? null);

                $unitDiscount = max(0, $unitDiscount);
                if ($variant->isSalePriceFixed() && abs($unitDiscount) > 0.0001) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'items' => 'Sản phẩm '.$variant->sku.' đang được admin cố định giá bán; Sale không thể tăng/giảm giá khi lên đơn.',
                    ]);
                }
                if ($unitDiscountType === 'decrease') {
                    $maxAllowedDecrease = max($basePrice - $minPrice, 0);
                    if ($unitDiscount > $maxAllowedDecrease) {
                        throw new \RuntimeException('Gia ban SKU ' . ($variant->sku ?: $variant->id) . ' không được thấp hơn giá Min trừ 12.000đ (tối thiểu 0đ).');
                    }
                }

                $price = $unitDiscountType === 'increase'
                    ? ($basePrice + $unitDiscount)
                    : ($basePrice - $unitDiscount);

                $unitDiscount = max(0, $unitDiscount);
                $promotionPercent = (float) ($activePromotions->get((int) $variant->product_id, 0));
                if ($promotionPercent > 0) {
                    $price = round($price * max(0, 1 - min(100, $promotionPercent) / 100), 2);
                    $unitDiscount = max(0, $basePrice - $price);
                    $unitDiscountType = 'decrease';
                }

                $unitWeight = isset($item['unit_weight']) && (float) $item['unit_weight'] > 0
                    ? round((float) $item['unit_weight'], 3)
                    : round(max(0.01, $this->resolveVariantKg($variant)), 3);
                $isPricedByKg = !empty($orderData['special_pickup']) ? (bool) $variant->effective_priced_by_kg : $this->resolveVariantPricedByKg($variant);
                $lineWeight = isset($item['total_weight'])
                    ? round((float) $item['total_weight'], 3) : $unitWeight * $quantity;
                $billableQuantity = $isPricedByKg ? $lineWeight : $quantity;
                $lineDiscount = ($unitDiscountType === 'increase' ? -1 : 1) * $unitDiscount * $billableQuantity;

                $variantsData[] = [
                    'variant' => $variant,
                    'variant_id' => $variantId,
                    'quantity' => $quantity,
                    'base_price' => $basePrice,
                    'company_price_at_order' => $customerAdjustment !== 0 ? $catalogPrice : null,
                    'unit_discount' => $unitDiscount,
                    'discount_type' => $unitDiscountType,
                    'discount_total' => $lineDiscount,
                    'unit_weight' => $unitWeight,
                    'is_priced_by_kg' => $isPricedByKg,
                    'total_weight' => $lineWeight,
                    'price' => $price,
                    'billable_quantity' => $billableQuantity,
                ];

                $subtotalBeforeDiscount += $basePrice * $billableQuantity;
                $subtotalAfterItemAdjustment += $price * $billableQuantity;
                $itemDiscountTotal += $lineDiscount;
                $totalWeight += $lineWeight;
            }

            $orderDiscountType = $this->normalizeDiscountType($orderData['order_discount_type'] ?? null);
            $orderLevelDiscountAmount = max(0, (float) ($orderData['order_discount'] ?? 0));
            if ($orderDiscountType === 'decrease') {
                $orderLevelDiscountAmount = min($orderLevelDiscountAmount, $subtotalAfterItemAdjustment);
            }
            $orderLevelDiscount = $orderDiscountType === 'increase'
                ? -1 * $orderLevelDiscountAmount
                : $orderLevelDiscountAmount;

            $defaultCustomerShippingFee = $this->resolveCustomerShippingFee($customer);
            $shippingFee = array_key_exists('shipping_fee', $orderData)
                ? round(max(0, (float) $orderData['shipping_fee']), 2)
                : ($defaultCustomerShippingFee ?? 0.0);
            $chargeShippingFee = array_key_exists('charge_shipping_fee', $orderData)
                ? (bool) $orderData['charge_shipping_fee']
                : true;
            if (!array_key_exists('charge_shipping_fee', $orderData) && $defaultCustomerShippingFee !== null) {
                $chargeShippingFee = true;
            }

            $productTotal = max($subtotalAfterItemAdjustment - $orderLevelDiscount, 0);
            $chargeVat = (bool) ($orderData['charge_vat'] ?? false);
            $vatPercent = $chargeVat
                ? round(min(max((float) ($orderData['vat_percent'] ?? 0), 0), 100), 2)
                : 0.0;
            $vatAmount = $chargeVat ? round($productTotal * $vatPercent / 100, 2) : 0.0;
            $collectCustomerShippingFee = (bool) ($orderData['collect_customer_shipping_fee'] ?? false);
            $customerShippingFee = $collectCustomerShippingFee
                ? round(max(0, (float) ($orderData['customer_shipping_fee'] ?? 0)), 2)
                : 0.0;

            $manualRows = app(\App\Services\OrderFeeService::class)->manualRows($orderData['manual_fees'] ?? [], $productTotal);
            $total = $productTotal
                + \App\Services\OrderFeeService::net($manualRows)
                + ($chargeShippingFee ? $shippingFee : 0)
                + $vatAmount
                + $customerShippingFee;
            if ($total < 0) {
                throw \Illuminate\Validation\ValidationException::withMessages(['manual_fees' => 'Chiết khấu vượt tổng tiền đơn hàng. Vui lòng kiểm tra lại.']);
            }
            $totalDiscount = $itemDiscountTotal + $orderLevelDiscount;

            $commissionPercentSnapshot = $customer
                ? (float) ($customer->commission_percent ?? 0)
                : 0.0;
            $commissionAmountSnapshot = round(($total * $commissionPercentSnapshot) / 100, 2);

            $isBusinessDateException = isset($orderData['created_at'])
                && Order::isNonCurrentBusinessDate($orderData['created_at']);
            $permissions = $this->warehousePermissionsForNewOrder($variantsData, $orderData, $actorUser);
            $orderInsert = $this->filterExistingColumns('orders', [
                'creation_token' => $orderData['creation_token'] ?? null,
                'creation_payload_hash' => $orderData['creation_payload_hash'] ?? null,
                'customer_id' => $orderData['customer_id'] ?? null,
                'user_id' => $orderData['user_id'] ?? auth()->id(),
                'shipper_id' => $orderData['shipper_id'] ?? $customer?->default_shipper_id,
                'warehouse_product_permissions' => $permissions,
                'warehouse_can_adjust' => (bool) ($orderData['warehouse_can_adjust'] ?? false),
                'warehouse_allowed_sizes' => $orderData['warehouse_allowed_sizes'] ?? null,
                'recipient_name' => $orderData['recipient_name'] ?? null,
                'recipient_phone' => $orderData['recipient_phone'] ?? null,
                'recipient_email' => $orderData['recipient_email'] ?? null,
                'recipient_address' => $orderData['recipient_address'] ?? null,
                'delivery_time' => $orderData['delivery_time'] ?? null,
                'delivery_time_note' => $orderData['delivery_time_note'] ?? null,
                'delivery_date' => $orderData['delivery_date'] ?? now()->addDay()->toDateString(),
                'use_truck_station' => array_key_exists('use_truck_station', $orderData)
                    ? (bool) $orderData['use_truck_station']
                    : null,
                'truck_station_id' => $orderData['truck_station_id'] ?? null,
                'truck_station_name' => $orderData['truck_station_name'] ?? null,
                'truck_station_address' => $orderData['truck_station_address'] ?? null,
                'truck_station_phone' => $orderData['truck_station_phone'] ?? null,
                'truck_receive_time' => $orderData['truck_receive_time'] ?? null,
                'note' => $orderData['note'] ?? null,
                'warehouse_note' => $orderData['warehouse_note'] ?? null,
                'status' => $orderData['status'] ?? OrderStatus::Pending->value,
                'payment_status' => $orderData['payment_status'] ?? PaymentStatus::Unpaid->value,
                'delivery_status' => $orderData['delivery_status'] ?? DeliveryStatus::NotShipped->value,
                'charge_shipping_fee' => $chargeShippingFee,
                'shipping_fee' => $chargeShippingFee ? $shippingFee : 0,
                'charge_vat' => $chargeVat,
                'vat_percent' => $vatPercent,
                'vat_amount' => $vatAmount,
                'collect_customer_shipping_fee' => $collectCustomerShippingFee,
                'customer_shipping_fee' => $customerShippingFee,
                'total' => $total,
                'commission_percent_snapshot' => $commissionPercentSnapshot,
                'commission_amount_snapshot' => $commissionAmountSnapshot,
                'subtotal_amount' => $subtotalBeforeDiscount,
                'item_discount_total' => $itemDiscountTotal,
                'extra_discount_total' => $orderLevelDiscount,
                'total_discount' => $totalDiscount,
                'order_discount' => $orderLevelDiscountAmount,
                'order_discount_type' => $orderDiscountType,
                'total_weight' => round($totalWeight, 3),
                'skip_auto_cancel' => (bool) ($orderData['skip_auto_cancel'] ?? false) || $isBusinessDateException,
            ]);

            if (isset($orderData['created_at'])) {
                $orderInsert['created_at'] = $orderData['created_at'];
            }

            if ($this->hasColumn('orders', 'code')) {
                $orderInsert['code'] = 'ORD-' . strtoupper(substr(bin2hex(random_bytes(5)), 0, 10));
            }

            $order = new Order();
            $order->forceFill($orderInsert);
            $order->save();
            if ($manualRows) {
                $order->additionalFees()->createMany($manualRows);
                $order->unsetRelation('additionalFees');
            }

            if ($customer && !empty($orderData['remember_delivery_time_note'])) {
                $customer->update(['delivery_time_note' => $order->delivery_time_note]);
            }

            if (array_key_exists('old_debt_amount', $orderData)) {
                app(OrderOldDebtCollection::class)->recordForNewOrder(
                    $order, $orderData['old_debt_amount'], $orderData['remember_old_debt_default'] ?? false
                );
            }

            foreach ($variantsData as $info) {
                $itemInsert = $this->filterExistingColumns('order_items', [
                    'product_id' => $info['variant']->product_id,
                    'product_variant_id' => $info['variant_id'],
                    'quantity' => $info['quantity'],
                    'price' => $info['price'],
                    'base_price' => $info['base_price'],
                    'company_price_at_order' => $info['company_price_at_order'],
                    'unit_discount' => $info['unit_discount'],
                    'discount_type' => $info['discount_type'],
                    'discount_total' => $info['discount_total'],
                    'unit_weight' => $info['unit_weight'],
                    'is_priced_by_kg' => $info['is_priced_by_kg'],
                    'total_weight' => round($info['total_weight'], 3),
                    'total' => $info['price'] * $info['billable_quantity'],
                ]);

                $order->items()->create($itemInsert);
            }

            if (!empty($orderData['special_pickup'])) {
                app(\App\Services\SpecialWarehousePickupService::class)->completeCreatedOrder($order, $orderData['special_pickup'], $actorUser);
                if ($customer && $actorUserId > 0 && !$actorUser->isAdmin()) app(CustomerPriorityService::class)->onOrderCreated($customer, $order->fresh(), $actorUserId);
                return $order->fresh();
            }

            // OMS flow: create order => reserve stock only, not deduct on-hand yet.
            $this->reserveStockForOrder($order, $managedWarehouseId, $allowBackorder);

            $approvalService->initOrderApproval($order);

            $order->refresh();
            $this->logOrderHistory($order, 'create_order', null, (string) $order->status, 'Sale tao don hang', $actorUser);

            if ($order->shipper_id) {
                $this->logOrderHistory(
                    $order,
                    'shipper_auto_assigned',
                    (string) $order->status,
                    (string) $order->status,
                    'Tự động gán shipper cố định của khách hàng',
                    $actorUser
                );
            }

            if ($customer && $actorUserId > 0) {
                app(CustomerPriorityService::class)->onOrderCreated($customer, $order, $actorUserId);
            }

            // Cập nhật thứ tự ưu tiên trong ngày + trạng thái đủ/thiếu hàng cho toàn bộ đơn cùng ngày.
            $this->syncDailySequenceAndStockSufficiency($order->created_at ?: now());

            return $order;
        });
    }

    /**
     * Recompute FIFO queue by day to persist:
     * - orders.daily_sequence
     * - orders.stock_sufficient (1/0)
     * - orders.stock_shortage_detail (nullable json)
     *
     * When preserving the sequence, existing priority numbers determine the
     * stock-allocation order and only the stock fields are recalculated.
     */
    public function syncDailySequenceAndStockSufficiency(
        Carbon|string $date,
        bool $preserveDailySequence = false
    ): void
    {
        $dateString = $date instanceof Carbon ? $date->toDateString() : Carbon::parse($date)->toDateString();

        $queueStatuses = [
            'pending',
            'draft',
            'pending_leader_approval',
            'pending_manager_approval',
            'pending_warehouse_approval',
            Order::STATUS_ORDER_PLACED,
            'approved',
            Order::STATUS_READY_TO_PACK,
            Order::STATUS_PACKING,
            'packed',
            Order::STATUS_READY_TO_SHIP,
        ];

        $ordersQuery = Order::query()
            ->with(['items.variant.product', 'items.product'])
            ->whereDate('created_at', $dateString)
            ->whereIn('status', $queueStatuses);

        if ($preserveDailySequence) {
            $ordersQuery
                ->orderByRaw('CASE WHEN daily_sequence IS NULL THEN 1 ELSE 0 END')
                ->orderBy('daily_sequence', 'asc');
        }

        $orders = $ordersQuery
            ->orderBy('created_at', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        if ($orders->isEmpty()) {
            return;
        }

        $variantIds = $orders
            ->flatMap(fn (Order $order) => $order->items->pluck('product_variant_id'))
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        if ($variantIds->isEmpty()) {
            return;
        }

        $orderItemIds = $orders
            ->flatMap(fn (Order $order) => $order->items->pluck('id'))
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        $availableByVariant = Inventory::query()
            ->selectRaw('product_variant_id, COALESCE(SUM(quantity - reserved_quantity), 0) as available_qty')
            ->whereIn('product_variant_id', $variantIds->all())
            ->groupBy('product_variant_id')
            ->pluck('available_qty', 'product_variant_id')
            ->map(fn ($v) => (float) $v)
            ->all();

        $todayReservedByVariant = [];
        if ($orderItemIds->isNotEmpty()) {
            $todayReservedByVariant = InventoryReservation::query()
                ->join('inventories', 'inventories.id', '=', 'inventory_reservations.inventory_id')
                ->whereIn('inventory_reservations.order_item_id', $orderItemIds->all())
                ->selectRaw('inventories.product_variant_id, COALESCE(SUM(inventory_reservations.quantity), 0) as qty')
                ->groupBy('inventories.product_variant_id')
                ->pluck('qty', 'inventories.product_variant_id')
                ->map(fn ($v) => (float) $v)
                ->all();
        }

        $remainingByVariant = [];
        foreach ($variantIds as $variantId) {
            $variantId = (int) $variantId;
            $remainingByVariant[$variantId] = max(
                0,
                (float) ($availableByVariant[$variantId] ?? 0) + (float) ($todayReservedByVariant[$variantId] ?? 0)
            );
        }

        $sequence = 0;
        foreach ($orders as $order) {
            $sequence++;
            $shortages = [];
            $pendingDeductions = [];

            foreach ($order->items as $item) {
                $variantId = (int) $item->product_variant_id;
                $requiredQty = (float) ($item->quantity ?? 0);

                if ($variantId <= 0 || $requiredQty <= 0) {
                    continue;
                }

                $availableQty = (float) ($remainingByVariant[$variantId] ?? 0);

                if ($availableQty < $requiredQty) {
                    $shortages[] = [
                        'order_id' => (int) $order->id,
                        'order_code' => (string) ($order->code ?? ('#' . $order->id)),
                        'order_item_id' => (int) $item->id,
                        'variant_id' => $variantId,
                        'variant_name' => (string) ($item->variant?->name ?? $item->product?->name ?? ('SP #' . $variantId)),
                        'required_qty' => $requiredQty,
                        'available_qty' => $availableQty,
                        'short_qty' => round($requiredQty - $availableQty, 3),
                    ];
                } else {
                    $pendingDeductions[$variantId] = ($pendingDeductions[$variantId] ?? 0) + $requiredQty;
                }
            }

            $isSufficient = empty($shortages);
            if ($isSufficient) {
                foreach ($pendingDeductions as $variantId => $consumeQty) {
                    $remainingByVariant[$variantId] = max(0, (float) ($remainingByVariant[$variantId] ?? 0) - (float) $consumeQty);
                }
            }

            $orderUpdate = [
                'stock_sufficient' => $isSufficient ? 1 : 0,
                'stock_shortage_detail' => $isSufficient ? null : $shortages,
                'stock_alert_status' => $isSufficient ? 'ready' : 'waiting_stock',
            ];
            if (!$preserveDailySequence) {
                $orderUpdate['daily_sequence'] = $sequence;
            }

            $order->update($this->filterExistingColumns('orders', $orderUpdate));
        }
    }

    private function parseWeightToKg(?string $value): float
    {
        if (!$value) {
            return 0.0;
        }

        if (!preg_match('/([0-9]+(?:[\.,][0-9]+)?)/', $value, $matches)) {
            return 0.0;
        }

        $weight = (float) str_replace(',', '.', $matches[1]);
        $normalized = mb_strtolower($value);

        if (str_contains($normalized, 'g') && !str_contains($normalized, 'kg')) {
            return round($weight / 1000, 3);
        }

        return round($weight, 3);
    }

    private function recalculateOrderTotals(Order $order): void
    {
        $order->loadMissing('items');

        $billableQuantity = static function ($item): float {
            $quantity = (int) $item->quantity;
            if (! ($item->is_priced_by_kg ?? true)) {
                return $quantity;
            }

            return (float) $item->total_weight > 0
                ? (float) $item->total_weight
                : $quantity * max(0.01, (float) ($item->unit_weight ?? 1));
        };

        $subtotalAmount = (float) $order->items->sum(fn ($item) =>
            (float) ($item->base_price ?? $item->price ?? 0) * $billableQuantity($item)
        );

        $itemDiscountTotal = (float) $order->items->sum(function ($item) use ($billableQuantity) {
            if ($item->discount_total !== null) {
                return (float) $item->discount_total;
            }

            $amount = (float) ($item->unit_discount ?? 0) * $billableQuantity($item);
            $type = strtolower((string) ($item->discount_type ?? 'decrease'));

            return $type === 'increase' ? -1 * $amount : $amount;
        });

        $subtotalAfterItemDiscount = (float) $order->items->sum(function ($item) use ($billableQuantity) {
            if ($item->total !== null) {
                return (float) $item->total;
            }

            return (float) $item->price * $billableQuantity($item);
        });

        $orderLevelDiscountAmount = (float) ($order->order_discount ?? 0);
        $orderLevelDiscountType = $this->normalizeDiscountType($order->order_discount_type ?? null);
        $orderLevelDiscount = $orderLevelDiscountType === 'increase'
            ? -1 * $orderLevelDiscountAmount
            : $orderLevelDiscountAmount;

        if ($orderLevelDiscountAmount <= 0 && $order->extra_discount_total !== null) {
            $orderLevelDiscount = (float) $order->extra_discount_total;
            $orderLevelDiscountType = $orderLevelDiscount < 0 ? 'increase' : 'decrease';
            $orderLevelDiscountAmount = abs($orderLevelDiscount);
        }

        if ($orderLevelDiscountType === 'decrease') {
            $orderLevelDiscountAmount = min($orderLevelDiscountAmount, max(0, $subtotalAfterItemDiscount));
            $orderLevelDiscount = $orderLevelDiscountAmount;
        }

        $totalWeight = (float) $order->items->sum(function ($item) {
            return (float) ($item->total_weight ?? 0);
        });

        $productTotal = max($subtotalAfterItemDiscount - $orderLevelDiscount, 0);
        $vatAmount = $order->resolvedVatAmount($productTotal);
        $customerShippingFee = (bool) ($order->collect_customer_shipping_fee ?? false)
            ? max(0, (float) ($order->customer_shipping_fee ?? 0))
            : 0.0;
        $assignedShippingFee = (bool) ($order->charge_shipping_fee ?? false)
            ? max(0, (float) ($order->shipping_fee ?? 0))
            : 0.0;

        $order->update($this->filterExistingColumns('orders', [
            'subtotal_amount' => $subtotalAmount,
            'item_discount_total' => $itemDiscountTotal,
            'extra_discount_total' => $orderLevelDiscount,
            'order_discount' => $orderLevelDiscountAmount,
            'order_discount_type' => $orderLevelDiscountType,
            'total_discount' => $itemDiscountTotal + $orderLevelDiscount,
            'total_weight' => round($totalWeight, 3),
            'vat_amount' => $vatAmount,
            'total' => max(0, $productTotal + $vatAmount + $customerShippingFee + $assignedShippingFee
                + \App\Services\OrderFeeService::net($order->additionalFees)),
        ]));
    }

    private function reserveStockForOrder(Order $order, ?int $managedWarehouseId, bool $allowBackorder = false): void
    {
        $order->loadMissing('items.variant');

        foreach ($order->items as $item) {
            $variantId = (int) $item->product_variant_id;
            $reserveQty = (int) $item->quantity;

            if ($managedWarehouseId) {
                $inventory = Inventory::lockForUpdate()
                    ->where('product_variant_id', $variantId)
                    ->where('warehouse_id', $managedWarehouseId)
                    ->first();

                if (!$inventory) {
                    if ($allowBackorder) {
                        continue;
                    }

                    throw new \RuntimeException(__('orders.runtime.no_inventory_for_booking', [
                        'sku' => $item->variant->sku ?? $variantId,
                    ]));
                }

                $available = max(0, (int) $inventory->quantity - (int) $inventory->reserved_quantity);
                if ($available < $reserveQty) {
                    if ($allowBackorder) {
                        $reserveQty = $available;
                    } else {
                        throw new \RuntimeException(__('orders.runtime.no_available_stock_for_booking', [
                            'sku' => $item->variant->sku ?? $variantId,
                        ]));
                    }
                }

                if ($reserveQty <= 0) {
                    continue;
                }

                $inventory->reserved_quantity += $reserveQty;
                $inventory->save();

                InventoryReservation::create([
                    'order_item_id' => $item->id,
                    'inventory_id' => $inventory->id,
                    'quantity' => $reserveQty,
                ]);
            } else {
                $inventories = Inventory::lockForUpdate()
                    ->where('product_variant_id', $variantId)
                    ->orderByDesc('quantity')
                    ->get();

                if ($inventories->isEmpty()) {
                    if ($allowBackorder) {
                        continue;
                    }

                    throw new \RuntimeException(__('orders.runtime.no_available_stock_for_booking', [
                        'sku' => $item->variant->sku ?? $variantId,
                    ]));
                }

                $remaining = $reserveQty;
                foreach ($inventories as $inventory) {
                    if ($remaining <= 0) {
                        break;
                    }

                    $available = max(0, (int) $inventory->quantity - (int) $inventory->reserved_quantity);
                    if ($available <= 0) {
                        continue;
                    }

                    $reservedNow = min($available, $remaining);
                    $inventory->reserved_quantity += $reservedNow;
                    $inventory->save();

                    InventoryReservation::create([
                        'order_item_id' => $item->id,
                        'inventory_id' => $inventory->id,
                        'quantity' => $reservedNow,
                    ]);

                    $remaining -= $reservedNow;
                }

                if (!$allowBackorder && $remaining > 0) {
                    throw new \RuntimeException(__('orders.runtime.no_available_stock_for_booking', [
                        'sku' => $item->variant->sku ?? $variantId,
                    ]));
                }
            }
        }
    }

    /**
     * A restored order may initially reserve only the available part of its stock.
     * Before completing warehouse work, rebuild a full reservation after stock-in.
     */
    public function rebuildRestoredOrderStockReservation(
        Order $order,
        ?int $warehouseId,
        ?string $packingDate = null
    ): void
    {
        if (! $order->skip_auto_cancel) {
            return;
        }

        DB::transaction(function () use ($order, $warehouseId, $packingDate): void {
            $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);
            $this->releaseReservedStockForOrder($lockedOrder);

            $effectivePackingDate = $packingDate
                ?? ($lockedOrder->accounting_sales_import_batch_id && $lockedOrder->delivery_date
                    ? $lockedOrder->delivery_date->toDateString()
                    : $lockedOrder->created_at?->toDateString());

            // Historical orders were already validated against the closing
            // stock and FIFO queue of their own packing date. A reservation
            // from a later date must not block them here.
            if ($effectivePackingDate && Carbon::parse($effectivePackingDate)->startOfDay()->lt(Carbon::today())) {
                return;
            }

            $this->reserveStockForOrder($lockedOrder, $warehouseId);
        });
    }

    private function deductReservedStockForOrder(Order $order): void
    {
        $order->loadMissing('items.variant');

        foreach ($order->items as $item) {
            $reservations = InventoryReservation::where('order_item_id', $item->id)->lockForUpdate()->get();

            foreach ($reservations as $reservation) {
                $inventory = Inventory::lockForUpdate()->find($reservation->inventory_id);
                if (!$inventory) {
                    continue;
                }

                if ($inventory->quantity < $reservation->quantity || $inventory->reserved_quantity < $reservation->quantity) {
                    throw new \RuntimeException(__('orders.runtime.invalid_booking_data'));
                }

                $inventory->quantity -= $reservation->quantity;
                $inventory->reserved_quantity -= $reservation->quantity;
                $inventory->save();

                InventoryMovement::create([
                    'inventory_id' => $inventory->id,
                    'quantity' => -$reservation->quantity,
                    'type' => 'export',
                    'reference_id' => $order->id,
                    'reference_type' => Order::class,
                    'user_id' => auth()->id(),
                ]);

                $this->syncVariantStockFromInventories((int) $inventory->product_variant_id);
            }

            InventoryReservation::where('order_item_id', $item->id)->delete();
        }
    }

    private function releaseReservedStockForOrder(Order $order): void
    {
        $order->loadMissing('items');

        foreach ($order->items as $item) {
            $reservations = InventoryReservation::where('order_item_id', $item->id)->lockForUpdate()->get();
            foreach ($reservations as $reservation) {
                $inventory = Inventory::lockForUpdate()->find($reservation->inventory_id);
                if ($inventory) {
                    $inventory->reserved_quantity = max(0, (int) $inventory->reserved_quantity - (int) $reservation->quantity);
                    $inventory->save();
                }
            }

            InventoryReservation::where('order_item_id', $item->id)->delete();
        }
    }

    private function assertValidTransition(Order $order, array $allowedCurrentStatuses, string $targetStatus): void
    {
        if (!in_array((string) $order->status, $allowedCurrentStatuses, true)) {
            abort(422, __('orders.messages.invalid_transition', ['from' => $order->status, 'to' => $targetStatus]));
        }
    }
}
