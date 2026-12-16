<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\CustomerShippingFeeHistory;
use App\Models\Inventory;
use App\Models\InventoryDocument;
use App\Models\InventoryMovement;
use App\Models\InventoryReservation;
use App\Models\Order;
use App\Models\OrderHistory;
use App\Models\OrderReturn;
use App\Models\ProductVariant;
use App\Models\ReturnItem;
use App\Models\ShipperDispatchHistory;
use App\Models\Transaction;
use App\Models\TransactionCategory;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseDispatchSlip;
use App\Models\WarehouseDispatchSlipEntry;
use App\Models\WarehouseTransfer;
use App\Services\ShipperAssignmentService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class ShipperDashboardController extends Controller
{
    public function __construct()
    {
        $this->middleware(['auth', 'role:shipper,manager_shipper,account,accountant,accounting,admin']);
    }

    /**
     * Chuyển đơn sang kho khác (cập nhật warehouse_id)
     */
    public function transferToWarehouse(Request $request, Order $order)
    {
        $this->authorizeManagerShipper();

        $request->validate([
            'warehouse_id' => 'required|exists:warehouses,id',
        ]);

        $warehouseId = (int) $request->input('warehouse_id');
        $warehouse = Warehouse::findOrFail($warehouseId);

        // Cập nhật kho đích cho đơn
        $order->update([
            'warehouse_id' => $warehouse->id,
        ]);

        // Ghi lịch sử
        OrderHistory::create([
            'order_id' => $order->id,
            'action' => 'transfer_to_warehouse',
            'user_id' => Auth::id(),
            'role' => 'manager_shipper',
            'status_before' => $order->status,
            'status_after' => $order->status,
            'note' => 'Chuyển tới kho: '.$warehouse->name,
        ]);

        return back()->with('success', 'Đã chuyển đơn #'.$order->code.' tới kho '.$warehouse->name.' thành công!');
    }

    private function assignmentOrderingDate(Request $request): string
    {
        return $request->filled('date')
            ? Carbon::parse($request->input('date'))->toDateString()
            : Carbon::today()->toDateString();
    }

    private function assignmentMutationResponse(Request $request, string $message)
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => $message]);
        }

        return back()->with('success', $message);
    }

    public function constrainAvailableReadyOrder($query, ?int $shipperId = null): void
    {
        $query->where('shipper_id', $shipperId ?? Auth::id())
            ->where(function ($statusQuery) {
                $statusQuery->whereIn('status', [Order::STATUS_READY_TO_SHIP, Order::STATUS_PACKED])
                    ->orWhere(function ($returnQuery) {
                        $returnQuery->where('status', Order::STATUS_APPROVED)
                            ->where('is_return_order', true);
                    })
                    ->orWhere(function ($importedOrderQuery): void {
                        // Imported accounting orders are financially completed before
                        // their physical delivery is replayed. A received warehouse
                        // transfer only completes the inter-warehouse leg; the order
                        // still has to be accepted and delivered to the customer.
                        $importedOrderQuery
                            ->where('status', Order::STATUS_COMPLETED)
                            ->whereNotNull('accounting_sales_import_batch_id')
                            ->where('needs_operational_completion', true)
                            ->whereHas('warehouseTransfers', fn ($transferQuery) => $transferQuery
                                ->where('status', WarehouseTransfer::STATUS_RECEIVED_COMPLETED));
                    });
            });

        // Restored exception orders were explicitly reopened by an admin and
        // must be able to resume from packing through delivery. Their previous
        // schedule confirmation may have been invalidated by the cancellation,
        // so the assigned shipper must not be blocked from receiving them.
        $query->where(function ($scheduleQuery): void {
            $scheduleQuery->where('skip_auto_cancel', true)
                ->orWhere(function ($confirmedQuery): void {
                    $this->constrainConfirmedDeliverySchedule($confirmedQuery);
                });
        });

        $query->whereDoesntHave('histories', fn ($historyQuery) => $historyQuery
            ->whereIn('action', $this->customerDeliveryCompletionActions()));

        $this->constrainNoActiveWarehouseTransfer($query);
    }

    private function constrainConfirmedDeliverySchedule($query): void
    {
        $query->whereExists(function ($historyQuery) {
            $historyQuery->selectRaw('1')
                ->from('order_histories as latest_schedule_history')
                ->whereColumn('latest_schedule_history.order_id', 'orders.id')
                ->where('latest_schedule_history.action', 'schedule_confirmed')
                ->whereRaw(
                    'latest_schedule_history.id = (
                        select oh2.id
                        from order_histories as oh2
                        where oh2.order_id = orders.id
                          and oh2.action in ("schedule_created", "schedule_confirmed", "schedule_rejected", "schedule_revoked")
                        order by oh2.created_at desc, oh2.id desc
                        limit 1
                    )'
                );
        });
    }

    private function constrainNoActiveWarehouseTransfer($query): void
    {
        $query->whereDoesntHave('warehouseTransfers', function ($transferQuery) {
            $transferQuery->whereIn('status', [
                WarehouseTransfer::STATUS_PENDING_SHIPPER_PICKUP,
                WarehouseTransfer::STATUS_IN_TRANSIT,
                WarehouseTransfer::STATUS_DELIVERED_WAITING_RECEIVE,
            ]);
        });
    }

    private function reorderShipperDailySequences(int $shipperId, string $dateString): void
    {
        $orders = Order::query()
            ->where('shipper_id', $shipperId)
            ->where(fn ($query) => $this->constrainAssignmentStatuses($query))
            ->forWorkflowDate($dateString)
            ->orderByRaw('CASE WHEN daily_sequence IS NULL THEN 1 ELSE 0 END')
            ->orderBy('daily_sequence', 'asc')
            ->orderByRaw("CASE WHEN delivery_time IS NULL OR delivery_time = '' THEN 1 ELSE 0 END")
            ->orderBy('delivery_time', 'asc')
            ->orderBy('created_at', 'asc')
            ->orderBy('id', 'asc')
            ->lockForUpdate()
            ->get();

        $sequence = 0;
        foreach ($orders as $order) {
            $sequence++;
            $order->update(['daily_sequence' => $sequence]);
        }
    }

    private function moveOrderWithinShipper(Order $order, int $direction, string $dateString): void
    {
        abort_if(! $order->shipper_id, 422, 'Đơn chưa được gán cho shipper nào.');
        abort_if(! $this->isAssignmentEligible($order), 422, 'Đơn chưa ở trạng thái có thể sắp xếp.');

        DB::transaction(function () use ($order, $direction, $dateString): void {
            $this->reorderShipperDailySequences((int) $order->shipper_id, $dateString);

            $orders = Order::query()
                ->where('shipper_id', $order->shipper_id)
                ->where(fn ($query) => $this->constrainAssignmentStatuses($query))
                ->forWorkflowDate($dateString)
                ->orderBy('daily_sequence', 'asc')
                ->orderBy('created_at', 'asc')
                ->orderBy('id', 'asc')
                ->lockForUpdate()
                ->get()
                ->values();

            $currentIndex = $orders->search(fn (Order $item) => (int) $item->id === (int) $order->id);
            if ($currentIndex === false) {
                return;
            }

            $targetIndex = $direction < 0 ? $currentIndex - 1 : $currentIndex + 1;
            if (! isset($orders[$targetIndex])) {
                return;
            }

            $movedOrder = $orders[$currentIndex];
            $neighborOrder = $orders[$targetIndex];
            [$orders[$currentIndex], $orders[$targetIndex]] = [$neighborOrder, $movedOrder];

            foreach ($orders as $index => $item) {
                $item->update(['daily_sequence' => $index + 1]);
            }
        });
    }

    // Di chuyển đơn lên trên trong danh sách shipper
    public function moveOrderUp(Request $request, Order $order)
    {
        $this->authorizeManagerShipper();

        $dateString = $this->assignmentOrderingDate($request);
        $this->moveOrderWithinShipper($order, -1, $dateString);

        return $this->assignmentMutationResponse($request, 'Đã đưa đơn #'.($order->code ?: $order->id).' lên trên.');
    }

    // Di chuyển đơn xuống dưới trong danh sách shipper
    public function moveOrderDown(Request $request, Order $order)
    {
        $this->authorizeManagerShipper();

        $dateString = $this->assignmentOrderingDate($request);
        $this->moveOrderWithinShipper($order, 1, $dateString);

        return $this->assignmentMutationResponse($request, 'Đã đưa đơn #'.($order->code ?: $order->id).' xuống dưới.');
    }

    public function moveOwnScheduleUp(Request $request, Order $order)
    {
        $currentUser = Auth::user();
        $canManageAny = $currentUser && ($currentUser->hasRole('manager_shipper') || $currentUser->hasRole('admin'));

        if (! $canManageAny && (int) ($order->shipper_id ?? 0) !== (int) Auth::id()) {
            abort(403, 'Đơn này không thuộc lịch trình của bạn.');
        }

        $dateString = $this->assignmentOrderingDate($request);
        $this->moveOrderWithinShipper($order, -1, $dateString);

        return back()->with('success', 'Đã đưa đơn #'.($order->code ?: $order->id).' lên trên lịch trình.');
    }

    public function moveOwnScheduleDown(Request $request, Order $order)
    {
        $currentUser = Auth::user();
        $canManageAny = $currentUser && ($currentUser->hasRole('manager_shipper') || $currentUser->hasRole('admin'));

        if (! $canManageAny && (int) ($order->shipper_id ?? 0) !== (int) Auth::id()) {
            abort(403, 'Đơn này không thuộc lịch trình của bạn.');
        }

        $dateString = $this->assignmentOrderingDate($request);
        $this->moveOrderWithinShipper($order, 1, $dateString);

        return back()->with('success', 'Đã đưa đơn #'.($order->code ?: $order->id).' xuống dưới lịch trình.');
    }

    public function index()
    {
        $userId = Auth::id();
        $today = Carbon::today();
        $selectedDate = $today->toDateString();
        $deliveryScheduleOrders = $this->deliveryScheduleOrdersForShipper($userId, $selectedDate)->get();
        $deliveryRoutes = collect($this->deliveryRoutesForShipper($userId, $selectedDate, $deliveryScheduleOrders));
        $deliveryScheduleStatus = $deliveryRoutes->isEmpty()
            ? 'none'
            : ($deliveryRoutes->every(fn ($route) => $route['status'] === 'confirmed')
                ? 'confirmed'
                : ($deliveryRoutes->every(fn ($route) => $route['status'] === 'rejected') ? 'rejected' : 'waiting'));

        $stats = [
            'today_total' => Order::where('shipper_id', $userId)->whereDate('created_at', $today)->count(),
            'delivering' => Order::where('shipper_id', $userId)->where('status', Order::STATUS_DELIVERING)->count(),
            'delivered_today' => Order::where('shipper_id', $userId)
                ->where('status', 'delivered')
                ->whereDate('delivered_at', $today)->count(),
            'returning' => Order::where('shipper_id', $userId)->where('status', Order::STATUS_RETURNING)->count(),
            'cod_today' => Order::where('shipper_id', $userId)
                ->where('status', 'delivered')
                ->whereDate('delivered_at', $today)
                ->sum('collected_amount'),
            'available' => Order::where(function ($query) {
                $this->constrainAvailableReadyOrder($query);
            })
                ->count(),
        ];

        return view('shipper.dashboard', compact(
            'stats',
            'selectedDate',
            'deliveryScheduleOrders',
            'deliveryScheduleStatus'
        ));
    }

    /**
     * Orders ready to be picked up by a shipper.
     */
    private function latestAvailableRouteDate(): string
    {
        $eligibleOrders = Order::query()->where(function ($query): void {
            $query->where(fn ($readyQuery) => $this->constrainAvailableReadyOrder($readyQuery))
                ->orWhere(function ($acceptedQuery): void {
                    $this->constrainNoActiveWarehouseTransfer($acceptedQuery);
                });
        })->get(['id', 'created_at']);
        $eligibleIds = $eligibleOrders->pluck('id')->flip();
        $dispatches = ShipperDispatchHistory::query()->orderByDesc('schedule_date')
            ->orderByDesc('version')->orderByDesc('id')->get()
            ->unique(fn ($dispatch) => $dispatch->schedule_date->toDateString());
        foreach ($dispatches as $dispatch) {
            $plan = collect($dispatch->route_plan ?? [])->first(fn ($plan) => (int) ($plan['shipper_id'] ?? 0) === (int) Auth::id());
            $hasOrders = collect($plan['routes'] ?? [])->flatMap(fn ($route) => $route['orders'] ?? [])
                ->contains(fn ($entry) => $eligibleIds->has((int) ($entry['order_id'] ?? 0)));
            if ($hasOrders) {
                return $dispatch->schedule_date->toDateString();
            }
        }

        return $eligibleOrders->max('created_at')?->toDateString() ?? Carbon::today()->toDateString();
    }

    public function available(Request $request)
    {
        $validated = $request->validate(['date' => ['nullable', 'date_format:Y-m-d'], 'scope'=>['nullable','in:all']]);
        $showAll = ($validated['scope'] ?? null) === 'all';
        $selectedDate = $showAll ? null : ($validated['date'] ?? $this->latestAvailableRouteDate());
        $allAvailableQuery = Order::query();
        $this->constrainAvailableReadyOrder($allAvailableQuery);
        $allAvailableCount = (clone $allAvailableQuery)->count();

        $today = Carbon::today();
        $startDate = $today->copy()->subDays(6)->toDateString();

        $dailyCountsQuery = Order::query()
            ->where(function ($query) {
                $query->where(function ($readyQuery) {
                    $this->constrainAvailableReadyOrder($readyQuery);
                })->orWhere(function ($acceptedQuery) {
                    $acceptedQuery->where('status', Order::STATUS_DELIVERING)
                        ->where('shipper_id', Auth::id());
                    $this->constrainNoActiveWarehouseTransfer($acceptedQuery);
                })->orWhere(function ($deliveredQuery) {
                    $deliveredQuery->where('status', Order::STATUS_DELIVERED)
                        ->where('shipper_id', Auth::id());
                });
            })
            ;
        $dailyCounts = collect(range(0, 6))->mapWithKeys(function ($offset) use ($today, $dailyCountsQuery) {
            $date = $today->copy()->subDays($offset)->toDateString();
            return [$date => (clone $dailyCountsQuery)->forPackingDate($date)->count()];
        });

        $quickDates = collect(range(0, 6))->map(function ($offset) use ($today, $dailyCounts, $selectedDate) {
            $date = $today->copy()->subDays($offset);
            $dateKey = $date->toDateString();
            $count = (int) ($dailyCounts[$dateKey] ?? 0);

            return [
                'date' => $dateKey,
                'label' => $offset === 0 ? 'Hôm nay' : $date->format('d/m'),
                'count' => $count,
                'available' => $count > 0,
                'active' => $dateKey === $selectedDate,
            ];
        });

        $orders = Order::with(['customer.addresses', 'items.variant.product', 'warehouse', 'histories.user.warehouse'])
            ->where(function ($query) {
                $query->where(function ($readyQuery) {
                    $this->constrainAvailableReadyOrder($readyQuery);
                })->orWhere(function ($acceptedQuery) {
                    $acceptedQuery->where('status', Order::STATUS_DELIVERING)
                        ->where('shipper_id', Auth::id());
                    $this->constrainNoActiveWarehouseTransfer($acceptedQuery);
                })->orWhere(function ($deliveredQuery) {
                    $deliveredQuery->where('status', Order::STATUS_DELIVERED)
                        ->where('shipper_id', Auth::id());
                });
            })
            ->when($showAll, function ($query) { $this->constrainAvailableReadyOrder($query); }, fn ($query) => $query->forPackingDate($selectedDate))
            ->orderByRaw("CASE WHEN status = 'delivered' THEN 1 ELSE 0 END")
            ->orderBy('created_at', 'asc')
            ->get();

        $receivedTransfersByOrder = WarehouseTransfer::query()
            ->with('targetWarehouse:id,name')
            ->whereIn('order_id', $orders->pluck('id')->all())
            ->where('status', WarehouseTransfer::STATUS_RECEIVED_COMPLETED)
            ->orderByDesc('id')
            ->get()
            ->unique('order_id')
            ->keyBy('order_id');

        $orders->each(function (Order $order) use ($receivedTransfersByOrder): void {
            $receivedTransfer = $receivedTransfersByOrder->get($order->id);
            if (! $receivedTransfer) {
                return;
            }

            $targetWarehouseName = $receivedTransfer->targetWarehouse?->name;
            if ($targetWarehouseName) {
                $order->setAttribute('resolved_pickup_warehouse_name', $targetWarehouseName);
            }
        });

        return view('shipper.available', compact('orders', 'selectedDate', 'quickDates', 'showAll', 'allAvailableCount'));
    }

    /**
     * Accept an order: packed_waiting_pickup → delivering (with concurrency lock)
     */
    public function accept(Order $order)
    {
        try {
            $accepted = DB::transaction(function () use ($order) {
                $fresh = Order::with('items')
                    ->where('id', $order->id)
                    ->where(function ($query) {
                        $this->constrainAvailableReadyOrder($query);
                    })
                    ->lockForUpdate()
                    ->first();

                if (! $fresh) {
                    return false;
                }

                $packingHistory = $fresh->histories()
                    ->with('user')
                    ->whereIn('action', ['complete_packing', 'warehouse_complete_packing'])
                    ->latest('id')
                    ->first();

                $latestReceivedTransfer = WarehouseTransfer::query()
                    ->where('order_id', $fresh->id)
                    ->where('status', WarehouseTransfer::STATUS_RECEIVED_COMPLETED)
                    ->latest('id')
                    ->first();

                $warehouseId = (int) ($latestReceivedTransfer?->target_warehouse_id
                    ?: $fresh->warehouse_id
                    ?: $packingHistory?->user?->warehouse_id
                    ?: 0);

                $isReturnOrder = (bool) ($fresh->is_return_order ?? false)
                    || (string) ($fresh->order_type ?? '') === 'order_return'
                    || (string) ($fresh->workflow_code ?? '') === 'order_return';
                $statusBeforeAccept = (string) $fresh->status;

                if (! $isReturnOrder && $warehouseId > 0 && (int) ($fresh->warehouse_id ?? 0) !== $warehouseId) {
                    $fresh->update(['warehouse_id' => $warehouseId]);
                }

                $fresh->update([
                    'shipper_id' => Auth::id(),
                    'status' => Order::STATUS_DELIVERING,
                ]);

                OrderHistory::create([
                    'order_id' => $fresh->id,
                    'action' => 'shipper_accepted',
                    'user_id' => Auth::id(),
                    'role' => 'shipper',
                    'status_before' => $statusBeforeAccept,
                    'status_after' => Order::STATUS_DELIVERING,
                    'note' => $isReturnOrder ? 'Shipper nhận đơn hoàn trả' : 'Shipper nhận đơn để giao',
                ]);

                if ($isReturnOrder) {
                    return true;
                }

                $inventoryBusinessDate = $this->inventoryBusinessDateForOrder($fresh);
                $isHistoricalReceivedTransfer = $latestReceivedTransfer?->received_at
                    && $latestReceivedTransfer->received_at->lt(Carbon::today());
                $isPackedHistoricalException = ((bool) $fresh->skip_auto_cancel || $isHistoricalReceivedTransfer)
                    && Carbon::parse($inventoryBusinessDate)->startOfDay()->lt(Carbon::today());

                // The warehouse already validated and packed an explicitly
                // restored order, or received a completed transfer, against
                // its historical business-day stock.
                // Shipper acceptance only starts delivery; checking/deducting
                // today's stock again would incorrectly block the old order.
                $hasSealedStock = InventoryReservation::whereIn('order_item_id', $fresh->items->pluck('id'))
                    ->whereNotNull('packed_at')->exists();
                if ($isPackedHistoricalException && ! $hasSealedStock) {
                    $this->releaseReservationsForAcceptedHistoricalOrder($fresh);

                    return true;
                }

                if ($warehouseId <= 0) {
                    throw new \RuntimeException('Không xác định được kho xuất cho đơn hàng này.');
                }

                $document = InventoryDocument::create([
                    'type' => 'export',
                    'document_date' => now()->toDateString(),
                    'warehouse_id' => $warehouseId,
                    'notes' => 'Xuất kho cho đơn #'.$fresh->code,
                    'shipping_fee' => (float) ($fresh->shipping_fee ?? 0),
                    'user_id' => Auth::id(),
                ]);

                $fresh->loadMissing('items');

                foreach ($fresh->items as $item) {
                    // Imported sales orders can contain non-stock lines such as
                    // shipping, foam-box or other service fees. They are kept as
                    // order items for display/accounting, but must not be written
                    // to an inventory document because there is no variant to
                    // export or stock to deduct.
                    if (! $item->product_variant_id) {
                        continue;
                    }

                    $document->items()->create([
                        'product_variant_id' => $item->product_variant_id,
                        'quantity' => $item->quantity,
                        'unit_cost' => $item->price ?? 0,
                    ]);

                    $this->deductStockForAcceptedOrderItem($fresh, $document, $item, $warehouseId);
                }

                return true;

            });
        } catch (\RuntimeException $exception) {
            report($exception);

            $message = trim($exception->getMessage()) ?: 'Không thể nhận đơn do dữ liệu kho chưa hợp lệ.';

            $action = match (true) {
                str_starts_with($message, 'Không đủ tồn kho khả dụng') => 'shipper_pickup_stock_failed',
                $message === 'Không xác định được kho xuất cho đơn hàng này.' => 'shipper_pickup_warehouse_failed',
                default => null,
            };
            if ($action) {
                OrderHistory::create([
                    'order_id' => $order->id, 'action' => $action, 'user_id' => Auth::id(),
                    'role' => 'shipper', 'note' => $message,
                ]);
            }

            if (request()->expectsJson()) {
                return response()->json(['message' => $message], 422);
            }

            return back()->with('error', $message);
        }

        if (! $accepted) {
            $current = app(\App\Services\ShipperPickupStatus::class)->withDetails(Order::query())->find($order->id);
            $message = $current && (int) $current->shipper_id === (int) Auth::id()
                ? (app(\App\Services\ShipperPickupStatus::class)->blocker($current) ?? 'Đơn đã đổi trạng thái hoặc đã được nhận. Vui lòng tải lại.')
                : 'Đơn chưa được gán cho bạn hoặc đã đổi shipper. Liên hệ điều phối.';
            if (request()->expectsJson()) {
                return response()->json(['message' => $message], 409);
            }

            return back()->with('error', $message);
        }

        if (request()->expectsJson()) {
            return response()->json([
                'message' => 'Đã nhận đơn #'.$order->code.' thành công!',
                'order' => [
                    'id' => $order->id,
                    'code' => $order->code,
                    'status' => Order::STATUS_DELIVERING,
                    'shipper_id' => Auth::id(),
                ],
            ]);
        }

        return redirect()->route('shipper.my-orders')
            ->with('success', 'Đã nhận đơn #'.$order->code.' thành công!');
    }

    /**
     * Return an accepted order to the available queue and reverse its stock export.
     */
    public function rollbackAcceptance(Order $order)
    {
        try {
            $restoredStatus = DB::transaction(function () use ($order): string {
                $fresh = Order::query()->with('items')->lockForUpdate()->findOrFail($order->id);
                $user = Auth::user();

                if ((int) $fresh->shipper_id !== (int) $user?->id && ! $user?->hasRole('admin')) {
                    abort(403, 'Bạn không có quyền hoàn lại đơn này.');
                }
                if ((string) $fresh->status !== Order::STATUS_DELIVERING) {
                    throw new \RuntimeException('Chỉ có thể hoàn lại đơn đang ở trạng thái đã nhận/chờ giao.');
                }

                $acceptance = $fresh->histories()
                    ->where('action', 'shipper_accepted')
                    ->latest('id')
                    ->first();
                $restorableStatuses = [
                    Order::STATUS_READY_TO_SHIP,
                    Order::STATUS_PACKED,
                    Order::STATUS_APPROVED,
                    Order::STATUS_COMPLETED,
                ];
                $restoredStatus = in_array((string) $acceptance?->status_before, $restorableStatuses, true)
                    ? (string) $acceptance->status_before
                    : '';

                if ($restoredStatus === '') {
                    $previousHistoryStatus = $fresh->histories()
                        ->when($acceptance, fn ($query) => $query->where('id', '<', $acceptance->id))
                        ->whereIn('status_after', $restorableStatuses)
                        ->latest('id')
                        ->value('status_after');
                    $restoredStatus = in_array((string) $previousHistoryStatus, $restorableStatuses, true)
                        ? (string) $previousHistoryStatus
                        : Order::STATUS_READY_TO_SHIP;
                }

                $isReturnOrder = (bool) ($fresh->is_return_order ?? false)
                    || (string) ($fresh->order_type ?? '') === 'order_return'
                    || (string) ($fresh->workflow_code ?? '') === 'order_return';
                if ($isReturnOrder) {
                    $restoredStatus = Order::STATUS_APPROVED;
                } elseif ($fresh->accounting_sales_import_batch_id && $fresh->needs_operational_completion) {
                    $restoredStatus = Order::STATUS_COMPLETED;
                }

                $exportDocument = InventoryDocument::query()
                    ->where('type', 'export')
                    ->where('notes', 'Xuất kho cho đơn #'.$fresh->code)
                    ->when($acceptance?->user_id, fn ($query) => $query->where('user_id', $acceptance->user_id))
                    ->latest('id')
                    ->lockForUpdate()
                    ->first();

                if ($exportDocument) {
                    $movements = InventoryMovement::query()
                        ->where('reference_type', InventoryDocument::class)
                        ->where('reference_id', $exportDocument->id)
                        ->lockForUpdate()
                        ->get();
                    $variantIds = [];

                    foreach ($movements as $movement) {
                        $inventory = Inventory::query()->lockForUpdate()->find($movement->inventory_id);
                        if (! $inventory) {
                            throw new \RuntimeException('Không tìm thấy tồn kho để hoàn lại phiếu xuất '.$exportDocument->document_number.'.');
                        }

                        $inventory->quantity += max(0, -(float) $movement->quantity);
                        $inventory->save();
                        $variantIds[] = (int) $inventory->product_variant_id;
                    }

                    InventoryMovement::query()
                        ->where('reference_type', InventoryDocument::class)
                        ->where('reference_id', $exportDocument->id)
                        ->delete();
                    $exportDocument->items()->delete();
                    $exportDocument->delete();

                    collect($variantIds)->unique()->each(fn (int $variantId) => $this->syncVariantStockFromInventories($variantId));
                }

                $fresh->update(['status' => $restoredStatus]);
                OrderHistory::create([
                    'order_id' => $fresh->id,
                    'action' => 'shipper_acceptance_rolled_back',
                    'user_id' => Auth::id(),
                    'role' => 'shipper',
                    'status_before' => Order::STATUS_DELIVERING,
                    'status_after' => $restoredStatus,
                    'note' => 'Shipper hoàn lại đơn đã nhận về danh sách có thể nhận.',
                ]);

                return $restoredStatus;
            });
        } catch (\RuntimeException $exception) {
            $message = trim($exception->getMessage()) ?: 'Không thể hoàn lại đơn.';

            return request()->expectsJson()
                ? response()->json(['message' => $message], 422)
                : back()->with('error', $message);
        }

        if (request()->expectsJson()) {
            return response()->json([
                'message' => 'Đã hoàn lại đơn #'.$order->code.' về danh sách có thể nhận.',
                'order' => ['id' => $order->id, 'status' => $restoredStatus],
            ]);
        }

        return redirect()->route('shipper.available', ['date' => $this->inventoryBusinessDateForOrder($order->fresh())])
            ->with('success', 'Đã hoàn lại đơn #'.$order->code.' về danh sách có thể nhận.');
    }

    /**
     * My delivering orders.
     */
    public function myOrders()
    {
        $orders = Order::with([
            'customer.addresses',
            'items.variant.product',
            'warehouse',
            'histories.user.warehouse',
            'warehouseTransfers' => fn ($query) => $query
                ->where('status', WarehouseTransfer::STATUS_RECEIVED_COMPLETED)
                ->latest('id'),
            'returnRecords' => fn ($query) => $query->where('return_scope', 'partial'),
        ])
            ->where('shipper_id', Auth::id())
            ->whereIn('status', [
                Order::STATUS_APPROVED,
                Order::STATUS_READY_TO_PACK,
                Order::STATUS_PACKING,
                Order::STATUS_PACKED,
                Order::STATUS_READY_TO_SHIP,
                Order::STATUS_DELIVERING,
                Order::STATUS_DELIVERED,
                Order::STATUS_COMPLETED,
            ])
            ->orderBy('created_at', 'asc')
            ->get();

        return view('shipper.delivering', compact('orders'));
    }

    public function warehouseTransfers(Request $request)
    {
        $user = Auth::user();
        $validated = $request->validate([
            'date' => ['nullable', 'date'],
        ]);
        $selectedDate = ! empty($validated['date'])
            ? Carbon::parse($validated['date'])->toDateString()
            : null;

        $dispatchSlipQuery = WarehouseDispatchSlip::query()
            ->with(['sourceWarehouse:id,name', 'targetWarehouse:id,name', 'shipper:id,name,short_name',
                'entries.warehouseTransfer', 'entries.inventoryTransfer',
                'entries.orderTransfer.orders.warehouseTransfers',
                'viewers' => fn ($query) => $query->where('users.id', $user->id),
            ])
            ->withCount('entries')
            ->whereHas('entries', fn ($query) => $query
                ->whereNotNull('warehouse_transfer_id')
                ->orWhereNotNull('order_transfer_id'))
            ->whereNotExists(fn ($query) => $query
                ->selectRaw('1')
                ->from('warehouse_dispatch_slip_dismissals')
                ->whereColumn('warehouse_dispatch_slip_dismissals.warehouse_dispatch_slip_id', 'warehouse_dispatch_slips.id')
                ->where('warehouse_dispatch_slip_dismissals.user_id', $user->id))
            ->when(! $user->hasRole('admin') && ! $user->hasRole('manager_shipper'), fn ($query) => $query
                ->where('shipper_id', $user->id))
            ->when($selectedDate, fn ($query) => $query->whereDate('business_date', $selectedDate))
            ->orderByDesc('business_date')
            ->orderByDesc('id');

        $legacySlipId = max(0, (int) $request->input('slip_id', 0));
        if ($legacySlipId > 0) {
            $legacySlip = (clone $dispatchSlipQuery)->findOrFail($legacySlipId);

            return redirect()->route('shipper.warehouse-transfers.show', $legacySlip);
        }

        $dispatchSlips = $dispatchSlipQuery
            ->paginate(50)
            ->withQueryString();

        return view('shipper.warehouse-transfers', compact('dispatchSlips', 'selectedDate'));
    }

    public function dismissWarehouseTransferSlip(Request $request, WarehouseDispatchSlip $dispatchSlip)
    {
        $user = Auth::user();
        if (! $user->hasRole('admin')
            && ! $user->hasRole('manager_shipper')
            && (int) $dispatchSlip->shipper_id !== (int) $user->id) {
            abort(403, 'Bạn không có quyền xóa phiếu này khỏi danh sách.');
        }

        $validated = $request->validate([
            'delete_reason' => ['required', 'string', 'max:1000'],
        ], [
            'delete_reason.required' => 'Vui lòng nhập lý do xóa phiếu khỏi danh sách.',
        ]);

        DB::table('warehouse_dispatch_slip_dismissals')->updateOrInsert(
            [
                'warehouse_dispatch_slip_id' => $dispatchSlip->id,
                'user_id' => $user->id,
            ],
            [
                'reason' => trim((string) $validated['delete_reason']),
                'dismissed_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );

        return redirect()->route('shipper.warehouse-transfers')
            ->with('success', 'Đã xóa phiếu '.$dispatchSlip->code.' khỏi danh sách của bạn. Dữ liệu kho vẫn được giữ nguyên.');
    }

    public function warehouseTransferSlip(Request $request, WarehouseDispatchSlip $dispatchSlip)
    {
        $user = Auth::user();
        if (! $user->hasRole('admin')
            && ! $user->hasRole('manager_shipper')
            && (int) $dispatchSlip->shipper_id !== (int) $user->id) {
            abort(403);
        }

        $dispatchSlip->load([
            'sourceWarehouse:id,name',
            'targetWarehouse:id,name',
            'shipper:id,name,short_name',
        ])->loadCount('entries');

        $today = $dispatchSlip->business_date->toDateString();
        $transfers = $this->warehouseTransfersForDispatchSlip($dispatchSlip, $user);

        DB::table('warehouse_dispatch_slip_views')->updateOrInsert(
            ['warehouse_dispatch_slip_id' => $dispatchSlip->id, 'user_id' => $user->id],
            ['viewed_at' => now()]
        );

        return view('shipper.warehouse-transfer-detail', compact('dispatchSlip', 'transfers', 'today'));
    }

    public function apiWarehouseTransfers(Request $request)
    {
        $user = Auth::user();
        $validated = $request->validate([
            'date' => ['nullable', 'date'],
        ]);
        $selectedDate = ! empty($validated['date'])
            ? Carbon::parse($validated['date'])->toDateString()
            : null;

        $dispatchSlips = WarehouseDispatchSlip::query()
            ->with([
                'sourceWarehouse:id,name', 'targetWarehouse:id,name', 'shipper:id,name,short_name',
                'viewers' => fn ($query) => $query->where('users.id', $user->id),
            ])
            ->withCount('entries')
            ->whereHas('entries', fn ($query) => $query
                ->whereNotNull('warehouse_transfer_id')
                ->orWhereNotNull('order_transfer_id'))
            ->whereNotExists(fn ($query) => $query
                ->selectRaw('1')
                ->from('warehouse_dispatch_slip_dismissals')
                ->whereColumn('warehouse_dispatch_slip_dismissals.warehouse_dispatch_slip_id', 'warehouse_dispatch_slips.id')
                ->where('warehouse_dispatch_slip_dismissals.user_id', $user->id))
            ->when(! $user->hasRole('admin') && ! $user->hasRole('manager_shipper'), fn ($query) => $query
                ->where('shipper_id', $user->id))
            ->when($selectedDate, fn ($query) => $query->whereDate('business_date', $selectedDate))
            ->orderByDesc('business_date')
            ->orderByDesc('id')
            ->paginate(50);

        $items = collect($dispatchSlips->items())->map(function (WarehouseDispatchSlip $slip): array {
            $progress = $slip->transportProgress();

            return [
                'id' => $slip->id,
                'code' => $slip->code,
                'business_date' => $slip->business_date->toDateString(),
                'source_warehouse' => $slip->sourceWarehouse?->name,
                'target_warehouse' => $slip->targetWarehouse?->name,
                'shipper' => $slip->shipper?->short_name ?: $slip->shipper?->name,
                'entries_count' => $slip->entries_count,
                'status' => $slip->status,
                'status_label' => $slip->status === 'finalized' ? 'Phiếu đã chốt' : ($slip->status === 'cancelled' ? 'Đã hủy' : 'Đang mở'),
                'progress_key' => $progress['key'],
                'progress_label' => $progress['label'],
                'progress_completed' => $progress['completed'],
                'progress_total' => $progress['total'],
                'viewed' => $slip->viewers->isNotEmpty(),
            ];
        })->values();

        return response()->json([
            'data' => $items,
            'meta' => [
                'current_page' => $dispatchSlips->currentPage(),
                'last_page' => $dispatchSlips->lastPage(),
                'total' => $dispatchSlips->total(),
            ],
        ]);
    }

    public function apiWarehouseTransferShow(Request $request, WarehouseDispatchSlip $dispatchSlip)
    {
        $user = Auth::user();
        if (! $user->hasRole('admin')
            && ! $user->hasRole('manager_shipper')
            && (int) $dispatchSlip->shipper_id !== (int) $user->id) {
            abort(403);
        }

        $dispatchSlip->load([
            'sourceWarehouse:id,name',
            'targetWarehouse:id,name',
            'shipper:id,name,short_name',
        ])->loadCount('entries');

        $transfers = $this->warehouseTransfersForDispatchSlip($dispatchSlip, $user);

        DB::table('warehouse_dispatch_slip_views')->updateOrInsert(
            ['warehouse_dispatch_slip_id' => $dispatchSlip->id, 'user_id' => $user->id],
            ['viewed_at' => now()]
        );

        $statusMap = [
            'pending_shipper_pickup' => 'pending',
            'in_transit' => 'transit',
            'delivered_waiting_receive' => 'waiting',
            'received_completed' => 'completed',
            'cancelled' => 'cancelled',
        ];

        $transferItems = $transfers->map(function (WarehouseTransfer $transfer) use ($statusMap): array {
            $order = $transfer->order;

            return [
                'id' => $transfer->id,
                'sequence_number' => $transfer->sequence_number,
                'status' => $transfer->status,
                'status_key' => $statusMap[$transfer->status] ?? 'other',
                'order_id' => $transfer->order_id,
                'order_code' => $order?->code,
                'customer_name' => $order?->customer?->name,
                'sale_name' => $order?->user?->name ?: $order?->customer?->currentOwner?->name,
                'source_warehouse' => $transfer->sourceWarehouse?->name,
                'target_warehouse' => $transfer->targetWarehouse?->name,
                'delivery_time' => $order?->delivery_time ?: $order?->customer?->delivery_time,
                'delivery_date' => optional($order?->delivery_date)->format('Y-m-d'),
                'transfer_date' => $transfer->dispatch_business_date,
                'items' => $transfer->dispatch_items,
                'total_quantity' => $transfer->dispatch_total_quantity,
                'total_weight' => $transfer->dispatch_total_weight,
                'delivery_proof_image' => $transfer->delivery_proof_image ? asset('storage/'.$transfer->delivery_proof_image) : null,
            ];
        })->values();

        return response()->json([
            'slip' => [
                'id' => $dispatchSlip->id,
                'code' => $dispatchSlip->code,
                'business_date' => $dispatchSlip->business_date->toDateString(),
                'source_warehouse' => $dispatchSlip->sourceWarehouse?->name,
                'target_warehouse' => $dispatchSlip->targetWarehouse?->name,
                'shipper' => $dispatchSlip->shipper?->short_name ?: $dispatchSlip->shipper?->name,
                'status' => $dispatchSlip->status,
                'entries_count' => $dispatchSlip->entries_count,
            ],
            'transfers' => $transferItems,
        ]);
    }

    private function warehouseTransfersForDispatchSlip(WarehouseDispatchSlip $dispatchSlip, User $user)
    {
        $selectedSlipId = (int) $dispatchSlip->id;
        $today = $dispatchSlip->business_date->toDateString();

        $transfers = WarehouseTransfer::query()
            ->with([
                'order.customer.currentOwner',
                'order.user',
                'order.items.variant.product',
                'order.orderTransfer.dispatchEntry.slip',
                'dispatchEntry.slip',
                'sourceWarehouse',
                'targetWarehouse',
                'shipper',
            ])
            ->when(! $user->hasRole('admin') && ! $user->hasRole('manager_shipper'), function ($query) {
                $query->where('shipper_id', Auth::id());
            })
            ->whereIn('status', [
                WarehouseTransfer::STATUS_PENDING_SHIPPER_PICKUP,
                WarehouseTransfer::STATUS_IN_TRANSIT,
                WarehouseTransfer::STATUS_DELIVERED_WAITING_RECEIVE,
                WarehouseTransfer::STATUS_RECEIVED_COMPLETED,
                WarehouseTransfer::STATUS_CANCELLED,
            ])
            ->where(function ($statusQuery): void {
                $statusQuery
                    ->where('warehouse_transfers.status', '!=', WarehouseTransfer::STATUS_CANCELLED)
                    ->orWhereNotExists(function ($newerTransferQuery): void {
                        $newerTransferQuery
                            ->selectRaw('1')
                            ->from('warehouse_transfers as newer_transfers')
                            ->whereColumn('newer_transfers.order_id', 'warehouse_transfers.order_id')
                            ->whereColumn('newer_transfers.id', '>', 'warehouse_transfers.id')
                            ->whereIn('newer_transfers.status', [
                                WarehouseTransfer::STATUS_PENDING_SHIPPER_PICKUP,
                                WarehouseTransfer::STATUS_IN_TRANSIT,
                                WarehouseTransfer::STATUS_DELIVERED_WAITING_RECEIVE,
                                WarehouseTransfer::STATUS_RECEIVED_COMPLETED,
                            ]);
                    });
            })
            ->whereHas('order')
            ->where(function ($slipQuery) use ($selectedSlipId): void {
                $slipQuery->whereHas('dispatchEntry', fn ($entryQuery) => $entryQuery
                    ->where('warehouse_dispatch_slip_id', $selectedSlipId))
                    ->orWhereHas('order.orderTransfer.dispatchEntry', fn ($entryQuery) => $entryQuery
                        ->where('warehouse_dispatch_slip_id', $selectedSlipId));
            })
            ->orderByRaw("CASE WHEN status = 'pending_shipper_pickup' THEN 0 WHEN status = 'in_transit' THEN 1 WHEN status = 'delivered_waiting_receive' THEN 2 ELSE 3 END")
            ->orderByDesc('id')
            ->get()
            ->map(function (WarehouseTransfer $transfer) use ($today, $selectedSlipId): ?WarehouseTransfer {
                $entry = $this->currentDispatchEntryForWarehouseTransfer(
                    $transfer,
                    $selectedSlipId > 0 ? $selectedSlipId : null
                );
                $transferDate = $entry?->slip?->business_date?->toDateString()
                    ?? $transfer->created_at?->toDateString();

                // Remove candidates found through a stale legacy entry. The
                // order's current group/snapshot remains authoritative.
                if ($transferDate !== $today) {
                    return null;
                }

                $snapshot = $this->dispatchOrderSnapshot($entry, (int) $transfer->order_id);
                $items = collect($snapshot['items'] ?? [])->map(fn (array $item): array => [
                    'product_name' => (string) ($item['product_name'] ?? 'Sản phẩm'),
                    'sku' => $item['sku'] ?? null,
                    'size' => $item['size'] ?? null,
                    'quantity' => (int) ($item['quantity'] ?? 0),
                    'weight' => (float) ($item['weight'] ?? 0),
                ]);
                if ($items->isEmpty()) {
                    $items = $transfer->order->items->map(fn ($item): array => [
                        'product_name' => (string) ($item->variant?->product?->name ?? $item->variant?->name ?? $item->product?->name ?? 'Sản phẩm'),
                        'sku' => $item->variant?->sku,
                        'size' => $item->variant?->size,
                        'quantity' => (int) ($item->quantity ?? 0),
                        'weight' => (float) ($item->packed_weight ?? $item->total_weight ?? 0),
                    ]);
                }

                $transfer->setAttribute('dispatch_business_date', $transferDate);
                $transfer->setAttribute('dispatch_slip_code', $entry?->slip?->code);
                $transfer->setAttribute('dispatch_items', $items);
                $transfer->setAttribute('dispatch_total_quantity', (int) $items->sum('quantity'));
                $transfer->setAttribute(
                    'dispatch_total_weight',
                    (float) ($snapshot['packed_weight'] ?? $transfer->packed_total_weight ?? $items->sum('weight'))
                );

                return $transfer;
            })
            ->filter()
            ->sortBy(function (WarehouseTransfer $transfer): array {
                $order = $transfer->order;

                return [
                    $order?->delivery_time ?: $order?->customer?->delivery_time ?: '23:59:59',
                    (int) ($order?->daily_sequence ?? PHP_INT_MAX),
                ];
            })
            ->values();

        $transfers->each(function (WarehouseTransfer $transfer, int $index): void {
            $transfer->sequence_number = $index + 1;
        });

        return $transfers;
    }

    public function pickupWarehouseTransfer(Request $request, WarehouseTransfer $transfer)
    {
        $this->authorizeWarehouseTransferShipper($transfer, $request);

        if ($transfer->status !== WarehouseTransfer::STATUS_PENDING_SHIPPER_PICKUP) {
            $message = 'Phiếu điều chuyển không ở trạng thái chờ shipper nhận hàng.';

            return $request->expectsJson()
                ? response()->json(['message' => $message], 422)
                : back()->with('error', $message);
        }

        $validated = $request->validate([
            'pickup_note' => ['nullable', 'string', 'max:1000'],
        ]);

        $transfer->loadMissing(['dispatchEntry.slip', 'order.items', 'order.orderTransfer.dispatchEntry.slip']);
        $order = $transfer->order;
        if (! $order) {
            $message = 'Không tìm thấy đơn hàng của phiếu điều chuyển.';

            return $request->expectsJson()
                ? response()->json(['message' => $message], 422)
                : back()->with('error', $message);
        }
        $dispatchSlip = $this->currentDispatchSlipForWarehouseTransfer($transfer);
        if ($dispatchSlip && $dispatchSlip->status === \App\Models\WarehouseDispatchSlip::STATUS_DRAFT) {
            $message = 'Phiếu xuất kho tổng '.$dispatchSlip->code.' chưa được kho xuất chốt.';

            return $request->expectsJson()
                ? response()->json(['message' => $message], 422)
                : back()->with('error', $message);
        }

        try {
            DB::transaction(function () use ($transfer, $order, $validated): void {
                $transfer = WarehouseTransfer::whereKey($transfer->id)->lockForUpdate()->firstOrFail();
                if ($transfer->status !== WarehouseTransfer::STATUS_PENDING_SHIPPER_PICKUP || $transfer->export_document_id) {
                    throw new \RuntimeException('Phiếu đã được nhận hoặc vừa thay đổi. Vui lòng tải lại.');
                }
                Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
                $document = InventoryDocument::create([
                    'type' => 'export',
                    'document_date' => now()->toDateString(),
                    'warehouse_id' => $transfer->source_warehouse_id,
                    'notes' => 'Xuat kho dieu chuyen don #'.$order->code.' [WHT#'.$transfer->id.']',
                    'shipping_fee' => 0,
                    'user_id' => Auth::id(),
                ]);

                foreach ($order->items as $item) {
                    $document->items()->create([
                        'product_variant_id' => $item->product_variant_id,
                        'quantity' => (int) ($item->quantity ?? 0),
                        'unit_cost' => (float) ($item->price ?? 0),
                    ]);

                    $this->deductStockForWarehouseTransferItem($order, $document, $item, (int) $transfer->source_warehouse_id);
                }

                $transfer->update([
                    'status' => WarehouseTransfer::STATUS_IN_TRANSIT,
                    'export_document_id' => $document->id,
                    'picked_up_by' => Auth::id(),
                    'picked_up_at' => now(),
                    'shipper_pickup_note' => trim((string) ($validated['pickup_note'] ?? '')) ?: null,
                ]);

                OrderHistory::create([
                    'order_id' => $order->id,
                    'action' => 'shipper_pickup_warehouse_transfer',
                    'user_id' => Auth::id(),
                    'role' => 'shipper',
                    'status_before' => $order->status,
                    'status_after' => $order->status,
                    'note' => 'Shipper da nhan hang dieu chuyen #'.$transfer->id,
                ]);
            });
        } catch (\RuntimeException $exception) {
            return $request->expectsJson()
                ? response()->json(['message' => $exception->getMessage()], 422)
                : back()->with('error', $exception->getMessage());
        }

        $message = 'Đã nhận hàng điều chuyển và xuất kho nguồn thành công.';

        return $request->expectsJson()
            ? response()->json([
                'message' => $message,
                'transfer_id' => $transfer->id,
                'status' => WarehouseTransfer::STATUS_IN_TRANSIT,
            ])
            : back()->with('success', $message);
    }

    /**
     * Shipper rollback warehouse transfer (delivered_waiting_receive)
     */
    public function rollbackWarehouseTransfer(Request $request, \App\Models\WarehouseTransfer $transfer)
    {
        if ($transfer->status !== \App\Models\WarehouseTransfer::STATUS_DELIVERED_WAITING_RECEIVE) {
            return back()->with('error', 'Phiếu điều chuyển không còn ở trạng thái chờ tiếp nhận.');
        }
        // Chỉ cho phép shipper phụ trách phiếu này rollback
        if ((int) $transfer->shipper_id !== (int) auth()->id()) {
            return back()->with('error', 'Bạn không có quyền hoàn lại phiếu điều chuyển này.');
        }
        $validated = $request->validate([
            'rollback_note' => ['nullable', 'string', 'max:1000'],
        ]);
        $transfer->loadMissing(['order', 'sourceWarehouse', 'targetWarehouse']);
        $order = $transfer->order;
        $reason = trim((string) ($validated['rollback_note'] ?? ''));
        $noteParts = [
            'Shipper hoàn lại trước khi kho nhận xác nhận.',
        ];
        if ($reason !== '') {
            $noteParts[] = 'Lý do: '.$reason;
        }
        $transfer->update([
            'status' => \App\Models\WarehouseTransfer::STATUS_CANCELLED,
            'note' => implode(' | ', $noteParts),
        ]);
        if ($order) {
            \App\Models\OrderHistory::create([
                'order_id' => $order->id,
                'action' => 'warehouse_transfer_rolled_back_by_shipper',
                'user_id' => auth()->id(),
                'role' => 'shipper',
                'status_before' => $order->status,
                'status_after' => $order->status,
                'note' => 'Shipper hoàn lại phiếu điều chuyển #'.$transfer->id
                    .' trước khi kho nhận xác nhận. Kho gửi: '.($transfer->sourceWarehouse?->name ?? 'N/A')
                    .'; Kho nhận: '.($transfer->targetWarehouse?->name ?? 'N/A')
                    .($reason !== '' ? '; Lý do: '.$reason : ''),
            ]);
        }

        $message = 'Đã hoàn lại phiếu điều chuyển trước khi kho nhận xác nhận.';

        return $request->expectsJson()
            ? response()->json([
                'message' => $message,
                'transfer_id' => $transfer->id,
                'status' => WarehouseTransfer::STATUS_CANCELLED,
            ])
            : back()->with('success', $message);
    }

    /**
     * Restore a transfer rolled back by its shipper to the warehouse receiving queue.
     */
    public function resumeWarehouseTransfer(Request $request, WarehouseTransfer $transfer)
    {
        $this->authorizeWarehouseTransferShipper($transfer, $request);

        $validated = $request->validate([
            'resume_note' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            DB::transaction(function () use ($transfer, $validated): void {
                $lockedTransfer = WarehouseTransfer::query()
                    ->with(['order', 'sourceWarehouse', 'targetWarehouse'])
                    ->lockForUpdate()
                    ->findOrFail($transfer->id);

                if ($lockedTransfer->status !== WarehouseTransfer::STATUS_CANCELLED) {
                    throw new \RuntimeException('Phiếu điều chuyển không còn ở trạng thái đã hoàn lại.');
                }

                $reason = trim((string) ($validated['resume_note'] ?? ''));
                $lockedTransfer->update([
                    'status' => WarehouseTransfer::STATUS_DELIVERED_WAITING_RECEIVE,
                ]);

                if ($lockedTransfer->order) {
                    OrderHistory::create([
                        'order_id' => $lockedTransfer->order->id,
                        'action' => 'warehouse_transfer_resumed_by_shipper',
                        'user_id' => Auth::id(),
                        'role' => 'shipper',
                        'status_before' => $lockedTransfer->order->status,
                        'status_after' => $lockedTransfer->order->status,
                        'note' => 'Shipper tiếp tục giao phiếu điều chuyển #'.$lockedTransfer->id
                            .' tới '.($lockedTransfer->targetWarehouse?->name ?? 'kho nhận')
                            .($reason !== '' ? '; Ghi chú: '.$reason : '').'.',
                    ]);
                }
            });
        } catch (\RuntimeException $exception) {
            return $request->expectsJson()
                ? response()->json(['message' => $exception->getMessage()], 422)
                : back()->with('error', $exception->getMessage());
        }

        $message = 'Đã cho phép tiếp tục giao hàng. Phiếu đang chờ kho nhận xác nhận.';

        return $request->expectsJson()
            ? response()->json([
                'message' => $message,
                'transfer_id' => $transfer->id,
                'status' => WarehouseTransfer::STATUS_DELIVERED_WAITING_RECEIVE,
            ])
            : back()->with('success', $message);
    }

    public function deliverWarehouseTransfer(Request $request, WarehouseTransfer $transfer)
    {
        $this->authorizeWarehouseTransferShipper($transfer, $request);

        if ($transfer->status !== WarehouseTransfer::STATUS_IN_TRANSIT) {
            $message = 'Phiếu điều chuyển không ở trạng thái đang vận chuyển.';

            return $request->expectsJson()
                ? response()->json(['message' => $message], 422)
                : back()->with('error', $message);
        }

        $validated = $request->validate([
            'delivery_note' => ['nullable', 'string', 'max:1000'],
            'delivery_proof_image' => ['nullable', 'image', 'max:5120'],
        ]);

        $proofImagePath = $transfer->delivery_proof_image;
        if ($request->hasFile('delivery_proof_image')) {
            $proofImagePath = $request->file('delivery_proof_image')->store('shipper/warehouse-transfers', 'public');
        }

        $transfer->loadMissing('order');

        $transfer->update([
            'status' => WarehouseTransfer::STATUS_DELIVERED_WAITING_RECEIVE,
            'delivered_by' => Auth::id(),
            'delivered_at' => now(),
            'shipper_delivery_note' => trim((string) ($validated['delivery_note'] ?? '')) ?: null,
            'delivery_proof_image' => $proofImagePath,
        ]);

        if ($transfer->order) {
            OrderHistory::create([
                'order_id' => $transfer->order->id,
                'action' => 'shipper_deliver_warehouse_transfer',
                'user_id' => Auth::id(),
                'role' => 'shipper',
                'status_before' => $transfer->order->status,
                'status_after' => $transfer->order->status,
                'note' => 'Shipper da giao hang dieu chuyen #'.$transfer->id.' cho kho nhan.',
            ]);
        }

        $message = 'Đã cập nhật giao hàng thành công. Kho nhận có thể tiếp nhận hàng.';

        return $request->expectsJson()
            ? response()->json([
                'message' => $message,
                'transfer_id' => $transfer->id,
                'status' => WarehouseTransfer::STATUS_DELIVERED_WAITING_RECEIVE,
            ])
            : back()->with('success', $message);
    }

    public function bulkPickupWarehouseTransfers(Request $request)
    {
        $validated = $request->validate([
            'transfer_ids' => ['required', 'array', 'min:1'],
            'transfer_ids.*' => ['required', 'integer', 'exists:warehouse_transfers,id'],
            'pickup_note' => ['nullable', 'string', 'max:1000'],
        ]);

        $transfers = WarehouseTransfer::query()
            ->with(['dispatchEntry.slip', 'order.items', 'order.orderTransfer.dispatchEntry.slip'])
            ->whereIn('id', $validated['transfer_ids'])
            ->where('status', WarehouseTransfer::STATUS_PENDING_SHIPPER_PICKUP)
            ->get();

        foreach ($transfers as $transfer) {
            $this->authorizeWarehouseTransferShipper($transfer, $request);
        }

        if ($transfers->isEmpty()) {
            return back()->with('error', 'Không có phiếu điều chuyển nào ở trạng thái chờ nhận hàng.');
        }

        $processed = 0;
        $errors = [];

        foreach ($transfers as $transfer) {
            try {
                DB::transaction(function () use ($transfer, $validated): void {
                    $order = $transfer->order;
                    if (! $order) {
                        throw new \RuntimeException('Không tìm thấy đơn hàng của phiếu #'.$transfer->id);
                    }
                    $dispatchSlip = $this->currentDispatchSlipForWarehouseTransfer($transfer);
                    if ($dispatchSlip && $dispatchSlip->status === \App\Models\WarehouseDispatchSlip::STATUS_DRAFT) {
                        throw new \RuntimeException('Phiếu xuất kho tổng '.$dispatchSlip->code.' chưa được kho xuất chốt.');
                    }

                    $document = InventoryDocument::create([
                        'type' => 'export',
                        'document_date' => now()->toDateString(),
                        'warehouse_id' => $transfer->source_warehouse_id,
                        'notes' => 'Xuat kho dieu chuyen don #'.$order->code.' [WHT#'.$transfer->id.']',
                        'shipping_fee' => 0,
                        'user_id' => Auth::id(),
                    ]);

                    foreach ($order->items as $item) {
                        $document->items()->create([
                            'product_variant_id' => $item->product_variant_id,
                            'quantity' => (int) ($item->quantity ?? 0),
                            'unit_cost' => (float) ($item->price ?? 0),
                        ]);
                        $this->deductStockForWarehouseTransferItem($order, $document, $item, (int) $transfer->source_warehouse_id);
                    }

                    $transfer->update([
                        'status' => WarehouseTransfer::STATUS_IN_TRANSIT,
                        'export_document_id' => $document->id,
                        'picked_up_by' => Auth::id(),
                        'picked_up_at' => now(),
                        'shipper_pickup_note' => trim((string) ($validated['pickup_note'] ?? '')) ?: null,
                    ]);

                    OrderHistory::create([
                        'order_id' => $order->id,
                        'action' => 'shipper_pickup_warehouse_transfer',
                        'user_id' => Auth::id(),
                        'role' => 'manager_shipper',
                        'status_before' => $order->status,
                        'status_after' => $order->status,
                        'note' => 'Shipper nhận hàng điều chuyển (bulk) #'.$transfer->id,
                    ]);
                });
                $processed++;
            } catch (\Throwable $e) {
                $errors[] = 'Phiếu #'.$transfer->id.': '.$e->getMessage();
            }
        }

        $message = "Đã nhận hàng {$processed}/{$transfers->count()} phiếu điều chuyển.";
        if (! empty($errors)) {
            return back()->with('warning', $message.' Lỗi: '.implode('; ', $errors));
        }

        return back()->with('success', $message);
    }

    public function bulkDeliverWarehouseTransfers(Request $request)
    {
        $validated = $request->validate([
            'transfer_ids' => ['required', 'array', 'min:1'],
            'transfer_ids.*' => ['required', 'integer', 'exists:warehouse_transfers,id'],
            'delivery_note' => ['nullable', 'string', 'max:1000'],
        ]);

        $transfers = WarehouseTransfer::query()
            ->with(['order'])
            ->whereIn('id', $validated['transfer_ids'])
            ->where('status', WarehouseTransfer::STATUS_IN_TRANSIT)
            ->get();

        foreach ($transfers as $transfer) {
            $this->authorizeWarehouseTransferShipper($transfer, $request);
        }

        if ($transfers->isEmpty()) {
            return back()->with('error', 'Không có phiếu điều chuyển nào ở trạng thái đang vận chuyển.');
        }

        $processed = 0;
        $errors = [];

        foreach ($transfers as $transfer) {
            try {
                $transfer->update([
                    'status' => WarehouseTransfer::STATUS_DELIVERED_WAITING_RECEIVE,
                    'delivered_by' => Auth::id(),
                    'delivered_at' => now(),
                    'shipper_delivery_note' => trim((string) ($validated['delivery_note'] ?? '')) ?: null,
                ]);

                if ($transfer->order) {
                    OrderHistory::create([
                        'order_id' => $transfer->order->id,
                        'action' => 'shipper_deliver_warehouse_transfer',
                        'user_id' => Auth::id(),
                        'role' => 'manager_shipper',
                        'status_before' => $transfer->order->status,
                        'status_after' => $transfer->order->status,
                        'note' => 'Shipper giao hàng điều chuyển (bulk) #'.$transfer->id.' cho kho nhận.',
                    ]);
                }
                $processed++;
            } catch (\Throwable $e) {
                $errors[] = 'Phiếu #'.$transfer->id.': '.$e->getMessage();
            }
        }

        $message = "Đã giao hàng {$processed}/{$transfers->count()} phiếu điều chuyển cho kho nhận.";
        if (! empty($errors)) {
            return back()->with('warning', $message.' Lỗi: '.implode('; ', $errors));
        }

        return back()->with('success', $message);
    }

    /**
     * Show delivery confirmation form.
     */
    public function deliveredForm(Order $order)
    {
        $this->authorizeShipper($order);
        abort_if($order->status !== Order::STATUS_DELIVERING, 403, 'Đơn không đang giao.');

        $order->load([
            'customer.addresses',
            'customer.truckStation',
            'customer.truckRoute',
            'items.variant.product',
            'returnRecords' => fn ($query) => $query->where('return_scope', 'partial'),
        ]);
        $warehouses = Warehouse::query()->orderBy('name')->get();
        $resumePaymentOnly = $order->returnRecords->isNotEmpty();

        return view('shipper.deliver-form', compact('order', 'warehouses', 'resumePaymentOnly'));
    }

    /**
     * Confirm delivery: delivering → delivered
     */
    public function markDelivered(Request $request, Order $order)
    {
        $this->authorizeShipper($order);
        abort_if($order->status !== Order::STATUS_DELIVERING, 422, 'Đơn không đang giao.');

        $resumePaymentOnly = $order->returnRecords()
            ->where('return_scope', 'partial')
            ->exists();

        if ($resumePaymentOnly) {
            $request->merge([
                'has_partial_return' => '0',
                'delivered_qty' => [],
                'partial_weight' => [],
            ]);
        }

        $order->loadMissing(['customer.truckStation', 'truckStation']);
        $isTruckStationDelivery = $order->use_truck_station === null
            ? ((bool) ($order->customer?->use_truck_station ?? false) && ! empty($order->customer?->truck_station_id))
            : (bool) $order->use_truck_station;

        $validationRules = [
            'collected_amount' => 'nullable|numeric|min:0',
            'proof_image' => 'nullable|image|max:5120',
            'truck_station_receipt_image' => 'nullable|image|max:5120',
            'weight_image' => 'nullable|image|max:5120',
            'actual_weight' => 'nullable|array',
            'actual_weight.*' => 'nullable|numeric|min:0|max:999999999.999',
            'delivered_qty' => 'nullable|array',
            'delivered_qty.*' => 'nullable|integer|min:0',
            'partial_weight' => 'nullable|array',
            'partial_weight.*' => 'nullable|numeric|min:0|max:999999999.999',
            'return_warehouse_id' => 'required_if:has_partial_return,1|nullable|exists:warehouses,id',
            'partial_return_reason' => 'required_if:has_partial_return,1|nullable|string',
        ];

        $request->validate($validationRules);

        $collectedAmount = $request->filled('collected_amount')
            ? (float) $request->input('collected_amount', 0)
            : null;

        // Validate partial_weight against each item's max weight (qty × unit_weight)
        if ($request->filled('has_partial_return') && $request->input('has_partial_return') == '1') {
            $order->loadMissing('items');
            $partialWeightInput = $request->input('partial_weight', []);
            $actualWeightInput = $request->input('actual_weight', []);
            $weightErrors = [];
            foreach ($order->items as $item) {
                $deliveredQty = (int) $request->input('delivered_qty.'.$item->id, $item->quantity);
                $entered = $partialWeightInput[$item->id] ?? null;
                if ($item->effective_priced_by_kg && $deliveredQty > 0 && $deliveredQty < (int) $item->quantity
                    && ($entered === null || $entered === '')) {
                    $weightErrors["partial_weight.{$item->id}"] = 'Nhập khối lượng thực giao khi giao một phần hàng tính theo kg.';
                    continue;
                }
                if ($entered === null || $entered === '') {
                    continue;
                }

                $baseWeight = $item->packed_weight !== null
                    ? (float) $item->packed_weight
                    : (($item->actual_weight !== null && (float) $item->actual_weight > 0)
                        ? (float) $item->actual_weight
                        : (float) $item->effective_unit_weight * (int) $item->quantity);

                if (array_key_exists($item->id, $actualWeightInput)
                    && $actualWeightInput[$item->id] !== null
                    && $actualWeightInput[$item->id] !== ''
                ) {
                    $baseWeight = max(0, (float) $actualWeightInput[$item->id]);
                }

                $maxWeight = max(0, $baseWeight);
                if ((float) $entered > $maxWeight) {
                    $weightErrors["partial_weight.{$item->id}"] = "Khối lượng giao của '{$item->variant?->name}' tối đa {$maxWeight} kg (đã nhập ".(float) $entered.' kg)';
                }
            }
            if (! empty($weightErrors)) {
                throw \Illuminate\Validation\ValidationException::withMessages($weightErrors);
            }
        }

        $proofImages = [];
        if ($request->hasFile('proof_image')) {
            $proofImages[] = $request->file('proof_image')->store('order-proofs', 'public');
        }

        if ($isTruckStationDelivery && $request->hasFile('truck_station_receipt_image')) {
            $proofImages[] = $request->file('truck_station_receipt_image')->store('order-proofs/truck-station', 'public');
        }

        if ($request->hasFile('weight_image')) {
            $proofImages[] = $request->file('weight_image')->store('order-proofs', 'public');
        }

        $order->loadMissing('items');

        $actualWeights = $request->input('actual_weight', []);
        $deliveredQtys = $request->input('delivered_qty', []);
        $partialWeights = $request->input('partial_weight', []);
        $hasPartialReturn = (bool) $request->input('has_partial_return', false);
        abort_if($hasPartialReturn && ! $order->canRequestReturn(), 422, 'Đơn đã được kế toán xác nhận, không thể trả hàng.');
        $returnWarehouseId = $hasPartialReturn ? (int) $request->input('return_warehouse_id') : null;
        $partialReturnReason = $hasPartialReturn ? (string) $request->input('partial_return_reason', 'other') : null;

        $partialReturnNotes = [];
        $returnedItems = []; // [order_item_id => variant, quantity and returned weight]

        DB::transaction(function () use ($order, $actualWeights, $deliveredQtys, $partialWeights, $hasPartialReturn, $returnWarehouseId, $partialReturnReason, &$partialReturnNotes, &$returnedItems) {
            foreach ($order->items as $item) {
                $updates = [];

                // Cập nhật cân thực tế nếu shipper nhập
                if (array_key_exists($item->id, $actualWeights) && $actualWeights[$item->id] !== null && $actualWeights[$item->id] !== '') {
                    $updates['actual_weight'] = $updates['delivered_weight'] = max(0, (float) $actualWeights[$item->id]);
                }

                // Xử lý giao 1 phần
                if ($hasPartialReturn && array_key_exists($item->id, $deliveredQtys)) {
                    $originalQty = (int) $item->quantity;
                    $deliveredQty = max(0, min((int) $deliveredQtys[$item->id], $originalQty));
                    $returnedQty = $originalQty - $deliveredQty;

                    if ($returnedQty > 0) {
                        $updates['quantity'] = $deliveredQty;

                        $baseWeight = $item->packed_weight !== null
                            ? (float) $item->packed_weight
                            : (($item->actual_weight !== null && (float) $item->actual_weight > 0)
                                ? (float) $item->actual_weight
                                : (float) $item->effective_unit_weight * $originalQty);
                        $deliveredWeight = 0.0;
                        $returnedWeight = 0.0;

                        // Lưu cân thực tế phần thực giao (ghi đè nếu shipper nhập partial_weight)
                        if ((bool) $item->effective_priced_by_kg) {
                            $deliveredWeight = $deliveredQty === 0 ? 0.0 : max(0, (float) $partialWeights[$item->id]);
                            $returnedWeight = max(0, round($baseWeight - $deliveredWeight, 3));
                            $updates['actual_weight'] = $updates['delivered_weight'] = $deliveredWeight;
                        }

                        $noteSegment = ($item->variant?->name ?? 'SP').': giao '.$deliveredQty.'/'.$originalQty.' (trả '.$returnedQty.')';
                        if ((bool) $item->effective_priced_by_kg) {
                            $noteSegment .= ' ~ '.$returnedWeight.' kg';
                        }

                        $partialReturnNotes[] = $noteSegment;
                        $returnedItems[$item->id] = [
                            'variant_id' => (int) $item->product_variant_id,
                            'returned_qty' => $returnedQty,
                            'returned_weight' => $returnedWeight,
                        ];
                    }
                }

                if (! empty($updates)) {
                    $effectiveQuantity = (int) ($updates['quantity'] ?? $item->quantity);
                    $effectiveWeight = (float) ($item->accounting_adjusted_weight
                        ?? $updates['delivered_weight']
                        ?? $item->delivered_weight
                        ?? $item->packed_weight
                        ?? 0);
                    $updates['total'] = (bool) $item->effective_priced_by_kg
                        ? round($effectiveWeight * (float) ($item->price ?? 0), 2)
                        : round($effectiveQuantity * (float) ($item->price ?? 0), 2);
                    $item->update($updates);
                }
            }

            // Tạo phiếu OrderReturn cho hàng chưa giao – kho sẽ xác nhận nhập sau
            if (! empty($returnedItems) && $returnWarehouseId) {
                $orderReturn = OrderReturn::create([
                    'order_id' => $order->id,
                    'customer_id' => $order->customer_id,
                    'warehouse_id' => $returnWarehouseId,
                    'created_by' => Auth::id(),
                    'status' => 'pending_warehouse',
                    'reason' => $partialReturnReason,
                    'return_scope' => 'partial',
                    'note' => 'Giao 1 phần: '.implode('; ', $partialReturnNotes),
                ]);

                foreach ($returnedItems as $info) {
                    ReturnItem::create([
                        'order_return_id' => $orderReturn->id,
                        'product_variant_id' => $info['variant_id'],
                        'quantity' => $info['returned_qty'],
                        'original_weight' => $info['returned_weight'],
                        'condition' => 'good',
                    ]);
                }
            }
        });

        $noteText = 'Giao hàng thành công.';
        if ($collectedAmount !== null && $collectedAmount > 0) {
            $noteText .= ' Đã thu: '.number_format($collectedAmount).'đ.';
        } else {
            $noteText .= ' Chưa thu tiền / thanh toán sau.';
        }

        if ($isTruckStationDelivery) {
            $stationName = $order->customer?->truckStation?->name ?: 'trạm xe';
            $noteText .= ' | Đã bàn giao hàng tại nhà xe: '.$stationName;
        }

        if (! empty($partialReturnNotes)) {
            $noteText .= ' | Giao 1 phần: '.implode('; ', $partialReturnNotes).' – Phiếu hoàn trả đã tạo';
        }

        // Tính lại bill từ items sau khi đã cập nhật cân/SL
        $order->loadMissing('items');
        $newSubtotal = (float) $order->items->sum(function ($item) {
            if ((bool) $item->effective_priced_by_kg) {
                $weight = (float) ($item->accounting_adjusted_weight ?? $item->delivered_weight ?? $item->packed_weight ?? 0);

                return $weight * (float) ($item->price ?? 0);
            }

            return (int) $item->quantity * (float) ($item->price ?? 0);
        });
        $shippingFee = (float) ($order->shipping_fee ?? 0);
        $foamBoxFee = (float) (($order->charge_foam_box_fee ?? false) ? ($order->foam_box_price ?? 0) : 0);
        [$newTotal, $vatAmount] = $this->customerOrderTotal($order, $newSubtotal, $shippingFee, $foamBoxFee);

        $isImportedOperationalDelivery = $order->accounting_sales_import_batch_id !== null
            && (bool) $order->needs_operational_completion;
        $finalStatus = $isImportedOperationalDelivery
            ? Order::STATUS_COMPLETED
            : Order::STATUS_DELIVERED;

        $deliveryUpdates = [
            'status' => $finalStatus,
            'collected_amount' => $collectedAmount,
            'delivered_at' => now(),
            'proof_images' => $proofImages,
            'subtotal_amount' => $newSubtotal,
            'vat_amount' => $vatAmount,
            'total' => $newTotal,
        ];

        if ($isImportedOperationalDelivery) {
            $deliveryUpdates += [
                'needs_operational_completion' => false,
                'operational_completion_note' => 'Shipper đã hoàn tất chặng giao từ kho đích tới khách hàng.',
                'operational_completed_by' => Auth::id(),
                'operational_completed_at' => now(),
            ];
        }

        $order->update($deliveryUpdates);

        OrderHistory::create([
            'order_id' => $order->id,
            'action' => 'delivered',
            'user_id' => Auth::id(),
            'role' => 'shipper',
            'status_before' => Order::STATUS_DELIVERING,
            'status_after' => $finalStatus,
            'note' => $noteText,
        ]);

        $successMsg = 'Xác nhận giao hàng thành công!';
        if (! empty($partialReturnNotes)) {
            $successMsg .= ' Đã tạo phiếu hoàn trả '.count($returnedItems).' sản phẩm – chờ kho xác nhận nhập.';
        }

        $routeDate = $order->created_at?->toDateString() ?: Carbon::today()->toDateString();

        return redirect()->route('shipper.available', ['date' => $routeDate])
            ->with('success', $successMsg.' Tiếp tục nhận đơn kế tiếp trong lộ trình.');
    }

    /**
     * Show return form.
     */
    public function returnForm(Order $order)
    {
        $this->authorizeShipper($order);
        abort_unless($order->canRequestReturn(), 422, 'Đơn đã được kế toán xác nhận, không thể trả hàng.');
        abort_if($order->status !== Order::STATUS_DELIVERING, 403, 'Đơn không đang giao.');

        $order->load(['customer.addresses', 'items.variant.product', 'warehouse', 'histories.user.warehouse']);
        $warehouses = Warehouse::query()->orderBy('name')->get();
        $sourceWarehouse = $this->resolveOrderWarehouse($order);

        return view('shipper.return-form', compact('order', 'warehouses', 'sourceWarehouse'));
    }

    /**
     * Submit return: delivering → returning
     */
    public function storeReturn(Request $request, Order $order)
    {
        $this->authorizeShipper($order);
        abort_unless($order->canRequestReturn(), 422, 'Đơn đã được kế toán xác nhận, không thể trả hàng.');
        abort_if($order->status !== Order::STATUS_DELIVERING, 422, 'Đơn không đang giao.');

        $request->validate([
            'return_reason' => 'required|string',
            'return_note' => 'nullable|string|max:500',
            'return_image' => 'required|image|max:5120',
            'return_warehouse_id' => 'required|exists:warehouses,id',
        ]);

        $imagePath = $request->file('return_image')->store('order-returns-proof', 'public');
        $returnWarehouse = Warehouse::query()->findOrFail((int) $request->input('return_warehouse_id'));

        $shipperNote = trim((string) $request->input('return_note', ''));
        $warehouseNote = 'Kho trả về: '.$returnWarehouse->name;
        $shipperNote = $shipperNote !== '' ? $shipperNote.' | '.$warehouseNote : $warehouseNote;

        $updateData = [
            'status' => Order::STATUS_RETURNING,
            'return_reason' => $request->return_reason,
            'shipper_note' => $shipperNote,
            'proof_images' => [$imagePath],
        ];

        if (Schema::hasColumn('orders', 'return_warehouse_id')) {
            $updateData['return_warehouse_id'] = $returnWarehouse->id;
        }

        if (Schema::hasColumn('orders', 'warehouse_id')) {
            $updateData['warehouse_id'] = $returnWarehouse->id;
        }

        $order->update($updateData);

        $isReturnOrder = (bool) ($order->is_return_order ?? false)
            || (string) ($order->order_type ?? '') === 'order_return'
            || (string) ($order->workflow_code ?? '') === 'order_return';

        if ($isReturnOrder) {
            $order->loadMissing('items');

            $orderReturn = OrderReturn::firstOrCreate(
                [
                    'order_id' => $order->id,
                    'status' => 'pending_warehouse',
                ],
                [
                    'customer_id' => $order->customer_id,
                    'warehouse_id' => $returnWarehouse->id,
                    'created_by' => Auth::id(),
                    'reason' => $request->return_reason,
                    'return_scope' => 'full',
                    'refund_amount' => (float) ($order->total ?? 0),
                    'note' => trim($shipperNote.' | Đơn hoàn trả từ sale'),
                ]
            );

            $orderReturn->update([
                'warehouse_id' => $returnWarehouse->id,
                'reason' => $request->return_reason,
                'refund_amount' => (float) ($order->total ?? 0),
            ]);

            if ($orderReturn->returnItems()->count() === 0) {
                foreach ($order->items as $item) {
                    ReturnItem::create([
                        'order_return_id' => $orderReturn->id,
                        'product_variant_id' => $item->product_variant_id,
                        'quantity' => (int) $item->quantity,
                        'condition' => 'good',
                    ]);
                }
            }
        }

        OrderHistory::create([
            'order_id' => $order->id,
            'action' => 'return_request',
            'user_id' => Auth::id(),
            'role' => 'shipper',
            'status_before' => Order::STATUS_DELIVERING,
            'status_after' => Order::STATUS_RETURNING,
            'note' => 'Shipper gửi trả hàng: '.$request->return_reason.' | '.$warehouseNote,
        ]);

        return redirect()->route('shipper.my-orders')->with('success', 'Đã gửi yêu cầu trả hàng về kho.');
    }

    /**
     * Delivery history.
     */
    public function history(Request $request)
    {
        $date = $request->input('date');
        $fromDate = $request->input('from_date');
        $toDate = $request->input('to_date');
        $period = $request->input('period');

        // Default landing state: show today's deliveries when no filters are provided.
        if (empty($date) && empty($fromDate) && empty($toDate) && empty($period)) {
            $period = 'today';
        }

        if (empty($date) && ! empty($period)) {
            $today = Carbon::today();

            if ($period === 'today') {
                $date = $today->toDateString();
            } elseif (in_array($period, ['7', '15', '30'], true)) {
                $fromDate = $today->copy()->subDays(((int) $period) - 1)->toDateString();
                $toDate = $today->toDateString();
            }
        }

        $query = Order::with('customer')
            ->where('shipper_id', Auth::id())
            ->whereIn('status', ['delivered', Order::STATUS_RETURNING, Order::STATUS_RETURNED_COMPLETED, 'completed'])
            ->when(! empty($date), function ($q) use ($date) {
                $q->whereDate('updated_at', $date);
            }, function ($q) use ($fromDate, $toDate) {
                if (! empty($fromDate)) {
                    $q->whereDate('updated_at', '>=', $fromDate);
                }

                if (! empty($toDate)) {
                    $q->whereDate('updated_at', '<=', $toDate);
                }
            });

        $summaryOrders = (clone $query)->get([
            'status',
            'shipping_fee',
            'charge_shipping_fee',
            'collected_amount',
        ]);

        $stats = [
            'total' => $summaryOrders->count(),
            'delivered' => $summaryOrders->where('status', 'delivered')->count(),
            'returning' => $summaryOrders->where('status', Order::STATUS_RETURNING)->count(),
            'completed' => $summaryOrders->where('status', 'completed')->count(),
            'total_ship_fee' => $summaryOrders->sum(function ($order) {
                return ($order->charge_shipping_fee ?? true) ? (float) ($order->shipping_fee ?? 0) : 0;
            }),
            'total_collected' => (float) $summaryOrders->sum(function ($order) {
                return (float) ($order->collected_amount ?? 0);
            }),
        ];

        $orders = $query
            ->orderByDesc('updated_at')
            ->paginate(20);

        $filters = [
            'date' => $date,
            'from_date' => $fromDate,
            'to_date' => $toDate,
            'period' => $period,
        ];

        return view('shipper.history', compact('orders', 'stats', 'filters'));
    }

    public function historyDetail(Order $order)
    {
        $this->authorizeShipper($order);

        abort_unless(
            in_array($order->status, ['delivered', Order::STATUS_RETURNING, Order::STATUS_RETURNED_COMPLETED, 'completed'], true),
            404,
            'Đơn hàng này chưa có trong lịch sử giao hàng.'
        );

        $order->load([
            'customer.addresses',
            'customer.truckStation',
            'items.variant.product',
            'warehouse',
            'returnWarehouse',
            'histories.user',
            'shipper',
        ]);

        $deliveryHistory = $order->histories
            ->where('action', 'delivered')
            ->sortByDesc('created_at')
            ->first();

        $latestReturn = OrderReturn::query()
            ->with(['warehouse', 'creator', 'returnItems.productVariant'])
            ->where('order_id', $order->id)
            ->latest('id')
            ->first();

        return view('shipper.history-detail', compact('order', 'deliveryHistory', 'latestReturn'));
    }

    protected function authorizeShipper(Order $order): void
    {
        if ($order->shipper_id !== Auth::id() && ! Auth::user()->hasRole('admin')) {
            abort(403, 'Bạn không có quyền thực hiện hành động này.');
        }
    }

    protected function resolveOrderWarehouse(Order $order): ?Warehouse
    {
        if ($order->warehouse) {
            return $order->warehouse;
        }

        $packingHistory = $order->histories
            ->whereIn('action', ['complete_packing', 'warehouse_complete_packing'])
            ->sortByDesc('id')
            ->first();

        return $packingHistory?->user?->warehouse;
    }

    private function inventoryBusinessDateForOrder(Order $order): string
    {
        if ($order->accounting_sales_import_batch_id && $order->delivery_date) {
            return $order->delivery_date->toDateString();
        }

        return $order->created_at?->toDateString() ?? now()->toDateString();
    }

    private function releaseReservationsForAcceptedHistoricalOrder(Order $order): void
    {
        $orderItemIds = $order->items->pluck('id')->all();
        if ($orderItemIds === []) {
            return;
        }

        $inventoryIds = InventoryReservation::query()
            ->whereIn('order_item_id', $orderItemIds)
            ->lockForUpdate()
            ->pluck('inventory_id')
            ->unique()
            ->values();

        InventoryReservation::query()->whereIn('order_item_id', $orderItemIds)->delete();

        foreach ($inventoryIds as $inventoryId) {
            $inventory = Inventory::query()->lockForUpdate()->find($inventoryId);
            if (! $inventory) {
                continue;
            }

            $inventory->reserved_quantity = max(
                0,
                (int) InventoryReservation::query()
                    ->where('inventory_id', $inventory->id)
                    ->sum('quantity')
            );
            $inventory->save();
        }
    }

    private function deductStockForAcceptedOrderItem(Order $order, InventoryDocument $document, $item, int $warehouseId): void
    {
        $remaining = (int) $item->quantity;

        $reservations = InventoryReservation::query()
            ->where('order_item_id', $item->id)
            ->lockForUpdate()
            ->get();

        foreach ($reservations as $reservation) {
            $inventory = Inventory::query()->lockForUpdate()->find($reservation->inventory_id);
            if (! $inventory) {
                continue;
            }

            // A received transfer makes the pickup warehouse authoritative.
            // Legacy reservations at the source must not export source stock again.
            if ((int) $inventory->warehouse_id !== $warehouseId) {
                $reservation->delete();
                $inventory->reserved_quantity = $inventory->reservations()->sum('quantity');
                $inventory->save();

                continue;
            }

            // Legacy reservations can be duplicated or exceed the stock left
            // on one inventory row. Consume only real stock not held by others,
            // then let the fallback allocate the balance in this warehouse.
            $otherReserved = (float) $inventory->reservations()
                ->where('id', '!=', $reservation->id)->sum('quantity');
            $inventory->reserved_quantity = $inventory->reservations()->sum('quantity');
            $inventory->save(); // Synchronize the held balance before consuming it.
            $stockForThisOrder = $reservation->received_transfer_id
                ? (float) $inventory->quantity
                : (float) $inventory->quantity - $otherReserved;
            $deductQty = min(max(0, $remaining), max(0, (int) $reservation->quantity), max(0, (int) floor($stockForThisOrder)));
            $reservation->delete();
            $inventory->reserved_quantity = $inventory->reservations()->sum('quantity');
            $inventory->quantity -= $deductQty;
            $inventory->save();

            if ($deductQty > 0) {
                InventoryMovement::create([
                    'inventory_id' => $inventory->id,
                    'quantity' => -$deductQty,
                    'type' => 'export',
                    'reference_id' => $document->id,
                    'reference_type' => InventoryDocument::class,
                    'user_id' => Auth::id(),
                ]);
                $remaining -= $deductQty;
            }
        }

        if ($remaining > 0) {
            $inventories = Inventory::query()
                ->where('product_variant_id', $item->product_variant_id)
                ->where('warehouse_id', $warehouseId)
                ->orderByDesc('quantity')
                ->lockForUpdate()
                ->get();

            foreach ($inventories as $inventory) {
                if ($remaining <= 0) {
                    break;
                }

                $inventory->reserved_quantity = $inventory->reservations()->sum('quantity');
                $available = (int) $inventory->quantity - (int) $inventory->reserved_quantity;
                if ($available <= 0) {
                    continue;
                }

                $deductQty = min($remaining, $available);

                $inventory->quantity -= $deductQty;
                $inventory->save();

                InventoryMovement::create([
                    'inventory_id' => $inventory->id,
                    'quantity' => -$deductQty,
                    'type' => 'export',
                    'reference_id' => $document->id,
                    'reference_type' => InventoryDocument::class,
                    'user_id' => Auth::id(),
                ]);

                $remaining -= $deductQty;
            }
        }

        if ($remaining > 0) {
            throw new \RuntimeException('Không đủ tồn kho khả dụng để xuất cho đơn #'.($order->code ?: $order->id));
        }

        $this->syncVariantStockFromInventories((int) $item->product_variant_id);
    }

    /**
     * The order's current group is authoritative. A transfer may retain a
     * legacy direct-slip entry after its order is regrouped; that stale entry
     * must not hide the dispatch slip which now contains the order group.
     */
    private function currentDispatchSlipForWarehouseTransfer(WarehouseTransfer $transfer): ?WarehouseDispatchSlip
    {
        return $this->currentDispatchEntryForWarehouseTransfer($transfer)?->slip;
    }

    private function currentDispatchEntryForWarehouseTransfer(
        WarehouseTransfer $transfer,
        ?int $dispatchSlipId = null
    ): ?WarehouseDispatchSlipEntry {
        $order = $transfer->order;
        if (! $order) {
            return $transfer->dispatchEntry;
        }

        $entry = WarehouseDispatchSlipEntry::query()
            ->with('slip')
            ->select('warehouse_dispatch_slip_entries.*')
            ->join('warehouse_dispatch_slips', 'warehouse_dispatch_slips.id', '=', 'warehouse_dispatch_slip_entries.warehouse_dispatch_slip_id')
            ->when(
                $dispatchSlipId,
                fn ($query) => $query->where('warehouse_dispatch_slips.id', $dispatchSlipId),
                fn ($query) => $query->whereIn('warehouse_dispatch_slips.status', [
                    WarehouseDispatchSlip::STATUS_DRAFT,
                    WarehouseDispatchSlip::STATUS_FINALIZED,
                ])
            )
            ->where('warehouse_dispatch_slips.source_warehouse_id', $transfer->source_warehouse_id)
            ->where('warehouse_dispatch_slips.target_warehouse_id', $transfer->target_warehouse_id)
            ->where(function ($entryQuery) use ($transfer, $order): void {
                $entryQuery->where('warehouse_dispatch_slip_entries.warehouse_transfer_id', $transfer->id)
                    ->orWhereHas('orderTransfer.orders', fn ($orders) => $orders->whereKey($order->id))
                    // Phiếu đã chốt giữ snapshot ngay cả khi đơn sau đó bị
                    // gỡ/đổi nhóm, nên snapshot mới là dấu vết bền vững nhất.
                    ->orWhereJsonContains('warehouse_dispatch_slip_entries.snapshot->orders', ['id' => (int) $order->id])
                    ->orWhere('warehouse_dispatch_slip_entries.snapshot->order->id', (int) $order->id);
            })
            ->orderByDesc('warehouse_dispatch_slips.business_date')
            ->orderByDesc('warehouse_dispatch_slips.id')
            ->first();

        return $entry;
    }

    private function dispatchOrderSnapshot(?WarehouseDispatchSlipEntry $entry, int $orderId): array
    {
        if (! $entry || empty($entry->snapshot)) {
            return [];
        }

        if (($entry->snapshot['type'] ?? null) === 'order_transfer') {
            return (array) (collect($entry->snapshot['orders'] ?? [])->firstWhere('id', $orderId) ?? []);
        }

        if (($entry->snapshot['type'] ?? null) === 'warehouse_transfer'
            && (int) ($entry->snapshot['order']['id'] ?? 0) === $orderId) {
            return (array) ($entry->snapshot['order'] ?? []);
        }

        return [];
    }

    private function deductStockForWarehouseTransferItem(Order $order, InventoryDocument $document, $item, int $warehouseId): void
    {
        // Hàng đóng riêng phải xuất từ reservation của chính đơn trước,
        // không lấy phần khả dụng khác rồi để reservation cũ ở kho gửi.
        $this->deductStockForAcceptedOrderItem($order, $document, $item, $warehouseId);
    }

    private function authorizeWarehouseTransferShipper(WarehouseTransfer $transfer, ?Request $request = null): void
    {
        $user = Auth::user();
        if (! $user) {
            abort(403);
        }

        if ($user->hasRole('admin') || $user->hasRole('manager_shipper')) {
            return;
        }

        if ($request?->attributes->get('warehouse_direct_receipt') === true
            && $user->hasRole('warehouse')
            && (int) $user->warehouse_id === (int) $transfer->target_warehouse_id
        ) {
            return;
        }

        if ((int) $transfer->shipper_id !== (int) $user->id) {
            abort(403, 'Bạn không có quyền thao tác phiếu điều chuyển này.');
        }
    }

    private function syncVariantStockFromInventories(int $variantId): void
    {
        $totalStock = (int) Inventory::query()
            ->where('product_variant_id', $variantId)
            ->sum('quantity');

        ProductVariant::query()
            ->where('id', $variantId)
            ->update(['stock' => $totalStock]);
    }

    /**
     * Manager Shipper: Manage order assignments to shippers
     */
    public function manageAssignments(Request $request)
    {
        $this->authorizeManagerShipper();

        // Get orders that can be planned for a shipper before packing finishes
        $selectedDate = $request->filled('date')
            ? Carbon::parse($request->input('date'))->toDateString()
            : Carbon::today()->toDateString();

        $request->validate(['warehouse_id' => ['nullable', 'integer', 'min:0']]);
        $selectedWarehouseId = $request->integer('warehouse_id');

        $this->applyDefaultShipperAssignmentsForDate($selectedDate);

        $ordersQuery = $this->assignmentOrdersForDate($selectedDate, $selectedWarehouseId);
        $overdueOrders = (clone $ordersQuery)
            ->where('orders.status', Order::STATUS_OVERDUE_DELIVERY)
            ->whereNull('orders.trash_at')
            ->withOnly('customer:id,name')
            ->get(['orders.id', 'orders.customer_id', 'orders.code', 'orders.delivery_date']);

        $assignedOrdersCount = (clone $ordersQuery)->whereNotNull('shipper_id')->count();
        $unassignedOrdersCount = (clone $ordersQuery)->whereNull('shipper_id')->count();
        $totalOrdersCount = $assignedOrdersCount + $unassignedOrdersCount;

        $unassignedOrders = (clone $ordersQuery)
            ->whereNull('shipper_id')
            ->paginate(15)
            ->withQueryString();

        $this->attachAssignmentOriginWarehouses($unassignedOrders->getCollection());
        $this->attachAssignmentTimelines($unassignedOrders->getCollection());

        $assignedOrderCollection = (clone $ordersQuery)
            ->whereNotNull('shipper_id')
            ->get();

        $this->attachAssignmentOriginWarehouses($assignedOrderCollection);
        $this->attachAssignmentTimelines($assignedOrderCollection);

        $assignedOrders = $assignedOrderCollection
            ->groupBy('shipper_id')
            ->map(function ($orders) {
                return $orders
                    ->sortBy(function ($order) {
                        return [
                            $order->delivery_time ?: '23:59:59',
                            $order->daily_sequence ?? PHP_INT_MAX,
                            $order->created_at?->timestamp ?? 0,
                            $order->id,
                        ];
                    })
                    ->values();
            });

        // Get available shippers from team (users with shipper role)
        $shippers = \App\Models\User::query()
            ->whereHas('roles', function ($q) {
                $q->whereIn('name', ['shipper', 'manager_shipper']);
            })
            ->where('id', '!=', Auth::id())
            ->where('show_in_shipper_assignment', true)
            ->orderBy('name')
            ->get();

        $shipperScheduleConfirmedAt = [];
        $shipperScheduleChanges = [];
        $shipperScheduleStatuses = $this->resolveShipperScheduleStatuses(
            $selectedDate,
            $assignedOrders,
            $shipperScheduleConfirmedAt,
            $shipperScheduleChanges
        );
        $hasUnpublishedSchedules = collect($shipperScheduleStatuses)->contains(fn ($status) => in_array($status, ['none', 'changed', 'rejected'], true));

        $warehouses = Warehouse::query()->orderBy('name')->get();
        $historyCount = ShipperDispatchHistory::query()
            ->whereDate('schedule_date', $selectedDate)
            ->count();
        $activeDispatch = $this->latestDispatchForDate($selectedDate);
        $view = $request->routeIs('accounting.*')
            ? 'accounting.ship.manage-assignments'
            : 'shipper.manage-assignments';

        return view($view, compact(
            'unassignedOrders',
            'assignedOrders',
            'shippers',
            'selectedDate',
            'selectedWarehouseId',
            'assignedOrdersCount',
            'unassignedOrdersCount',
            'totalOrdersCount',
            'overdueOrders',
            'shipperScheduleStatuses',
            'shipperScheduleConfirmedAt',
            'shipperScheduleChanges',
            'hasUnpublishedSchedules',
            'warehouses',
            'historyCount',
            'activeDispatch'
        ));
    }

    private function assignmentOrdersForDate(string $selectedDate, int $selectedWarehouseId, bool $onlyOverdue = false)
    {
        $archivedPlannedOrderIds = $this->archivedPlannedOrderIdsForDate($selectedDate);
        $ordersQuery = Order::with([
            'customer.defaultShipper',
            'customer.truckStation',
            'customer.truckRoute.stops.station',
            'items.product',
            'items.variant.product',
            'shipper',
            'user',
            'warehouse',
            'warehouseTransfers' => fn ($query) => $query
                ->with(['sourceWarehouse:id,name', 'targetWarehouse:id,name', 'shipper:id,name'])
                ->orderByDesc('created_at')
                ->orderByDesc('id'),
            'histories' => fn ($query) => $query
                ->whereIn('action', [
                    'start_packing',
                    'complete_packing',
                    'shipper_pickup_warehouse_transfer',
                    'shipper_deliver_warehouse_transfer',
                    'warehouse_transfer_received',
                    'undo_start_packing',
                    'shipper_accepted',
                    'shipper_pickup',
                    'shipper_start_shipping',
                    'mobile_update_delivery_status',
                    'mobile_complete_delivery',
                    ...$this->customerDeliveryCompletionActions(),
                ])
                ->with('user.warehouse:id,name')
                ->orderByDesc('created_at')
                ->orderByDesc('id'),
        ])
            ->where(function ($query) use ($archivedPlannedOrderIds): void {
                $query->where(fn ($eligible) => $this->constrainAssignmentStatuses($eligible));
                if ($archivedPlannedOrderIds !== []) {
                    $query->orWhereIn('orders.id', $archivedPlannedOrderIds);
                }
            })
            // Màn hình điều phối là sổ theo ngày tạo đơn. Không dùng
            // forWorkflowDate() tại đây vì scope đó cố ý kéo các đơn ngoại lệ
            // được khôi phục từ ngày cũ vào luồng vận hành hôm nay.
            ->where(function ($dateQuery) use ($selectedDate, $archivedPlannedOrderIds): void {
                $dateQuery->whereDate('orders.created_at', $selectedDate);
                if ($archivedPlannedOrderIds !== []) {
                    $dateQuery->orWhereIn('orders.id', $archivedPlannedOrderIds);
                }
            })
            ->orderByRaw("CASE WHEN delivery_time IS NULL OR delivery_time = '' THEN 1 ELSE 0 END")
            ->orderBy('delivery_time', 'asc')
            ->orderByRaw('CASE WHEN daily_sequence IS NULL THEN 1 ELSE 0 END')
            ->orderBy('daily_sequence', 'asc')
            ->orderBy('created_at', 'asc');

        if ($onlyOverdue) {
            $ordersQuery->where('orders.status', Order::STATUS_OVERDUE_DELIVERY)->whereNull('orders.trash_at');
        }

        if ($selectedWarehouseId > 0) {
            $matchingIds = (clone $ordersQuery)->get()->filter(
                fn ($order) => $this->resolveAssignmentOriginWarehouse($order)?->id === $selectedWarehouseId
            )->modelKeys();
            $ordersQuery->whereIn('orders.id', $matchingIds);
        }

        return $ordersQuery;
    }

    private function attachAssignmentOriginWarehouses($orders): void
    {
        foreach ($orders as $order) {
            $warehouse = $this->resolveAssignmentOriginWarehouse($order);
            $order->setAttribute('assignment_origin_warehouse_id', $warehouse?->id);
            $order->setAttribute('assignment_origin_warehouse_name', $warehouse?->name);
        }
    }

    private function attachAssignmentTimelines($orders): void
    {
        foreach ($orders as $order) {
            $order->setAttribute('assignment_location', $this->resolveAssignmentLocation($order));
            $transfers = $order->warehouseTransfers->where('status', '!=', WarehouseTransfer::STATUS_CANCELLED)->sortBy('created_at');
            $pickedTransfer = $transfers->first(fn (WarehouseTransfer $transfer) => $transfer->picked_up_at !== null
                || in_array($transfer->status, [WarehouseTransfer::STATUS_IN_TRANSIT, WarehouseTransfer::STATUS_DELIVERED_WAITING_RECEIVE, WarehouseTransfer::STATUS_RECEIVED_COMPLETED], true)
            );
            $deliveredTransfer = $transfers->first(fn (WarehouseTransfer $transfer) => $transfer->delivered_at !== null
                || in_array($transfer->status, [WarehouseTransfer::STATUS_DELIVERED_WAITING_RECEIVE, WarehouseTransfer::STATUS_RECEIVED_COMPLETED], true)
            );
            $receivedTransfer = $transfers->first(fn (WarehouseTransfer $transfer) => $transfer->received_at !== null || $transfer->status === WarehouseTransfer::STATUS_RECEIVED_COMPLETED
            );
            $historyFor = fn (array $actions) => $order->histories
                ->whereIn('action', $actions)
                ->sortBy('created_at')
                ->first();
            $deliveryPickup = $historyFor(['shipper_accepted', 'shipper_pickup', 'shipper_start_shipping', 'mobile_update_delivery_status']);
            $completed = $historyFor($this->customerDeliveryCompletionActions())
                ?? $historyFor(['mobile_complete_delivery']);
            $transferLabel = function (?WarehouseTransfer $transfer): ?string {
                if (! $transfer) {
                    return null;
                }
                $from = $transfer->sourceWarehouse?->name;
                $to = $transfer->targetWarehouse?->name;

                return $from && $to ? $from.' → '.$to : ($to ?: $from);
            };
            $milestone = fn (string $label, bool $done, $at = null, ?string $detail = null) => [
                'label' => $label,
                'done' => $done,
                'at' => $at ? Carbon::parse($at)->format('d/m H:i') : null,
                'detail' => $detail,
            ];
            $isDelivering = in_array($order->status, [Order::STATUS_DELIVERING, Order::STATUS_IN_DELIVERY, Order::STATUS_SHIPPING, Order::STATUS_DELIVERED, Order::STATUS_COMPLETED], true);
            $isCompleted = in_array($order->status, [Order::STATUS_DELIVERED, Order::STATUS_COMPLETED, Order::STATUS_RETURNED_COMPLETED], true) || $completed !== null;
            $targetWarehouseName = $receivedTransfer?->targetWarehouse?->name
                ?: $transfers->last()?->targetWarehouse?->name
                ?: 'Kho nhận';

            $order->setAttribute('assignment_timeline', [
                $milestone('Đã lấy hàng', $pickedTransfer !== null, $pickedTransfer?->picked_up_at, $transferLabel($pickedTransfer)),
                $milestone('Được điều chuyển', $deliveredTransfer !== null, $deliveredTransfer?->delivered_at, $transferLabel($deliveredTransfer)),
                $milestone($targetWarehouseName, $receivedTransfer !== null, $receivedTransfer?->received_at, 'Đã nhập kho'),
                $milestone('Ship đã lấy đi giao', $deliveryPickup !== null || $isDelivering, $deliveryPickup?->created_at),
                $milestone('Hoàn thành', $isCompleted, $completed?->created_at ?? $order->delivered_at),
            ]);
        }
    }

    private function resolveAssignmentLocation(Order $order): string
    {
        if (in_array($order->status, [Order::STATUS_DELIVERED, Order::STATUS_COMPLETED], true)) {
            return 'Đã giao hàng cho khách';
        }

        if (in_array($order->status, [Order::STATUS_DELIVERING, Order::STATUS_IN_DELIVERY, Order::STATUS_SHIPPING], true)) {
            return ($order->shipper?->name ?: 'Shipper').' đang giao hàng cho khách';
        }

        // Chỉ phiếu mới nhất còn hiệu lực phản ánh chặng điều chuyển hiện tại.
        $transfer = $order->warehouseTransfers
            ->where('status', '!=', WarehouseTransfer::STATUS_CANCELLED)
            ->sortByDesc(fn (WarehouseTransfer $transfer) => sprintf(
                'transfer-%s-%020d', $transfer->created_at?->format('YmdHis.u') ?? '', (int) $transfer->id
            ))->first();
        if ($transfer) {
            $source = $transfer->sourceWarehouse?->name ?: 'kho xuất chưa xác định';
            $target = $transfer->targetWarehouse?->name ?: 'kho nhận chưa xác định';
            $driver = $transfer->shipper?->name ?: 'Tài xế chưa được gán';
            switch ($transfer->status) {
                case WarehouseTransfer::STATUS_PENDING_SHIPPER_PICKUP:
                    return 'Hàng tại '.$source.' — chờ '.$driver.' lấy chuyển đến '.$target;
                case WarehouseTransfer::STATUS_IN_TRANSIT:
                    return $driver.' đang vận chuyển từ '.$source.' đến '.$target;
                case WarehouseTransfer::STATUS_DELIVERED_WAITING_RECEIVE:
                    return $driver.' đã giao đến '.$target.' — chờ kho xác nhận nhận hàng';
                case WarehouseTransfer::STATUS_RECEIVED_COMPLETED:
                    return 'Hàng tại '.$target.' — kho đã nhận';
            }
        }

        $warehouse = $order->assignment_origin_warehouse_name ?: $order->warehouse?->name;
        $location = $warehouse ? ' tại '.$warehouse : ' — chưa xác định kho';

        return match ($order->status) {
            Order::STATUS_PACKED, Order::STATUS_READY_TO_SHIP => 'Đã đóng hàng'.$location.' — chờ shipper lấy',
            Order::STATUS_PACKING => 'Đang đóng hàng'.$location,
            Order::STATUS_RETURNING => 'Đang trả hàng về kho',
            Order::STATUS_RETURNED, Order::STATUS_RETURNED_COMPLETED => 'Đã trả hàng'.$location,
            Order::STATUS_OVERDUE_DELIVERY => 'Giao trễ — cần xác nhận vị trí hàng',
            default => 'Chờ đóng hàng'.$location,
        };
    }

    private function archivedPlannedOrderIdsForDate(string $selectedDate): array
    {
        $dispatchOrderIds = collect($this->latestDispatchForDate($selectedDate)?->route_plan ?? [])
            ->flatMap(fn ($shipperPlan) => $shipperPlan['routes'] ?? [])
            ->flatMap(fn ($route) => $route['orders'] ?? [])
            ->pluck('order_id')
            ->filter(fn ($id) => (int) $id > 0)
            ->map(fn ($id) => (int) $id);

        // Older published schedules predate shipper_dispatch_histories. Keep
        // their delivered/completed orders visible from their per-order audit
        // trail so a historical assignment day remains complete.
        $legacyOrderIds = Order::query()
            ->whereNotNull('shipper_id')
            ->whereDate('created_at', $selectedDate)
            ->whereHas('histories', fn ($history) => $history->whereIn('action', [
                'schedule_created',
                'schedule_confirmed',
                'schedule_rejected',
            ]))
            ->pluck('id')
            ->map(fn ($id) => (int) $id);

        return $dispatchOrderIds
            ->merge($legacyOrderIds)
            ->unique()
            ->values()
            ->all();
    }

    private function resolveAssignmentOriginWarehouse(Order $order): ?Warehouse
    {
        if ($order->warehouse) {
            return $order->warehouse;
        }

        $latestWarehouseHistory = $order->histories
            ->whereIn('action', ['start_packing', 'complete_packing', 'warehouse_transfer_received', 'undo_start_packing'])
            ->sortByDesc(fn (OrderHistory $history) => sprintf(
                '%s-%020d',
                $history->created_at?->format('YmdHis.u') ?? '',
                (int) $history->id
            ))
            ->first();

        if ($latestWarehouseHistory?->action === 'undo_start_packing') {
            return null;
        }

        if ($latestWarehouseHistory?->user?->warehouse) {
            return $latestWarehouseHistory->user->warehouse;
        }

        return $order->warehouseTransfers
            ->sortByDesc(fn (WarehouseTransfer $transfer) => sprintf(
                '%s-%020d',
                $transfer->received_at?->format('YmdHis.u') ?? '',
                (int) $transfer->id
            ))
            ->first()?->targetWarehouse;
    }

    public function assignmentHistory(Request $request)
    {
        $this->authorizeManagerShipper();

        $latestDate = ShipperDispatchHistory::query()->max('schedule_date');
        $selectedDate = $request->filled('date')
            ? Carbon::parse($request->input('date'))->toDateString()
            : ($latestDate ?: Carbon::today()->toDateString());

        $versions = ShipperDispatchHistory::query()
            ->with(['creator:id,name', 'revoker:id,name'])
            ->whereDate('schedule_date', $selectedDate)
            ->orderByDesc('version')
            ->get();

         

        $selectedHistory = $request->filled('history_id')
            ? $versions->firstWhere('id', (int) $request->input('history_id'))
            : $versions->first();
        $selectedHistory ??= $versions->first();
        $latestActiveHistory = $versions->first(fn (ShipperDispatchHistory $history) => $history->revoked_at === null);
        $routePlan = $selectedHistory?->route_plan ?? [];

        if ($request->input('download') === 'excel') {
            abort_unless($selectedHistory, 404, 'Ngày này chưa có bản điều phối.');

            return \Maatwebsite\Excel\Facades\Excel::download(
                new \App\Exports\DispatchHistoryExport($selectedHistory),
                'dieu-phoi-tong-'.$selectedDate.'-lan-'.$selectedHistory->version.'.xlsx'
            );
        }

        return view('shipper.manage-assignments-review', [
            'selectedDate' => $selectedDate,
            'notes' => $selectedHistory?->notes ?? '',
            'routePlan' => $routePlan,
            'routePlanJson' => json_encode($routePlan, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'readOnly' => true,
            'historyVersions' => $versions,
            'selectedHistory' => $selectedHistory,
            'latestActiveHistory' => $latestActiveHistory,
        ]);
    }

    public function revokeAssignmentHistory(ShipperDispatchHistory $dispatch)
    {
        $this->authorizeManagerShipper();

        DB::transaction(function () use ($dispatch): void {
            $dispatches = ShipperDispatchHistory::query()->whereDate('schedule_date', $dispatch->schedule_date)->orderByDesc('version')->orderByDesc('id')->lockForUpdate()->get();
            $dispatch = $dispatches->firstWhere('id', $dispatch->id);
            abort_unless($dispatch, 404);
            abort_if($dispatch->revoked_at !== null, 422, 'Lộ trình này đã được thu hồi trước đó.');
            $latestActive = $dispatches->first(fn ($history) => $history->revoked_at === null);
            abort_unless($latestActive?->is($dispatch), 422, 'Chỉ có thể thu hồi lộ trình đang được gửi cho shipper.');

            $orderIds = $this->dispatchOrderIds($dispatch);
            $orders = Order::query()->whereIn('id', $orderIds)->orderBy('id')->lockForUpdate()->get();
            $protectedIds = Order::query()->whereIn('id', $orderIds)
                ->where(function ($query): void {
                    $query->whereIn('status', array_merge($this->activeDeliveryStatuses(), [
                        Order::STATUS_DELIVERED, Order::STATUS_COMPLETED, Order::STATUS_RETURNED_COMPLETED,
                    ]))->orWhereHas('histories', fn ($history) => $history->whereIn('action', $this->customerDeliveryCompletionActions()));
                })->pluck('id')->map(fn ($id) => (int) $id)->all();
            $recallable = $orders->reject(fn ($order) => in_array((int) $order->id, $protectedIds, true));
            abort_if($recallable->isEmpty(), 422, 'Không còn đơn có thể thu hồi. Các đơn đang giao hoặc hoàn tất được giữ nguyên.');

            // Invalidate earlier published versions too, so clients cannot fall back to an old route.
            ShipperDispatchHistory::query()->whereIn('id', $dispatches->pluck('id'))->whereNull('revoked_at')
                ->update(['revoked_at' => now(), 'revoked_by' => Auth::id()]);
            // Preserve a live snapshot containing only stops already in delivery/completed.
            if ($protectedIds !== []) {
                $preservedPlan = collect($dispatch->route_plan ?? [])->map(function ($plan) use ($protectedIds) {
                    $plan['routes'] = collect($plan['routes'] ?? [])->map(function ($route) use ($protectedIds) {
                        $route['orders'] = collect($route['orders'] ?? [])->filter(fn ($row) => in_array((int) ($row['order_id'] ?? 0), $protectedIds, true))->values()->all();
                        return $route;
                    })->filter(fn ($route) => count($route['orders']) > 0)->values()->all();
                    return $plan;
                })->filter(fn ($plan) => count($plan['routes']) > 0)->values()->all();
                $preserved = $dispatch->replicate();
                $preserved->forceFill(['version' => (int) $dispatches->max('version') + 1, 'route_plan' => $preservedPlan, 'revoked_at' => null, 'revoked_by' => null]);
                $preserved->save();
            }
            foreach ($recallable as $order) {
                OrderHistory::create([
                    'order_id' => $order->id,
                    'action' => 'schedule_revoked',
                    'user_id' => Auth::id(),
                    'role' => 'manager_shipper',
                    'status_before' => $order->status,
                    'status_after' => $order->status,
                    'note' => 'Manager shipper đã thu hồi lộ trình giao hàng phiên bản '.$dispatch->version.'.',
                ]);
            }
        });

        return redirect()->route('shipper.manage-assignments', ['date' => $dispatch->schedule_date->toDateString()])
            ->with('success', 'Đã thu hồi các đơn chưa giao; giữ nguyên đơn đang giao và hoàn tất. Bạn có thể sắp xếp lại và bấm Xem lại & Gửi xác nhận để gửi lại cho shipper.');
    }

    public function destroyAssignmentHistory(ShipperDispatchHistory $dispatch)
    {
        $this->authorizeManagerShipper();

        $latestActive = ShipperDispatchHistory::query()
            ->whereDate('schedule_date', $dispatch->schedule_date)
            ->whereNull('revoked_at')
            ->orderByDesc('version')->orderByDesc('id')->first();
        abort_if($latestActive?->is($dispatch), 422, 'Hãy thu hồi lộ trình đang gửi trước khi xóa.');

        $date = $dispatch->schedule_date->toDateString();
        $dispatch->delete();

        return redirect()->route('shipper.manage-assignments.history', ['date' => $date])
            ->with('success', 'Đã xóa lộ trình cũ khỏi lịch sử.');
    }

    public function autoCompleteShipperRoute(Request $request, ShipperDispatchHistory $dispatch, User $shipper)
    {
        $this->authorizeManagerShipper();
        abort_unless($shipper->hasRole(['shipper', 'manager_shipper']) && \App\Models\Setting::enabled('shipper_auto_complete_'.$shipper->id), 403, 'Shipper chưa được Admin bật tính năng hoàn thành tự động.');
        DB::transaction(function () use ($dispatch, $shipper) {
            $active = ShipperDispatchHistory::whereDate('schedule_date', $dispatch->schedule_date)->whereNull('revoked_at')->orderByDesc('version')->orderByDesc('id')->lockForUpdate()->first();
            abort_unless($active && $active->id === $dispatch->id, 422, 'Lộ trình đã thay đổi hoặc bị thu hồi. Vui lòng tải lại.');
            $plan = collect($active->route_plan ?? [])->first(fn ($plan) => (int) ($plan['shipper_id'] ?? 0) === (int) $shipper->id);
            $ids = collect($plan['routes'] ?? [])->flatMap(fn ($route) => $route['orders'] ?? [])->pluck('order_id')->unique();
            abort_if($ids->isEmpty(), 422, 'Chưa có lộ trình đã gửi cho shipper này.');
            $orders = Order::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            abort_unless($orders->count() === $ids->count(), 422, 'Có đơn không còn tồn tại.');
            foreach ($orders as $order) {
                abort_unless((int) $order->shipper_id === (int) $shipper->id, 422, 'Có đơn đã được chuyển sang shipper khác.');
                if (in_array($order->status, [Order::STATUS_DELIVERED, Order::STATUS_COMPLETED, Order::STATUS_RETURNED_COMPLETED], true)
                    || $order->histories()->whereIn('action', $this->customerDeliveryCompletionActions())->exists()) {
                    continue;
                }
                abort_unless(in_array($order->status, array_merge(['packed', Order::STATUS_READY_TO_SHIP], $this->activeDeliveryStatuses()), true), 422, 'Chỉ hoàn thành đơn đã đóng hàng hoặc đang giao.');
                abort_if(\App\Models\WarehouseTransfer::where('order_id', $order->id)->whereNotIn('status', ['received_completed', 'cancelled', 'rejected'])->exists(), 422, 'Đơn còn điều chuyển kho chưa hoàn thành.');
                $before = $order->status;
                $order->forceFill(['status' => Order::STATUS_DELIVERED, 'delivered_at' => $order->delivered_at ?? now()])->save();
                foreach (['schedule_confirmed', 'manager_route_completed'] as $action) {
                    OrderHistory::create(['order_id' => $order->id, 'action' => $action, 'user_id' => Auth::id(), 'role' => 'manager_shipper', 'status_before' => $before, 'status_after' => Order::STATUS_DELIVERED, 'note' => 'Điều phối xác nhận và hoàn thành thay shipper được Admin cấu hình; lộ trình phiên bản '.$active->version.'.']);
                }
            }
        });
        if ($request->expectsJson()) {
            return $this->assignmentMutationResponse($request, 'Đã xác nhận và hoàn thành các đơn trong lộ trình của shipper.');
        }
        return redirect()->route('shipper.manage-assignments', ['date' => $dispatch->schedule_date->toDateString()])->with('success', 'Đã xác nhận và hoàn thành các đơn trong lộ trình của shipper.');
    }

    public function completeAssignmentHistory(ShipperDispatchHistory $dispatch)
    {
        $this->authorizeManagerShipper();
        abort_if($dispatch->revoked_at !== null, 422, 'Lộ trình đã thu hồi không thể đánh dấu hoàn tất.');

        $latestActive = ShipperDispatchHistory::query()
            ->whereDate('schedule_date', $dispatch->schedule_date)
            ->whereNull('revoked_at')
            ->orderByDesc('version')->orderByDesc('id')->first();
        abort_unless($latestActive?->is($dispatch), 422, 'Chỉ có thể hoàn tất lộ trình đang hoạt động.');

        $orders = Order::query()->whereIn('id', $this->dispatchOrderIds($dispatch))
            ->whereNotIn('status', [Order::STATUS_DELIVERED, Order::STATUS_COMPLETED, Order::STATUS_RETURNED_COMPLETED, 'cancelled', 'canceled'])
            ->get();
        abort_if($orders->isEmpty(), 422, 'Lộ trình không còn đơn cần đánh dấu hoàn tất.');

        DB::transaction(function () use ($orders, $dispatch): void {
            foreach ($orders as $order) {
                $before = $order->status;
                $order->forceFill([
                    'status' => Order::STATUS_DELIVERED,
                    'delivered_at' => $order->delivered_at ?? now(),
                ])->save();
                OrderHistory::create([
                    'order_id' => $order->id,
                    'action' => 'manager_route_completed',
                    'user_id' => Auth::id(),
                    'role' => 'manager_shipper',
                    'status_before' => $before,
                    'status_after' => Order::STATUS_DELIVERED,
                    'note' => 'Manager shipper đánh dấu hoàn tất thủ công từ lộ trình phiên bản '.$dispatch->version.'.',
                ]);
            }
        });

        return redirect()->route('shipper.manage-assignments.history', [
            'date' => $dispatch->schedule_date->toDateString(),
            'history_id' => $dispatch->id,
        ])->with('success', 'Đã đánh dấu hoàn tất '.$orders->count().' đơn còn lại trong lộ trình.');
    }

    /**
     * Review the latest published dispatch plan and print its delivery notes.
     */
    public function printReviewAssignments(Request $request)
    {
        $this->authorizeManagerShipper();

        $selectedDate = $request->filled('date')
            ? Carbon::parse($request->input('date'))->toDateString()
            : Carbon::today()->toDateString();

        $quickDates = collect(range(0, 6))->map(function (int $offset) {
            $date = Carbon::today()->subDays($offset)->toDateString();
            $dispatch = $this->latestDispatchForDate($date);

            return [
                'date' => $date,
                'label' => Carbon::parse($date)->format('d/m'),
                'count' => $dispatch ? count($this->dispatchOrderIds($dispatch)) : 0,
            ];
        });

        $dispatch = $this->latestDispatchForDate($selectedDate);
        $orderIds = $dispatch ? $this->dispatchOrderIds($dispatch) : [];
        $routeMeta = $dispatch ? $this->dispatchOrderMeta($dispatch) : [];
        $ordersById = Order::query()
            ->with(['customer', 'shipper:id,name,phone', 'user:id,name', 'warehouse:id,name', 'items.product', 'items.variant.product'])
            ->whereIn('id', $orderIds)
            ->get()
            ->keyBy('id');
        $orders = collect($orderIds)->map(fn (int $id) => $ordersById->get($id))->filter()->values();
        $printHistories = OrderHistory::query()
            ->with('user:id,name')
            ->whereIn('order_id', $orderIds)
            ->where('action', 'delivery_note_printed')
            ->orderByDesc('id')
            ->get()
            ->unique('order_id')
            ->keyBy('order_id');

        return view('shipper.manage-assignments-print-review', compact(
            'selectedDate', 'quickDates', 'dispatch', 'orders', 'routeMeta', 'printHistories'
        ));
    }

    public function printAssignmentDocuments(Request $request)
    {
        $this->authorizeManagerShipper();

        $validated = $request->validate([
            'date' => ['required', 'date'],
            'order_ids' => ['required', 'array', 'min:1'],
            'order_ids.*' => ['integer', 'distinct', 'exists:orders,id'],
        ], [
            'order_ids.required' => 'Vui lòng chọn ít nhất một phiếu để in.',
            'order_ids.min' => 'Vui lòng chọn ít nhất một phiếu để in.',
        ]);

        $selectedDate = Carbon::parse($validated['date'])->toDateString();
        $dispatch = $this->latestDispatchForDate($selectedDate);
        abort_unless($dispatch, 404, 'Ngày này chưa có lộ trình đã phát hành.');

        $publishedIds = $this->dispatchOrderIds($dispatch);
        $requestedIds = collect($validated['order_ids'])->map(fn ($id) => (int) $id)->values();
        abort_if($requestedIds->diff($publishedIds)->isNotEmpty(), 422, 'Có phiếu không thuộc lộ trình đã phát hành của ngày đã chọn.');

        $ordersById = Order::query()
            ->with(['customer', 'shipper:id,name,phone', 'user:id,name', 'warehouse:id,name,short_name', 'items.product', 'items.variant.product'])
            ->whereIn('id', $requestedIds)
            ->get()
            ->keyBy('id');
        $orders = $requestedIds->map(fn (int $id) => $ordersById->get($id))->filter()->values();
        abort_if($orders->count() !== $requestedIds->count(), 404, 'Không tìm thấy đầy đủ phiếu cần in.');

        $oldDebtCollections = DB::transaction(function () use ($orders) {
            $collections = app(\App\Services\OrderOldDebtCollection::class)->captureForPrint($orders);
            foreach ($orders as $order) {
                OrderHistory::create([
                    'order_id' => $order->id,
                    'action' => 'delivery_note_printed',
                    'user_id' => Auth::id(),
                    'role' => 'manager_shipper',
                    'status_before' => $order->status,
                    'status_after' => $order->status,
                    'note' => 'Đã in phiếu giao hàng từ trang Review & In ấn.',
                ]);
            }

            return $collections;
        });

        return view('shipper.assignment-documents-print', [
            'oldDebtCollections' => $oldDebtCollections,
            'orders' => $orders,
            'selectedDate' => $selectedDate,
        ]);
    }

    private function dispatchOrderIds(ShipperDispatchHistory $dispatch): array
    {
        return collect($dispatch->route_plan ?? [])
            ->flatMap(fn ($shipperPlan) => collect($shipperPlan['routes'] ?? [])
                ->flatMap(fn ($route) => $route['orders'] ?? []))
            ->pluck('order_id')
            ->filter(fn ($id) => (int) $id > 0)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    private function dispatchOrderMeta(ShipperDispatchHistory $dispatch): array
    {
        $meta = [];
        foreach ($dispatch->route_plan ?? [] as $shipperPlan) {
            foreach ($shipperPlan['routes'] ?? [] as $routeIndex => $route) {
                foreach ($route['orders'] ?? [] as $orderIndex => $routeOrder) {
                    $orderId = (int) ($routeOrder['order_id'] ?? 0);
                    if ($orderId > 0 && ! isset($meta[$orderId])) {
                        $meta[$orderId] = [
                            'shipper_name' => $shipperPlan['shipper_name'] ?? null,
                            'route_name' => $route['name'] ?? $route['route_name'] ?? 'Chuyến '.($routeIndex + 1),
                            'sequence' => $orderIndex + 1,
                        ];
                    }
                }
            }
        }

        return $meta;
    }

    private function applyDefaultShipperAssignmentsForDate(string $selectedDate): void
    {
        $orders = Order::with(['customer.defaultShipper'])
            ->whereNull('shipper_id')
            ->where(fn ($query) => $this->constrainAssignmentStatuses($query))
            ->whereDate('orders.created_at', $selectedDate)
            ->whereHas('customer', fn ($query) => $query->whereNotNull('default_shipper_id'))
            ->whereDoesntHave('histories', fn ($query) => $query->where('action', 'shipper_unassigned'))
            ->get();

        if ($orders->isEmpty()) {
            return;
        }

        DB::transaction(function () use ($orders): void {
            foreach ($orders as $order) {
                $defaultShipperId = $order->customer?->default_shipper_id;
                if (! $defaultShipperId) {
                    continue;
                }

                $order->update(['shipper_id' => $defaultShipperId]);

                OrderHistory::create([
                    'order_id' => $order->id,
                    'action' => 'shipper_auto_assigned',
                    'user_id' => Auth::id(),
                    'role' => 'manager_shipper',
                    'status_before' => $order->status,
                    'status_after' => $order->status,
                    'note' => 'Tự động gán shipper cố định của khách hàng'
                        .($order->customer?->defaultShipper?->name ? ': '.$order->customer->defaultShipper->name : ''),
                ]);
            }
        });
    }

    private function resolveShipperScheduleStatuses(
        string $selectedDate,
        $assignedOrders,
        array &$confirmedAtByShipperId,
        array &$changesByShipperId = []
    ): array {
        $statusByShipperId = [];

        foreach ($assignedOrders as $shipperId => $orders) {
            $allOrdersCompleted = $orders->isNotEmpty() && $orders->every(
                fn (Order $order) => in_array($order->status, [
                    Order::STATUS_DELIVERED,
                    Order::STATUS_COMPLETED,
                    Order::STATUS_RETURNED_COMPLETED,
                ], true) || $order->histories?->contains(
                    fn (OrderHistory $history) => in_array($history->action, $this->customerDeliveryCompletionActions(), true)
                )
            );
            if ($allOrdersCompleted) {
                $statusByShipperId[(int) $shipperId] = 'completed';

                continue;
            }

            // The published confirmation snapshot contains only stops that
            // still need delivery. Keep completed stops visible in the route,
            // but do not make them look like a newly changed assignment.
            $confirmableOrders = $orders->reject(
                fn (Order $order) => in_array($order->status, [
                    Order::STATUS_DELIVERED,
                    Order::STATUS_COMPLETED,
                    Order::STATUS_RETURNED_COMPLETED,
                ], true) || $order->histories?->contains(
                    fn (OrderHistory $history) => in_array($history->action, $this->customerDeliveryCompletionActions(), true)
                )
            )->values();
            $completedOrderIds = $orders->diff($confirmableOrders)
                ->pluck('id')->map(fn ($id) => (int) $id)->all();
            $snapshot = $this->buildDeliveryScheduleSnapshot($confirmableOrders);
            $snapshotHash = $this->hashDeliveryScheduleSnapshot($snapshot);
            $latestHistory = $this->latestDeliveryScheduleHistoryForShipperOnDate(
                (int) $shipperId,
                $selectedDate,
                $orders->pluck('id')->map(fn ($id) => (int) $id)->all()
            );
            $status = $this->deliveryScheduleStatus($latestHistory, $snapshotHash, $snapshot, $completedOrderIds);
            $statusByShipperId[(int) $shipperId] = $status;
            if ($status === 'changed') {
                $changesByShipperId[(int) $shipperId] = $this->deliveryScheduleChangeSummary(
                    $latestHistory,
                    $snapshot,
                    $orders,
                    $completedOrderIds
                );
            }
            if ($status === 'confirmed') {
                $confirmedAtByShipperId[(int) $shipperId] = $latestHistory?->created_at?->format('d/m/Y H:i');
            }
        }

        return $statusByShipperId;
    }

    private function deliveryScheduleChangeSummary(
        ?OrderHistory $history,
        array $currentSnapshot,
        $orders,
        array $ignoredOrderIds = []
    ): string {
        $saved = json_decode((string) $history?->schedule_snapshot, true);
        if (! is_array($saved)) {
            return 'Chưa có dữ liệu lộ trình cũ để đối chiếu.';
        }

        $old = collect($this->normalizeDeliveryScheduleSnapshot($saved, $ignoredOrderIds))->keyBy('order_id');
        $new = collect($this->normalizeDeliveryScheduleSnapshot($currentSnapshot, $ignoredOrderIds))->keyBy('order_id');
        $codes = collect($orders)->keyBy(fn (Order $order) => (int) $order->id)
            ->map(fn (Order $order) => (string) ($order->code ?: '#'.$order->id));
        $label = fn (int $id): string => (string) ($codes->get($id) ?: '#'.$id);
        $parts = [];
        $added = $new->keys()->diff($old->keys())->map(fn ($id) => $label((int) $id))->values();
        $removed = $old->keys()->diff($new->keys())->map(fn ($id) => $label((int) $id))->values();
        $updated = $new->keys()->intersect($old->keys())->filter(
            fn ($id) => $new->get($id) !== $old->get($id)
        )->map(fn ($id) => $label((int) $id))->values();

        if ($added->isNotEmpty()) {
            $parts[] = 'Thêm: '.$added->implode(', ');
        }
        if ($removed->isNotEmpty()) {
            $parts[] = 'Gỡ: '.$removed->implode(', ');
        }
        if ($updated->isNotEmpty()) {
            $parts[] = 'Đổi ngày/giờ: '.$updated->implode(', ');
        }

        return $parts !== [] ? implode(' · ', $parts) : 'Cách chia lộ trình hoặc thông tin chuyến đã thay đổi.';
    }

    private function buildDeliveryScheduleSnapshot($orders): array
    {
        return $orders->map(function ($order) {
            return [
                'order_id' => (int) $order->id,
                'delivery_date' => optional($order->delivery_date)->toDateString(),
                'delivery_time' => $order->delivery_time,
            ];
        })->sortBy('order_id')->values()->all();
    }

    private function hashDeliveryScheduleSnapshot(array $snapshot): string
    {
        return hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function latestDeliveryScheduleHistoryForShipperOnDate(
        int $shipperId,
        string $selectedDate,
        array $visibleOrderIds = []
    ): ?OrderHistory {
        $plannedOrderIds = $this->archivedPlannedOrderIdsForShipperOnDate($shipperId, $selectedDate);
        $orderIds = collect($plannedOrderIds)
            ->merge($visibleOrderIds)
            ->filter(fn ($id) => (int) $id > 0)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        if ($orderIds === []) {
            $orderIds = Order::query()
                ->where('shipper_id', $shipperId)
                ->whereDate('created_at', $selectedDate)
                ->whereHas('histories', fn ($history) => $history->whereIn('action', [
                    'schedule_created',
                    'schedule_confirmed',
                    'schedule_rejected',
                ]))
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }

        if ($orderIds === []) {
            return null;
        }

        return OrderHistory::query()
            ->whereIn('order_id', $orderIds)
            ->whereIn('order_histories.action', ['schedule_created', 'schedule_confirmed', 'schedule_rejected', 'schedule_revoked'])
            ->orderByDesc('order_histories.created_at')
            ->orderByDesc('order_histories.id')
            ->first();
    }

    private function deliveryScheduleOrdersForShipper(int $shipperId, string $selectedDate)
    {
        $plannedExceptionOrderIds = $this->archivedPlannedOrderIdsForShipperOnDate($shipperId, $selectedDate);

        return Order::with([
            'customer',
            'user:id,name',
            'items.variant',
            'histories' => fn ($historyQuery) => $historyQuery
                ->whereIn('action', $this->customerDeliveryCompletionActions())
                ->latest('id'),
        ])
            ->where('shipper_id', $shipperId)
            ->where(fn ($query) => $this->constrainAssignmentStatuses($query))
            ->where(function ($dateQuery) use ($selectedDate, $plannedExceptionOrderIds): void {
                $dateQuery->forWorkflowDate($selectedDate);
                if ($plannedExceptionOrderIds !== []) {
                    $dateQuery->orWhere(function ($exceptionQuery) use ($plannedExceptionOrderIds): void {
                        $exceptionQuery->whereIn('id', $plannedExceptionOrderIds);
                    });
                }
            })
            ->orderByRaw('CASE WHEN daily_sequence IS NULL THEN 1 ELSE 0 END')
            ->orderBy('daily_sequence', 'asc')
            ->orderBy('delivery_time', 'asc')
            ->orderBy('created_at', 'asc')
            ->orderBy('id', 'asc');
    }

    private function archivedPlannedOrderIdsForShipperOnDate(int $shipperId, string $selectedDate): array
    {
        $dispatch = $this->latestDispatchForDate($selectedDate);

        if (! $dispatch) {
            return [];
        }

        $shipperPlan = collect($dispatch->route_plan ?? [])
            ->first(fn ($plan) => (int) ($plan['shipper_id'] ?? 0) === $shipperId);

        return collect($shipperPlan['routes'] ?? [])
            ->flatMap(fn ($route) => $route['orders'] ?? [])
            ->pluck('order_id')
            ->filter(fn ($orderId) => (int) $orderId > 0)
            ->map(fn ($orderId) => (int) $orderId)
            ->unique()
            ->values()
            ->all();
    }

    private function latestDispatchForDate(string $selectedDate): ?ShipperDispatchHistory
    {
        return ShipperDispatchHistory::query()
            ->whereDate('schedule_date', $selectedDate)
            ->whereNull('revoked_at')
            ->orderByDesc('version')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Rebuild the manager's published route groups with the current Order models.
     * Older schedules did not store a route group, so their orders are kept in a
     * clearly labelled fallback route instead of disappearing from this screen.
     */
    private function deliveryRoutesForShipper(int $shipperId, string $selectedDate, $orders): array
    {
        $ordersById = $orders->keyBy(fn (Order $order) => (int) $order->id);
        $assignedOrderIds = collect();
        $dispatch = $this->latestDispatchForDate($selectedDate);
        $shipperPlan = collect($dispatch?->route_plan ?? [])
            ->first(fn ($plan) => (int) ($plan['shipper_id'] ?? 0) === $shipperId);

        $routes = collect($shipperPlan['routes'] ?? [])->map(function ($route, $index) use ($ordersById, $assignedOrderIds) {
            $routeOrders = collect($route['orders'] ?? [])
                ->pluck('order_id')
                ->map(fn ($orderId) => (int) $orderId)
                ->filter(fn ($orderId) => $ordersById->has($orderId))
                ->unique()
                ->map(function ($orderId) use ($ordersById, $assignedOrderIds) {
                    $assignedOrderIds->push($orderId);

                    return $ordersById->get($orderId);
                })
                ->values();

            if ($routeOrders->isEmpty()) {
                return null;
            }

            return [
                'key' => 'route-'.((int) $index + 1),
                'name' => filled($route['name'] ?? null) ? trim((string) $route['name']) : 'Lộ trình '.((int) $index + 1),
                'orders' => $routeOrders,
            ];
        })->filter()->values();

        $unplannedOrders = $orders->reject(fn (Order $order) => $assignedOrderIds->contains((int) $order->id))->values();
        if ($unplannedOrders->isNotEmpty()) {
            $routes->push([
                'key' => 'unassigned',
                'name' => $routes->isEmpty() ? 'Lộ trình giao hàng' : 'Đơn chưa phân nhóm',
                'orders' => $unplannedOrders,
            ]);
        }

        $latestActions = OrderHistory::query()
            ->whereIn('order_id', $orders->pluck('id'))
            ->whereIn('action', ['schedule_created', 'schedule_confirmed', 'schedule_rejected', 'schedule_revoked'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get(['order_id', 'action'])
            ->unique('order_id')
            ->pluck('action', 'order_id');

        return $routes->map(function (array $route) use ($latestActions) {
            $actions = $route['orders']->map(function (Order $order) use ($latestActions) {
                $alreadyDelivering = in_array($order->status, array_merge($this->activeDeliveryStatuses(), [Order::STATUS_DELIVERED, Order::STATUS_COMPLETED, Order::STATUS_RETURNED_COMPLETED]), true);
                $completed = $order->histories?->contains(fn ($history) => in_array($history->action, $this->customerDeliveryCompletionActions(), true));
                return ($alreadyDelivering || $completed) ? 'schedule_confirmed' : $latestActions->get($order->id);
            });
            $route['status'] = $actions->isNotEmpty() && $actions->every(fn ($action) => $action === 'schedule_confirmed')
                ? 'confirmed'
                : ($actions->isNotEmpty() && $actions->every(fn ($action) => $action === 'schedule_rejected') ? 'rejected' : 'waiting');
            $route['quantity'] = $route['orders']->sum(fn (Order $order) => $order->items->sum('quantity'));
            $route['total_fee'] = $route['orders']->sum(fn (Order $order) => ($order->charge_shipping_fee ?? true) ? (float) ($order->shipping_fee ?? 0) : 0
            );
            $route['completed_orders'] = $route['orders']->filter(fn (Order $order) => in_array($order->status, [Order::STATUS_DELIVERED, Order::STATUS_COMPLETED, Order::STATUS_RETURNED_COMPLETED], true)
                || $order->histories?->contains(fn ($history) => in_array($history->action, $this->customerDeliveryCompletionActions(), true))
            )->count();
            $route['completion_status'] = $route['completed_orders'] === $route['orders']->count()
                ? 'completed'
                : ($route['completed_orders'] > 0 ? 'in_progress' : 'not_started');
            $route['actionable_orders'] = $route['orders']->filter(fn (Order $order) => $this->isAssignmentEligible($order))->values();

            return $route;
        })->all();
    }

    private function deliveryScheduleStatus(
        ?OrderHistory $latestHistory,
        string $currentSnapshotHash,
        array $currentSnapshot = [],
        array $ignoredOrderIds = []
    ): string {
        if (! $latestHistory) {
            return 'none';
        }

        if ($latestHistory->action === 'schedule_revoked') {
            return 'none';
        }

        if ($latestHistory->action === 'schedule_confirmed' && $latestHistory->schedule_snapshot_hash === $currentSnapshotHash) {
            return 'confirmed';
        }

        if ($latestHistory->action === 'schedule_created' && $latestHistory->schedule_snapshot_hash === $currentSnapshotHash) {
            return 'waiting';
        }

        // Older snapshots contained updated_at, so completing packing changed
        // their hash even though the approved route itself was unchanged.
        $savedSnapshot = json_decode((string) $latestHistory->schedule_snapshot, true);
        $sameRoute = is_array($savedSnapshot) && $currentSnapshot !== []
            && $this->normalizeDeliveryScheduleSnapshot($savedSnapshot, $ignoredOrderIds)
                === $this->normalizeDeliveryScheduleSnapshot($currentSnapshot, $ignoredOrderIds);
        if ($latestHistory->action === 'schedule_confirmed' && $sameRoute) {
            return 'confirmed';
        }

        if ($latestHistory->action === 'schedule_rejected' && $sameRoute) {
            return 'rejected';
        }

        if ($latestHistory->action === 'schedule_created' && $sameRoute) {
            return 'waiting';
        }

        if ($latestHistory->action === 'schedule_rejected' && $latestHistory->schedule_snapshot_hash === $currentSnapshotHash) {
            return 'rejected';
        }

        return 'changed';
    }

    private function normalizeDeliveryScheduleSnapshot(array $snapshot, array $ignoredOrderIds = []): array
    {
        return collect($snapshot)->filter(fn ($order) => is_array($order)
            && (int) ($order['order_id'] ?? 0) > 0
            && ! in_array((int) $order['order_id'], $ignoredOrderIds, true))->map(fn (array $order) => [
                'order_id' => (int) ($order['order_id'] ?? 0),
                'delivery_date' => $order['delivery_date'] ?? null,
                'delivery_time' => $order['delivery_time'] ?? null,
            ])->sortBy('order_id')->values()->all();
    }

    /**
     * Assign order to specific shipper
     */
    public function transferCompletedOrder(Request $request, Order $order)
    {
        $this->authorizeManagerShipper();
        $data = $request->validate([
            'shipper_id' => ['required', 'integer', 'exists:users,id'],
            'date' => ['required', 'date_format:Y-m-d'],
            'trip_code' => ['nullable', 'string', 'max:100'],
        ]);
        $shipper = User::findOrFail($data['shipper_id']);
        abort_unless($shipper->hasRole('shipper') || $shipper->hasRole('manager_shipper'), 422, 'Người nhận phải có vai trò Shipper.');
        DB::transaction(function () use ($order, $shipper, $data): void {
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($order->status, [Order::STATUS_DELIVERED, Order::STATUS_COMPLETED], true), 422, 'Chỉ chuyển lộ trình cho đơn đã giao hoặc hoàn thành.');
            abort_if((int) $order->shipper_id === (int) $shipper->id, 422, 'Hãy chọn Shipper khác.');
            abort_if($order->shipping_fee_transaction_id || DB::table('shipping_expense_order_locks')->where('order_id', $order->id)->exists(), 422, 'Đơn đã có phiếu phí ship đang xử lý, đã chốt phí hoặc thanh toán. Cần xử lý phiếu trước khi chuyển lộ trình.');
            $dispatch = ShipperDispatchHistory::whereDate('schedule_date', $data['date'])
                ->whereNull('revoked_at')->whereNotNull('published_at')->orderByDesc('version')->orderByDesc('id')->lockForUpdate()->first();
            abort_unless($dispatch, 422, 'Ngày này chưa có lộ trình đã gửi.');
            $plans = $dispatch->route_plan;
            $snapshot = null;
            foreach ($plans as &$plan) {
                foreach ($plan['routes'] as &$route) {
                    $route['orders'] = array_values(array_filter($route['orders'] ?? [], function ($item) use ($order, &$snapshot) {
                        if ((int) ($item['order_id'] ?? 0) !== (int) $order->id) return true;
                        $snapshot = $item;
                        return false;
                    }));
                }
                unset($route);
            }
            unset($plan);
            abort_unless($snapshot, 422, 'Đơn không thuộc lộ trình đã gửi của ngày được chọn.');
            $targetFound = false;
            foreach ($plans as &$plan) {
                if ((int) $plan['shipper_id'] !== (int) $shipper->id) continue;
                foreach ($plan['routes'] as &$route) {
                    if (! empty($data['trip_code']) && ($route['code'] ?? '') !== $data['trip_code']) continue;
                    $route['orders'][] = $snapshot;
                    $targetFound = true;
                    break;
                }
                unset($route);
                break;
            }
            unset($plan);
            abort_unless($targetFound, 422, 'Hãy chọn lộ trình đã gửi của Shipper nhận trong ngày này.');
            $previous = $order->shipper?->name ?? '#'.$order->shipper_id;
            $order->update(['shipper_id' => $shipper->id]);
            $newDispatch = $this->archiveDeliverySchedule($data['date'], $plans, 'Chuyển đơn hoàn thành '.$order->code.' từ '.$previous.' sang '.$shipper->name);
            OrderHistory::create([
                'order_id' => $order->id, 'action' => 'completed_order_route_transferred',
                'user_id' => Auth::id(), 'role' => 'manager_shipper',
                'status_before' => $order->status, 'status_after' => $order->status,
                'note' => 'Chuyển lộ trình kế toán từ '.$previous.' sang '.$shipper->name.' · Ngày '.$data['date'].' · Lộ trình #'.$newDispatch->id,
            ]);
        });
        return $this->assignmentMutationResponse($request, 'Đã chuyển đơn hoàn thành sang lộ trình của '.$shipper->name.'.');
    }

    public function assignSelectedOrder(Request $request, Order $order)
    {
        $validated = $request->validate([
            'shipper_id' => ['required', 'integer', 'exists:users,id'],
        ]);

        return $this->assignOrder($request, $order, User::query()->findOrFail((int) $validated['shipper_id']));
    }

    public function assignOrder(Request $request, Order $order, User $shipper)
    {
        $this->authorizeManagerShipper();

        $request->validate([
            'notes' => 'nullable|string|max:500',
            'set_default_shipper' => 'nullable|boolean',
            'date' => 'nullable|date',
        ]);

        $adminActiveReassignment = Auth::user()?->isAdmin() && in_array($order->status, $this->activeDeliveryStatuses(), true);
        abort_if(! $adminActiveReassignment && ! $this->isAssignmentAdjustable($order), 422, 'Đơn đã được shipper nhận/đang giao nên không thể đổi shipper.');
        abort_if(! ($shipper->hasRole('shipper') || $shipper->hasRole('manager_shipper')), 422, 'Người dùng không phải shipper.');

        $previousShipper = $order->shipper;

        DB::transaction(function () use ($request, $order, $shipper, $previousShipper): void {
            $order->update([
                'shipper_id' => $shipper->id,
            ]);

            $customer = $order->customer;
            if ($customer && (! $customer->default_shipper_id || $request->boolean('set_default_shipper'))) {
                $customer->update(['default_shipper_id' => $shipper->id]);
            }

            OrderHistory::create([
                'order_id' => $order->id,
                'action' => $previousShipper ? 'shipper_reassigned' : 'shipper_assigned',
                'user_id' => Auth::id(),
                'role' => 'manager_shipper',
                'status_before' => $order->status,
                'status_after' => $order->status,
                'note' => 'Quản lý '.($previousShipper ? 'chuyển' : 'gán trước').' đơn cho '.$shipper->name
                    .($customer && (int) $customer->default_shipper_id === (int) $shipper->id ? ' và đặt làm shipper cố định của khách' : '')
                    .($request->filled('notes') ? ' - '.$request->notes : ''),
            ]);
        });

        return $this->assignmentMutationResponse($request, 'Đã gán đơn #'.$order->code.' cho '.$shipper->name.' thành công!');
    }

    /**
     * Change the customer's fixed shipper and optionally move pending orders.
     */
    public function updateCustomerDefaultShipper(Request $request, Customer $customer)
    {
        $this->authorizeManagerShipper();

        $validated = $request->validate([
            'shipper_id' => ['required', 'integer', 'exists:users,id'],
            'transfer_pending_orders' => ['nullable', 'boolean'],
            'date' => ['nullable', 'date'],
        ]);

        $shipper = User::query()->findOrFail((int) $validated['shipper_id']);
        abort_if(! ($shipper->hasRole('shipper') || $shipper->hasRole('manager_shipper')), 422, 'Người dùng không phải shipper.');

        $previousShipperId = $customer->default_shipper_id ? (int) $customer->default_shipper_id : null;
        $transferredOrders = collect();

        DB::transaction(function () use ($request, $customer, $shipper, $previousShipperId, &$transferredOrders): void {
            $customer->update(['default_shipper_id' => $shipper->id]);

            if (! $request->boolean('transfer_pending_orders') || ! $previousShipperId || $previousShipperId === (int) $shipper->id) {
                return;
            }

            $transferredOrders = Order::query()
                ->where('customer_id', $customer->id)
                ->where('shipper_id', $previousShipperId)
                ->where(fn ($query) => $this->constrainAssignmentStatuses($query))
                ->whereNotIn('status', $this->activeDeliveryStatuses())
                ->lockForUpdate()
                ->get();

            foreach ($transferredOrders as $order) {
                $order->update(['shipper_id' => $shipper->id]);

                OrderHistory::create([
                    'order_id' => $order->id,
                    'action' => 'shipper_reassigned',
                    'user_id' => Auth::id(),
                    'role' => 'manager_shipper',
                    'status_before' => $order->status,
                    'status_after' => $order->status,
                    'note' => 'Chuyển đơn theo thay đổi shipper cố định của khách sang '.$shipper->name,
                ]);
            }
        });

        $message = 'Đã đổi shipper cố định của khách '.$customer->name.' sang '.$shipper->name.'.';
        if ($transferredOrders->isNotEmpty()) {
            $message .= ' Đã chuyển '.$transferredOrders->count().' đơn đang chờ sang shipper mới.';
        }

        return $this->assignmentMutationResponse($request, $message);
    }

    /**
     * Move all pre-assigned orders from one shipper to another.
     */
    public function bulkTransferAssignments(Request $request)
    {
        $this->authorizeManagerShipper();

        $validated = $request->validate([
            'from_shipper_id' => ['required', 'exists:users,id'],
            'to_shipper_id' => ['required', 'different:from_shipper_id', 'exists:users,id'],
            'notes' => ['nullable', 'string', 'max:500'],
            'date' => ['nullable', 'date'],
        ]);

        $fromShipper = User::query()->findOrFail((int) $validated['from_shipper_id']);
        $toShipper = User::query()->findOrFail((int) $validated['to_shipper_id']);

        abort_if(! ($fromShipper->hasRole('shipper') || $fromShipper->hasRole('manager_shipper')), 422, 'Người chuyển không phải shipper.');
        abort_if(! ($toShipper->hasRole('shipper') || $toShipper->hasRole('manager_shipper')), 422, 'Người nhận không phải shipper.');

        $date = $this->assignmentOrderingDate($request);

        $ordersQuery = Order::query()
            ->where('shipper_id', $fromShipper->id)
            ->where(fn ($query) => $this->constrainAssignmentStatuses($query))
            ->whereNotIn('status', $this->activeDeliveryStatuses())
            ->whereDate('orders.created_at', $date);

        $orders = DB::transaction(function () use ($ordersQuery, $fromShipper, $toShipper, $validated) {
            $orders = $ordersQuery->lockForUpdate()->get();

            foreach ($orders as $order) {
                $order->update([
                    'shipper_id' => $toShipper->id,
                ]);

                OrderHistory::create([
                    'order_id' => $order->id,
                    'action' => 'shipper_reassigned',
                    'user_id' => Auth::id(),
                    'role' => 'manager_shipper',
                    'status_before' => $order->status,
                    'status_after' => $order->status,
                    'note' => 'Chuyển đơn từ '.$fromShipper->name.' sang '.$toShipper->name.(! empty($validated['notes']) ? ' - '.$validated['notes'] : ''),
                ]);
            }

            return $orders;
        });

        if ($orders->isEmpty()) {
            return $this->assignmentMutationResponse($request, 'Không có đơn nào phù hợp để chuyển.');
        }

        return $this->assignmentMutationResponse($request, 'Đã chuyển '.$orders->count().' đơn từ '.$fromShipper->name.' sang '.$toShipper->name.'.');
    }

    /**
     * Gỡ ra: Loại đơn hàng khỏi danh sách gán shipper
     */
    public function unassignOrder(Request $request, Order $order)
    {
        $this->authorizeManagerShipper();

        abort_if(! $this->isAssignmentAdjustable($order), 422, 'Đơn đã được shipper nhận/đang giao nên không thể gỡ khỏi lộ trình.');
        abort_if(! $order->shipper_id, 422, 'Đơn chưa được gán cho shipper nào.');

        $previousShipper = $order->shipper;
        $order->update([
            'shipper_id' => null,
        ]);

        OrderHistory::create([
            'order_id' => $order->id,
            'action' => 'shipper_unassigned',
            'user_id' => Auth::id(),
            'role' => 'manager_shipper',
            'status_before' => $order->status,
            'status_after' => $order->status,
            'note' => 'Quản lý gỡ ra đơn từ shipper '.($previousShipper?->name ?? 'N/A'),
        ]);

        return $this->assignmentMutationResponse($request, 'Đã gỡ ra đơn #'.$order->code.' khỏi danh sách '.($previousShipper?->name ?? '').' thành công!');
    }

    /**
     * Tạo lịch trình giao hàng - Hoàn thành & Gửi xác nhận
     */
    public function reviewDeliverySchedule(Request $request)
    {
        $this->authorizeManagerShipper();
        abort_if($request->integer('warehouse_id') > 0, 422, 'Chọn Tất cả kho trước khi gửi lộ trình.');

        $validated = $request->validate([
            'date' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:500'],
            'route_plan' => ['required', 'string'],
        ]);

        $selectedDate = Carbon::parse($validated['date'])->toDateString();
        $routePlan = $this->decodeRoutePlan($validated['route_plan']);
        abort_if(empty($routePlan), 422, 'Vui lòng tạo ít nhất một chuyến trước khi xem lại.');

        return view('shipper.manage-assignments-review', [
            'selectedDate' => $selectedDate,
            'notes' => $validated['notes'] ?? '',
            'routePlan' => $routePlan,
            'routePlanJson' => json_encode($routePlan, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'canSendSchedule' => $this->routePlanHasChanges($selectedDate, $routePlan),
        ]);
    }

    private function routePlanHasChanges(string $selectedDate, array $routePlan): bool
    {
        $latestPlan = $this->latestDispatchForDate($selectedDate)?->route_plan;

        return ! is_array($latestPlan)
            || $this->canonicalRoutePlan($latestPlan) !== $this->canonicalRoutePlan($routePlan);
    }

    public function createDeliverySchedule(Request $request)
    {
        $this->authorizeManagerShipper();
        abort_if($request->integer('warehouse_id') > 0, 422, 'Chọn Tất cả kho trước khi gửi lộ trình.');

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:500'],
            'date' => ['nullable', 'date'],
            'route_plan' => ['nullable', 'string'],
            'shipper_id' => ['nullable', 'integer', 'exists:users,id'],
        ]);

        $date = $this->assignmentOrderingDate($request);
        $routePlan = $this->decodeRoutePlan($validated['route_plan'] ?? null);
        $requestedShipperId = isset($validated['shipper_id']) ? (int) $validated['shipper_id'] : null;
        if (! $this->routePlanHasChangesForShipper($date, $routePlan, $requestedShipperId)) {
            return $this->assignmentMutationResponse($request, 'Lộ trình hiện tại đã được gửi, không có thay đổi mới.');
        }

        // A published route remains the historical record after some stops are
        // delivered. Keep those stops in the archived plan, but never include
        // them in a replacement notification or fee update.
        $publishRoutePlan = $this->routePlanWithoutCompletedOrders($routePlan, $date);
        if ($requestedShipperId !== null) {
            $publishRoutePlan = collect($publishRoutePlan)
                ->filter(fn ($plan) => (int) ($plan['shipper_id'] ?? 0) === $requestedShipperId)
                ->values()
                ->all();
        }
        try {
            $this->applyRoutePlanFees($publishRoutePlan, $date);
        } catch (HttpExceptionInterface $exception) {
            if ($exception->getStatusCode() !== 422) {
                throw $exception;
            }

            $message = $exception->getMessage() ?: 'Lộ trình không còn hợp lệ. Vui lòng kiểm tra lại.';
            if ($request->expectsJson()) {
                return response()->json(['message' => $message], 422);
            }

            return redirect()
                ->route('shipper.manage-assignments', ['date' => $date])
                ->with('error', $message);
        }

        // The reviewed route plan is the source of truth. Re-querying every
        // order by created_at here used to silently drop restored late orders.
        $changedShipperIds = $this->changedShipperIdsForRoutePlan($date, $routePlan);
        $shipperIds = collect($publishRoutePlan)
            ->filter(fn ($shipperPlan) => collect($shipperPlan['routes'] ?? [])
                ->flatMap(fn ($route) => $route['orders'] ?? [])
                ->isNotEmpty())
            ->pluck('shipper_id')
            ->filter(fn ($shipperId) => (int) $shipperId > 0)
            ->map(fn ($shipperId) => (int) $shipperId)
            ->unique()
            ->filter(fn ($shipperId) => $requestedShipperId !== null
                ? (int) $shipperId === $requestedShipperId
                : in_array((int) $shipperId, $changedShipperIds, true))
            ->values()
            ->toArray();

        if (empty($shipperIds)) {
            return $this->assignmentMutationResponse($request, 'Không có shipper nào được gán đơn trong ngày để tạo lịch trình giao hàng.');
        }

        $totalOrdersCount = 0;
        $processedShippers = [];
        foreach ($shipperIds as $shipperId) {
            $shipper = User::query()->findOrFail($shipperId);
            $ordersCount = collect($publishRoutePlan)
                ->first(fn ($shipperPlan) => (int) ($shipperPlan['shipper_id'] ?? 0) === (int) $shipperId);
            $ordersCount = collect($ordersCount['routes'] ?? [])->sum(
                fn ($route) => count($route['orders'] ?? [])
            );
            if (app(ShipperAssignmentService::class)->publishDailySchedule(
                (int) $shipperId,
                $date,
                (int) Auth::id(),
                Auth::user()?->hasRole(['account', 'accountant', 'accounting']) ? 'accounting' : 'manager_shipper',
                $validated['notes'] ?? null,
                $publishRoutePlan,
            )) {
                $totalOrdersCount += $ordersCount;
                $processedShippers[] = $shipper->name.' ('.$ordersCount.' đơn)';
            }
        }

        if (empty($processedShippers)) {
            $message = 'Lộ trình hiện tại đã được gửi, không có thay đổi mới.';

            return $request->expectsJson() ? response()->json(['message' => $message]) : back()->with('info', $message);
        }

        $shipperList = implode(', ', $processedShippers);
        $archivedRoutePlan = $this->routePlanForPartialDispatch($date, $routePlan, $requestedShipperId);
        $this->archiveDeliverySchedule($date, $archivedRoutePlan, $validated['notes'] ?? null);
        $message = 'Đã gửi lịch trình giao hàng cho '.count($processedShippers).' shipper ('.$totalOrdersCount.' đơn): '.$shipperList.'. Các shipper sẽ nhận được thông báo xác nhận.';

        return $this->assignmentMutationResponse($request, $message);
    }

    public function resumeOverdueDelivery(Request $request, Order $order)
    {
        $this->authorizeManagerShipper();

        try {
            $restoredStatus = app(ShipperAssignmentService::class)->resumeOverdueOrder(
                $order->id,
                (int) Auth::id(),
                'manager_shipper'
            );
        } catch (\RuntimeException $exception) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $exception->getMessage()], 422);
            }

            return back()->with('error', $exception->getMessage());
        }

        return $this->assignmentMutationResponse(
            $request,
            'Đã cho phép đơn #'.($order->code ?: $order->id).' tiếp tục giao từ công đoạn '.$restoredStatus.'.'
        );
    }

    public function resumeSelectedOverdueDeliveries(Request $request, ShipperAssignmentService $shipperAssignments)
    {
        $this->authorizeManagerShipper();
        abort_unless($request->user()->hasRole(['manager_shipper', 'admin']), 403);
        $filters = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'warehouse_id' => ['nullable', 'integer', 'min:0'],
            'order_ids' => ['required', 'array', 'list', 'min:1'],
            'order_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);
        $warehouseId = (int) ($filters['warehouse_id'] ?? 0);
        $actor = $request->user();

        $resumedIds = DB::transaction(function () use ($filters, $warehouseId, $actor, $shipperAssignments) {
            $orders = $this->assignmentOrdersForDate($filters['date'], $warehouseId, onlyOverdue: true)
                ->whereKey($filters['order_ids'])
                ->reorder('orders.id')->lockForUpdate()->get();
            $resumedIds = [];
            foreach ($orders as $order) {
                if ($warehouseId > 0 && (int) $this->resolveAssignmentOriginWarehouse($order)?->id !== $warehouseId) {
                    continue;
                }
                try {
                    $shipperAssignments->resumeOverdueOrder($order->id, $actor->id, $actor->isAdmin() ? 'admin' : 'manager_shipper');
                    $resumedIds[] = $order->id;
                } catch (\Illuminate\Database\QueryException $failure) {
                    throw $failure;
                } catch (\RuntimeException) {
                    // Older orders may lack a restorable delivery stage.
                }
            }

            return $resumedIds;
        }, 3);

        $resumed = count($resumedIds);
        $skipped = count($filters['order_ids']) - $resumed;
        $message = "Đã cho phép {$resumed} đơn tiếp tục giao.";
        if ($skipped > 0) {
            $message .= " Có {$skipped} đơn chưa xử lý được trong bộ lọc này.";
        }

        return response()->json([
            'message' => $message,
            'resumed_ids' => $resumedIds,
            'skipped_count' => $skipped,
        ]);
    }

    private function routePlanHasChangesForShipper(string $date, array $routePlan, ?int $shipperId): bool
    {
        if ($shipperId === null) {
            return $this->routePlanHasChanges($date, $routePlan);
        }

        $current = collect($routePlan)->first(
            fn ($plan) => (int) ($plan['shipper_id'] ?? 0) === $shipperId
        );
        $previous = collect($this->latestDispatchForDate($date)?->route_plan ?? [])->first(
            fn ($plan) => (int) ($plan['shipper_id'] ?? 0) === $shipperId
        );

        return is_array($current)
            && (! is_array($previous)
                || $this->canonicalShipperRoutePlan($current) !== $this->canonicalShipperRoutePlan($previous));
    }

    private function routePlanForPartialDispatch(string $date, array $routePlan, ?int $shipperId): array
    {
        if ($shipperId === null) {
            return $routePlan;
        }

        $selectedPlan = collect($routePlan)->first(
            fn ($plan) => (int) ($plan['shipper_id'] ?? 0) === $shipperId
        );
        $publishedPlans = collect($this->latestDispatchForDate($date)?->route_plan ?? [])
            ->reject(fn ($plan) => (int) ($plan['shipper_id'] ?? 0) === $shipperId);

        return $publishedPlans
            ->when(is_array($selectedPlan), fn ($plans) => $plans->push($selectedPlan))
            ->values()
            ->all();
    }

    private function routePlanWithoutCompletedOrders(array $routePlan, string $date): array
    {
        $orderIds = collect($routePlan)->flatMap(fn ($plan) => collect($plan['routes'] ?? [])
            ->flatMap(fn ($route) => collect($route['orders'] ?? [])->pluck('order_id')))
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        $previouslyPublishedIds = collect($this->latestDispatchForDate($date)?->route_plan ?? [])
            ->flatMap(fn ($plan) => collect($plan['routes'] ?? [])
                ->flatMap(fn ($route) => collect($route['orders'] ?? [])->pluck('order_id')))
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->all();

        $completedIds = Order::query()
            ->whereIn('id', $orderIds->intersect($previouslyPublishedIds)->all())
            ->where(function ($query): void {
                $query->whereIn('status', [
                    Order::STATUS_DELIVERED,
                    Order::STATUS_COMPLETED,
                    Order::STATUS_RETURNED_COMPLETED,
                ])->orWhereHas('histories', fn ($history) => $history
                    ->whereIn('action', $this->customerDeliveryCompletionActions()));
            })
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return collect($routePlan)->map(function (array $plan) use ($completedIds): array {
            $plan['routes'] = collect($plan['routes'] ?? [])->map(function (array $route) use ($completedIds): array {
                $route['orders'] = collect($route['orders'] ?? [])
                    ->reject(fn ($order) => in_array((int) ($order['order_id'] ?? 0), $completedIds, true))
                    ->values()
                    ->all();

                return $route;
            })->filter(fn ($route) => ! empty($route['orders']))->values()->all();

            return $plan;
        })->values()->all();
    }

    private function changedShipperIdsForRoutePlan(string $date, array $routePlan): array
    {
        $previousPlan = collect($this->latestDispatchForDate($date)?->route_plan ?? [])
            ->keyBy(fn ($plan) => (int) ($plan['shipper_id'] ?? 0));

        return collect($routePlan)
            ->filter(function ($plan) use ($previousPlan): bool {
                $shipperId = (int) ($plan['shipper_id'] ?? 0);
                if ($shipperId <= 0) {
                    return false;
                }
                $previous = $previousPlan->get($shipperId);

                return $previous === null
                    || $this->canonicalShipperRoutePlan($previous) !== $this->canonicalShipperRoutePlan($plan);
            })
            ->pluck('shipper_id')
            ->map(fn ($shipperId) => (int) $shipperId)
            ->values()
            ->all();
    }

    private function canonicalShipperRoutePlan(array $plan): string
    {
        unset($plan['shipper_name']);

        $plan['routes'] = collect($plan['routes'] ?? [])->map(function (array $route): array {
            $route['orders'] = collect($route['orders'] ?? [])->map(function (array $order): array {
                // The display sequence is operational UI state, not a route
                // confirmation change. Keep all other editable trip fields.
                unset($order['sequence'], $order['daily_sequence']);

                return $order;
            })->sortBy(fn (array $order) => (int) ($order['order_id'] ?? 0))->values()->all();

            return $route;
        })->values()->all();

        return json_encode($plan, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function canonicalRoutePlan(array $routePlan): string
    {
        return collect($routePlan)
            ->map(fn (array $plan) => [
                'shipper_id' => (int) ($plan['shipper_id'] ?? 0),
                'plan' => $this->canonicalShipperRoutePlan($plan),
            ])
            ->sortBy('shipper_id')
            ->values()
            ->toJson(JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function archiveDeliverySchedule(string $date, array $routePlan, ?string $notes): ShipperDispatchHistory
    {
        $plans = collect($routePlan);
        $routes = $plans->flatMap(fn ($shipperPlan) => $shipperPlan['routes'] ?? []);
        $orders = $routes->flatMap(fn ($route) => $route['orders'] ?? []);

        return DB::transaction(function () use ($date, $routePlan, $notes, $plans, $routes, $orders): ShipperDispatchHistory {
            $latest = ShipperDispatchHistory::query()
                ->whereDate('schedule_date', $date)
                ->orderByDesc('version')
                ->lockForUpdate()
                ->first();

            return ShipperDispatchHistory::create([
                'schedule_date' => $date,
                'version' => ((int) ($latest?->version ?? 0)) + 1,
                'route_plan' => $routePlan,
                'notes' => filled($notes) ? trim($notes) : null,
                'shippers_count' => $plans->filter(fn ($plan) => ! empty($plan['routes']))->count(),
                'trips_count' => $routes->count(),
                'orders_count' => $orders->count(),
                'total_fee' => $orders->sum(fn ($order) => (float) ($order['final_fee'] ?? 0)),
                'created_by' => Auth::id(),
                'published_at' => now(),
            ]);
        });
    }

    private function decodeRoutePlan(?string $routePlanJson): array
    {
        if (! filled($routePlanJson)) {
            return [];
        }

        $decoded = json_decode($routePlanJson, true);
        abort_if(json_last_error() !== JSON_ERROR_NONE || ! is_array($decoded), 422, 'Dữ liệu lộ trình không hợp lệ.');

        return $decoded;
    }

    private function applyRoutePlanFees(array $routePlan, string $date): void
    {
        if (empty($routePlan)) {
            return;
        }

        $plannedOrders = collect($routePlan)
            ->flatMap(function ($shipperPlan) {
                $shipperId = (int) ($shipperPlan['shipper_id'] ?? 0);
                $shipperName = trim((string) ($shipperPlan['shipper_name'] ?? ''));

                return collect($shipperPlan['routes'] ?? [])->flatMap(
                    fn ($route) => collect($route['orders'] ?? [])->map(fn ($order) => array_merge($order, [
                        '_planned_shipper_id' => $shipperId,
                        '_planned_shipper_name' => $shipperName,
                    ]))
                );
            })
            ->filter(fn ($order) => ! empty($order['order_id']))
            ->keyBy(fn ($order) => (int) $order['order_id']);

        if ($plannedOrders->isEmpty()) {
            return;
        }

        $allPlannedOrders = Order::with([
            'items',
            'accountingReconciliation',
            'customer:id,name',
            'shipper:id,name',
            'histories' => fn ($historyQuery) => $historyQuery
                ->whereIn('action', $this->customerDeliveryCompletionActions()),
        ])
            ->whereIn('id', $plannedOrders->keys()->all())
            ->get()
            ->keyBy('id');

        $statusEligibleIds = Order::query()
            ->whereIn('id', $plannedOrders->keys()->all())
            ->where(fn ($query) => $this->constrainAssignmentStatuses($query))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $dateEligibleIds = Order::query()
            ->whereIn('id', $plannedOrders->keys()->all())
            ->where(function ($dateQuery) use ($date, $plannedOrders): void {
                $dateQuery->forWorkflowDate($date)
                    ->orWhere(function ($exceptionQuery) use ($plannedOrders): void {
                        $exceptionQuery->where('skip_auto_cancel', true)
                            ->whereIn('id', $plannedOrders->keys()->all());
                    });
            })
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $orders = $allPlannedOrders->filter(function (Order $order) use ($plannedOrders, $statusEligibleIds, $dateEligibleIds): bool {
            $plannedOrder = $plannedOrders->get((int) $order->id, []);
            $plannedShipperId = (int) ($plannedOrder['_planned_shipper_id'] ?? 0);

            return in_array((int) $order->id, $statusEligibleIds, true)
                && in_array((int) $order->id, $dateEligibleIds, true)
                && $plannedShipperId > 0
                && (int) $order->shipper_id === $plannedShipperId;
        });

        if ($orders->count() !== $plannedOrders->count()) {
            abort(422, $this->invalidRouteOrdersMessage(
                $plannedOrders,
                $allPlannedOrders,
                $statusEligibleIds,
                $dateEligibleIds,
                $date
            ));
        }

        $lockedFeeOrders = $orders->filter(function (Order $order) use ($plannedOrders): bool {
            $plannedOrder = $plannedOrders->get((int) $order->id, []);
            $newFee = max(0, (float) ($plannedOrder['final_fee'] ?? $order->shipping_fee ?? 0));
            $oldFee = (float) ($order->shipping_fee ?? 0);

            return abs($oldFee - $newFee) >= 0.01
                && $order->accountingReconciliation?->status === \App\Models\AccountingReconciliation::STATUS_CONFIRMED
                && $order->accounting_sales_import_batch_id === null;
        });
        if ($lockedFeeOrders->isNotEmpty()) {
            $codes = $lockedFeeOrders->map(fn (Order $order) => $order->code ?: '#'.$order->id)->implode(', ');
            abort(422, 'Không thể đổi phí ship của đơn đã được kế toán xác nhận: '.$codes.'. Bạn vẫn có thể gửi nếu giữ nguyên phí của các đơn này.');
        }

        DB::transaction(function () use ($plannedOrders, $orders): void {
            foreach ($plannedOrders as $orderId => $plannedOrder) {
                $order = $orders->get((int) $orderId);
                if (! $order) {
                    continue;
                }

                $newFee = max(0, (float) ($plannedOrder['final_fee'] ?? $order->shipping_fee ?? 0));
                $oldFee = (float) ($order->shipping_fee ?? 0);
                if (abs($oldFee - $newFee) < 0.01) {
                    continue;
                }

                $itemsSubtotal = (float) $order->items->sum(function ($item) {
                    return (float) ($item->total ?? (($item->price ?? 0) * ($item->display_total_value ?? $item->quantity ?? 0)));
                });
                $foamBoxFee = (float) (($order->charge_foam_box_fee ?? false) ? ($order->foam_box_price ?? 0) : 0);
                [$customerTotal, $vatAmount] = $this->customerOrderTotal($order, $itemsSubtotal, $newFee, $foamBoxFee);

                abort_if(DB::table('shipping_expense_order_locks')->where('order_id', $order->id)->exists(), 422, 'Đơn đang được quản lý qua quy trình chi phí ship.');
                $updates = ['shipping_fee' => $newFee];
                if ($order->accounting_sales_import_batch_id === null) {
                    $updates['vat_amount'] = $vatAmount;
                    $updates['total'] = $customerTotal;
                }
                $order->update($updates);
                if ($order->accounting_sales_import_batch_id) {
                    $order->accountingReconciliation?->update(['shipping_fee' => $newFee]);
                }

                OrderHistory::create([
                    'order_id' => $order->id,
                    'action' => 'shipping_fee_updated',
                    'user_id' => Auth::id(),
                    'role' => Auth::user()?->hasRole(['account', 'accountant', 'accounting']) ? 'accounting' : 'manager_shipper',
                    'status_before' => $order->status,
                    'status_after' => $order->status,
                    'note' => 'Cập nhật phí ship theo lộ trình ghép chuyến từ '
                        .number_format($oldFee, 0, ',', '.').' đ thành '
                        .number_format($newFee, 0, ',', '.').' đ',
                ]);

                $this->syncCustomerShippingFeeHistory($order, $oldFee, $newFee, $plannedOrder['note'] ?? null);
            }
        });
    }

    private function invalidRouteOrdersMessage($plannedOrders, $allPlannedOrders, array $statusEligibleIds, array $dateEligibleIds, string $date): string
    {
        $details = $plannedOrders->map(function (array $plannedOrder, int $orderId) use ($allPlannedOrders, $statusEligibleIds, $dateEligibleIds, $date): ?string {
            /** @var Order|null $order */
            $order = $allPlannedOrders->get($orderId);
            $fallbackCode = trim((string) ($plannedOrder['order_code'] ?? $plannedOrder['code'] ?? ''));
            $code = $order?->code ?: ($fallbackCode !== '' ? $fallbackCode : '#'.$orderId);
            $customerName = $order?->customer?->name
                ?: trim((string) ($plannedOrder['customer_name'] ?? ''));
            $label = $customerName !== '' ? $code.' – '.$customerName : $code;

            if (! $order) {
                return $label.' (đơn đã bị xóa hoặc không còn tồn tại)';
            }

            if ($order->histories->isNotEmpty()) {
                return $label.' (đã giao khách, không cần gửi lại lộ trình)';
            }

            if (! in_array($orderId, $statusEligibleIds, true)) {
                return $label.' (trạng thái hiện tại: '.$this->routeOrderStatusLabel((string) $order->status).')';
            }

            if (! in_array($orderId, $dateEligibleIds, true)) {
                return $label.' (không còn thuộc ngày điều phối '.Carbon::parse($date)->format('d/m/Y').')';
            }

            $plannedShipperId = (int) ($plannedOrder['_planned_shipper_id'] ?? 0);
            if ($plannedShipperId <= 0) {
                return $label.' (lộ trình chưa xác định shipper)';
            }

            if ((int) $order->shipper_id !== $plannedShipperId) {
                $currentShipper = $order->shipper?->name ?: 'chưa gán';
                $plannedShipper = trim((string) ($plannedOrder['_planned_shipper_name'] ?? '')) ?: '#'.$plannedShipperId;

                return $label.' (đã đổi shipper từ '.$plannedShipper.' sang '.$currentShipper.')';
            }

            return null;
        })->filter()->values();

        $visibleDetails = $details->take(10)->implode('; ');
        if ($details->count() > 10) {
            $visibleDetails .= '; và '.($details->count() - 10).' đơn khác';
        }

        return 'Đơn không còn hợp lệ trong lộ trình: '.$visibleDetails.'. Vui lòng quay lại trang điều phối và tải lại dữ liệu.';
    }

    private function routeOrderStatusLabel(string $status): string
    {
        return match ($status) {
            Order::STATUS_APPROVED => 'Đã duyệt',
            Order::STATUS_READY_TO_PACK => 'Chờ đóng gói',
            Order::STATUS_PACKING => 'Đang đóng gói',
            Order::STATUS_PACKED => 'Đã đóng gói',
            Order::STATUS_READY_TO_SHIP => 'Chờ ship nhận',
            Order::STATUS_DELIVERING => 'Đang giao',
            Order::STATUS_DELIVERED => 'Đã giao',
            Order::STATUS_COMPLETED => 'Hoàn thành',
            Order::STATUS_CANCELLED => 'Đã hủy',
            default => $status,
        };
    }

    /**
     * Danh sách lịch trình giao hàng cho shipper
     */
    public function deliverySchedules(Request $request)
    {
        $userId = Auth::id();
        $validated = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'q' => ['nullable', 'string', 'max:100'],
            'route_status' => ['nullable', 'in:all,waiting,confirmed,rejected'],
            'completion_status' => ['nullable', 'in:all,not_started,in_progress,completed'],
        ]);
        $selectedDate = $validated['date'] ?? null;
        $routeSearch = trim((string) ($validated['q'] ?? ''));
        $routeStatusFilter = $validated['route_status'] ?? 'all';
        $routeCompletionFilter = $validated['completion_status'] ?? 'all';
        $dates = $selectedDate ? collect([$selectedDate]) : ShipperDispatchHistory::query()
            ->select('schedule_date')->distinct()->pluck('schedule_date')
            ->map(fn ($date) => Carbon::parse($date)->toDateString())
            ->merge(Order::query()->where('shipper_id', $userId)
                ->where(fn ($query) => $this->constrainAssignmentStatuses($query))
                ->selectRaw('DATE(created_at) as route_date')->distinct()->pluck('route_date'))
            ->filter()->unique()->sortDesc()->values();

        // A restored order may match several workflow dates. When browsing
        // all dates, keep published orders on their actual route dates only.
        $publishedDatesByOrder = [];
        if (! $selectedDate) {
            $dispatches = ShipperDispatchHistory::query()->orderByDesc('version')->orderByDesc('id')
                ->get()->unique(fn ($dispatch) => $dispatch->schedule_date->toDateString());
            foreach ($dispatches as $dispatch) {
                $plan = collect($dispatch->route_plan ?? [])->first(fn ($plan) => (int) ($plan['shipper_id'] ?? 0) === $userId);
                foreach (collect($plan['routes'] ?? [])->flatMap(fn ($route) => $route['orders'] ?? []) as $entry) {
                    $publishedDatesByOrder[(int) $entry['order_id']][] = $dispatch->schedule_date->toDateString();
                }
            }
        }

        $orders = collect();
        $deliveryRoutes = [];
        foreach ($dates as $date) {
            $dayOrders = $this->deliveryScheduleOrdersForShipper($userId, $date)->get();
            if (! $selectedDate) {
                $dayOrders = $dayOrders->filter(fn ($order) => ! isset($publishedDatesByOrder[$order->id])
                    || in_array($date, $publishedDatesByOrder[$order->id], true))->values();
            }
            $orders = $orders->merge($dayOrders);
            $shipperPlan = collect($this->latestDispatchForDate($date)?->route_plan ?? [])
                ->first(fn ($plan) => (int) ($plan['shipper_id'] ?? 0) === $userId);
            $routeOrderIds = collect($shipperPlan['routes'] ?? [])
                ->flatMap(fn ($route) => $route['orders'] ?? [])
                ->pluck('order_id')
                ->filter()
                ->map(fn ($orderId) => (int) $orderId)
                ->unique()
                ->values();
            $historicalRouteOrders = $routeOrderIds->isEmpty()
                ? collect()
                : Order::with([
                    'customer',
                    'user:id,name',
                    'items.variant',
                    'histories' => fn ($historyQuery) => $historyQuery
                        ->whereIn('action', $this->customerDeliveryCompletionActions())
                        ->latest('id'),
                ])
                    ->where('shipper_id', $userId)
                    ->whereIn('id', $routeOrderIds)
                    ->get();
            $routeOrders = $dayOrders->merge($historicalRouteOrders)->unique('id')->values();

            foreach ($this->deliveryRoutesForShipper($userId, $date, $routeOrders) as $route) {
                $route['date'] = $date;
                $route['key'] = $date.'-'.$route['key'];
                $deliveryRoutes[] = $route;
            }
        }
        $orders = $orders->unique('id')->values();

        if ($routeSearch !== '' || $routeStatusFilter !== 'all' || $routeCompletionFilter !== 'all') {
            $deliveryRoutes = array_values(array_filter($deliveryRoutes, function (array $route) use ($routeSearch, $routeStatusFilter, $routeCompletionFilter): bool {
                if ($routeStatusFilter !== 'all' && $route['status'] !== $routeStatusFilter) {
                    return false;
                }

                if ($routeCompletionFilter !== 'all' && $route['completion_status'] !== $routeCompletionFilter) {
                    return false;
                }

                if ($routeSearch === '') {
                    return true;
                }

                $searchableText = $route['name'].' '.$route['orders']->map(fn (Order $order) => implode(' ', [
                    $order->code,
                    $order->customer?->name,
                    $order->recipient_name,
                ]))->implode(' ');

                return stripos($searchableText, $routeSearch) !== false;
            }));
        }

        $deliveryRouteTotal = count($deliveryRoutes);
        $routeOrderIds = collect($deliveryRoutes)
            ->flatMap(fn (array $route) => $route['orders']->pluck('id'))
            ->unique()
            ->values();
        $receivableOrderIds = collect();
        if ($routeOrderIds->isNotEmpty()) {
            $receivableQuery = Order::query()->whereIn('id', $routeOrderIds);
            $this->constrainAvailableReadyOrder($receivableQuery);
            $receivableOrderIds = $receivableQuery->pluck('id')->map(fn ($id) => (int) $id);
        }
        $routesPerPage = 10;
        $currentRoutePage = LengthAwarePaginator::resolveCurrentPage('page');
        $deliveryRoutes = new LengthAwarePaginator(
            array_slice($deliveryRoutes, ($currentRoutePage - 1) * $routesPerPage, $routesPerPage),
            $deliveryRouteTotal,
            $routesPerPage,
            $currentRoutePage,
            [
                'path' => $request->url(),
                'pageName' => 'page',
            ]
        );
        $deliveryRoutes->appends($request->except('page'));

        $deliveredOrders = Order::with([
            'customer:id,name,address',
            'items:id,order_id,quantity',
            'histories' => fn ($historyQuery) => $historyQuery
                ->whereIn('action', $this->customerDeliveryCompletionActions())
                ->latest('id'),
        ])
            ->where('shipper_id', $userId)
            ->where(function ($deliveredQuery): void {
                $deliveredQuery->where('status', Order::STATUS_DELIVERED)
                    ->orWhere(function ($completedQuery): void {
                        $completedQuery->where('status', Order::STATUS_COMPLETED)
                            ->where(function ($finishedOperationally): void {
                                $finishedOperationally->whereNull('accounting_sales_import_batch_id')
                                    ->orWhere('needs_operational_completion', false);
                            });
                    })
                    ->orWhereHas('histories', fn ($historyQuery) => $historyQuery
                        ->whereIn('action', $this->customerDeliveryCompletionActions()));
            })
            ->when($selectedDate, fn ($query) => $query->forWorkflowDate($selectedDate))
            ->orderByDesc('delivered_at')
            ->orderByDesc('id')
            ->get();

        return view('shipper.delivery-schedules', compact(
            'orders',
            'deliveryRoutes',
            'deliveryRouteTotal',
            'deliveredOrders',
            'selectedDate',
            'routeSearch',
            'routeStatusFilter',
            'routeCompletionFilter',
            'receivableOrderIds'
        ));
    }

    public function customers(Request $request)
    {
        $user = Auth::user();
        $isManagerShipper = $user && ($user->hasRole('manager_shipper') || $user->hasRole('admin'));
        $selectedDate = $request->filled('date')
            ? Carbon::parse($request->input('date'))->toDateString()
            : Carbon::today()->toDateString();
        $sort = in_array($request->input('sort'), ['name', 'delivery_time', 'orders_count', 'total'], true)
            ? $request->input('sort')
            : 'delivery_time';
        $direction = $request->input('direction') === 'desc' ? 'desc' : 'asc';

        if ($isManagerShipper) {
            $assignmentStatus = in_array($request->input('assignment_status'), ['all', 'fixed', 'unassigned'], true)
                ? $request->input('assignment_status')
                : 'all';
            $keyword = trim((string) $request->input('q', ''));

            $customers = Customer::query()
                ->with('defaultShipper:id,name')
                ->when($keyword !== '', function ($query) use ($keyword) {
                    $query->where(function ($subQuery) use ($keyword) {
                        $subQuery->where('name', 'like', '%'.$keyword.'%')
                            ->orWhere('phone', 'like', '%'.$keyword.'%')
                            ->orWhere('address', 'like', '%'.$keyword.'%');
                    });
                })
                ->when($assignmentStatus === 'fixed', fn ($query) => $query->whereNotNull('default_shipper_id'))
                ->when($assignmentStatus === 'unassigned', fn ($query) => $query->whereNull('default_shipper_id'))
                ->withCount(['orders as orders_count' => fn ($query) => $query->forDeliveryDate($selectedDate)])
                ->withSum(['orders as orders_total' => fn ($query) => $query->forDeliveryDate($selectedDate)], 'total')
                ->when($sort === 'name', fn ($query) => $query->orderBy('name', $direction))
                ->when($sort === 'delivery_time', fn ($query) => $query->orderByRaw("CASE WHEN delivery_time IS NULL OR delivery_time = '' THEN 1 ELSE 0 END")->orderBy('delivery_time', $direction))
                ->when($sort === 'orders_count', fn ($query) => $query->orderBy('orders_count', $direction))
                ->when($sort === 'total', fn ($query) => $query->orderBy('orders_total', $direction))
                ->orderBy('name')
                ->get();

            $shippers = User::query()
                ->whereHas('roles', function ($query) {
                    $query->whereIn('name', ['shipper', 'manager_shipper']);
                })
                ->orderBy('name')
                ->get(['id', 'name']);

            return view('shipper.customers', compact(
                'selectedDate',
                'sort',
                'direction',
                'customers',
                'shippers',
                'isManagerShipper',
                'assignmentStatus',
                'keyword',
            ));
        }

        $customers = Customer::query()
            ->where(function ($query) {
                $query->where('default_shipper_id', Auth::id())
                    ->orWhereNull('default_shipper_id');
            })
            ->whereHas('orders', fn ($query) => $query
                ->where('shipper_id', Auth::id())
                ->forDeliveryDate($selectedDate))
            ->withCount(['orders as orders_count' => fn ($query) => $query
                ->where('shipper_id', Auth::id())
                ->forDeliveryDate($selectedDate)])
            ->withSum(['orders as orders_total' => fn ($query) => $query
                ->where('shipper_id', Auth::id())
                ->forDeliveryDate($selectedDate)], 'total')
            ->when($sort === 'name', fn ($query) => $query->orderBy('name', $direction))
            ->when($sort === 'delivery_time', fn ($query) => $query->orderByRaw("CASE WHEN delivery_time IS NULL OR delivery_time = '' THEN 1 ELSE 0 END")->orderBy('delivery_time', $direction))
            ->when($sort === 'orders_count', fn ($query) => $query->orderBy('orders_count', $direction))
            ->when($sort === 'total', fn ($query) => $query->orderBy('orders_total', $direction))
            ->orderBy('name')
            ->get();

        $fixedCustomers = $customers->where('default_shipper_id', Auth::id())->values();
        $unassignedCustomers = $customers->whereNull('default_shipper_id')->values();

        return view('shipper.customers', compact(
            'selectedDate',
            'sort',
            'direction',
            'fixedCustomers',
            'unassignedCustomers',
            'isManagerShipper',
        ));
    }

    public function deliveryStatistics(Request $request)
    {
        $fromDate = $request->filled('from_date')
            ? Carbon::parse($request->input('from_date'))->startOfDay()
            : Carbon::today()->startOfWeek();
        $toDate = $request->filled('to_date')
            ? Carbon::parse($request->input('to_date'))->startOfDay()
            : Carbon::today()->endOfWeek();

        if ($fromDate->gt($toDate)) {
            [$fromDate, $toDate] = [$toDate, $fromDate];
        }
        if ($fromDate->diffInDays($toDate) > 31) {
            $toDate = $fromDate->copy()->addDays(31);
        }

        $dates = collect();
        for ($date = $fromDate->copy(); $date->lte($toDate); $date->addDay()) {
            $dates->push($date->toDateString());
        }

        $orders = Order::query()
            ->with('customer:id,name')
            ->where('shipper_id', Auth::id())
            ->whereIn('status', [Order::STATUS_DELIVERED, Order::STATUS_COMPLETED])
            ->whereDate('delivery_date', '>=', $fromDate->toDateString())
            ->whereDate('delivery_date', '<=', $toDate->toDateString())
            ->get();

        $rows = $orders->groupBy('customer_id')->map(function ($customerOrders) use ($dates) {
            return [
                'customer' => $customerOrders->first()->customer?->name ?? 'Khách hàng',
                'days' => $dates->mapWithKeys(fn ($date) => [
                    $date => $customerOrders->where(fn ($order) => optional($order->delivery_date)->toDateString() === $date)->count(),
                ]),
                'total' => $customerOrders->count(),
            ];
        })->sortBy('customer')->values();

        return view('shipper.delivery-statistics', [
            'fromDate' => $fromDate->toDateString(),
            'toDate' => $toDate->toDateString(),
            'dates' => $dates,
            'rows' => $rows,
        ]);
    }

    /**
     * Xác nhận lịch trình giao hàng dựa trên snapshot OrderHistory hiện tại.
     */
    public function confirmDeliverySchedule(Request $request, $schedule)
    {
        return $this->recordDeliveryScheduleDecision($request, $schedule, 'schedule_confirmed', 'Bạn đã xác nhận nhận lịch trình giao hàng. Sẵn sàng giao hàng!');
    }

    public function rejectDeliverySchedule(Request $request, $schedule)
    {
        return $this->recordDeliveryScheduleDecision($request, $schedule, 'schedule_rejected', 'Bạn đã từ chối nhận lịch trình giao hàng.');
    }

    private function recordDeliveryScheduleDecision(Request $request, $schedule, string $historyAction, string $successMessage)
    {
        $userId = Auth::id();
        $selectedDate = $request->filled('date')
            ? Carbon::parse($request->input('date'))->toDateString()
            : Carbon::today()->toDateString();

        if ($schedule === 'bulk') {
            $validated = $request->validate([
                'order_ids' => ['required', 'array', 'min:1'],
                'order_ids.*' => ['integer', 'exists:orders,id'],
            ]);

            $orders = $this->deliveryScheduleOrdersForShipper($userId, $selectedDate)
                ->whereIn('id', $validated['order_ids'])
                ->get();

            abort_if($orders->count() !== count($validated['order_ids']), 403, 'Có đơn không thuộc về bạn.');

            $snapshot = $this->buildDeliveryScheduleSnapshot($orders);
            $snapshotHash = $this->hashDeliveryScheduleSnapshot($snapshot);
            $latestHistory = $this->latestDeliveryScheduleHistoryForShipperOnDate($userId, $selectedDate);
            if ($historyAction === 'schedule_confirmed' && $this->deliveryScheduleStatus($latestHistory, $snapshotHash, $snapshot) === 'confirmed') {
                return back()->with('info', 'Lịch trình đã được xác nhận trước đó.');
            }

            DB::transaction(function () use ($orders, $userId, $historyAction, $snapshotHash, $snapshot): void {
                foreach ($orders as $order) {
                    OrderHistory::create([
                        'order_id' => $order->id,
                        'action' => $historyAction,
                        'user_id' => $userId,
                        'role' => 'shipper',
                        'status_before' => $order->status,
                        'status_after' => $order->status,
                        'note' => 'Shipper '.Auth::user()->name.' đã cập nhật trạng thái lịch trình giao hàng.',
                        'schedule_snapshot_hash' => $snapshotHash,
                        'schedule_snapshot' => json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    ]);
                }
            });

            return back()->with('success', $successMessage);
        }

        $order = Order::findOrFail($schedule);
        abort_if($order->shipper_id !== $userId, 403, 'Đơn này không thuộc về bạn.');

        $orders = Order::query()
            ->where('shipper_id', $userId)
            ->where(fn ($query) => $this->constrainAssignmentStatuses($query))
            ->forWorkflowDate($selectedDate)
            ->orderByRaw('CASE WHEN daily_sequence IS NULL THEN 1 ELSE 0 END')
            ->orderBy('daily_sequence', 'asc')
            ->orderBy('delivery_time', 'asc')
            ->orderBy('created_at', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        $snapshot = $this->buildDeliveryScheduleSnapshot($orders);
        $snapshotHash = $this->hashDeliveryScheduleSnapshot($snapshot);
        $latestHistory = $this->latestDeliveryScheduleHistoryForShipperOnDate($userId, $selectedDate);
        if ($historyAction === 'schedule_confirmed' && $this->deliveryScheduleStatus($latestHistory, $snapshotHash, $snapshot) === 'confirmed') {
            return back()->with('info', 'Lịch trình đã được xác nhận trước đó.');
        }

        OrderHistory::create([
            'order_id' => $order->id,
            'action' => $historyAction,
            'user_id' => $userId,
            'role' => 'shipper',
            'status_before' => $order->status,
            'status_after' => $order->status,
            'note' => 'Shipper '.Auth::user()->name.' đã cập nhật trạng thái lịch trình giao hàng.',
            'schedule_snapshot_hash' => $snapshotHash,
            'schedule_snapshot' => json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);

        return back()->with('success', $successMessage);
    }

    private function assignmentStatuses(): array
    {
        return [
            Order::STATUS_OVERDUE_DELIVERY,
            Order::STATUS_APPROVED,
            Order::STATUS_READY_TO_PACK,
            Order::STATUS_PACKING,
            Order::STATUS_PACKED,
            Order::STATUS_READY_TO_SHIP,
            Order::STATUS_DELIVERING,
            Order::STATUS_SHIPPING,
            Order::STATUS_IN_DELIVERY,
        ];
    }

    private function constrainAssignmentStatuses($query): void
    {
        $query->where(function ($eligibleStatuses): void {
            $eligibleStatuses->whereIn('status', $this->assignmentStatuses())
                ->orWhere(function ($imported): void {
                    $imported->where('status', Order::STATUS_COMPLETED)
                        ->whereNotNull('accounting_sales_import_batch_id')
                        ->where('needs_operational_completion', true);
                });
        })->whereDoesntHave('histories', fn ($historyQuery) => $historyQuery
            ->whereIn('action', $this->customerDeliveryCompletionActions()));
    }

    private function isAssignmentEligible(Order $order): bool
    {
        $hasCustomerDeliveryCompletion = $order->histories()
            ->whereIn('action', $this->customerDeliveryCompletionActions())
            ->exists();

        return ! $hasCustomerDeliveryCompletion && (in_array($order->status, $this->assignmentStatuses(), true)
            || ($order->status === Order::STATUS_COMPLETED
                && $order->accounting_sales_import_batch_id !== null
                && (bool) $order->needs_operational_completion));
    }

    private function activeDeliveryStatuses(): array
    {
        return [Order::STATUS_DELIVERING, Order::STATUS_SHIPPING, Order::STATUS_IN_DELIVERY];
    }

    private function isAssignmentAdjustable(Order $order): bool
    {
        return $this->isAssignmentEligible($order)
            && ! in_array($order->status, $this->activeDeliveryStatuses(), true);
    }

    private function customerDeliveryCompletionActions(): array
    {
        return [
            'delivered',
            'mobile_delivered',
            'shipper_delivered_bulk',
        ];
    }

    /**
     * Manager Shipper: Manage shipping fees
     */
    public function manageFees(Request $request)
    {
        $this->authorizeManagerShipper();

        $selectedDate = $request->filled('date')
            ? Carbon::parse($request->input('date'))->toDateString()
            : Carbon::today()->toDateString();

        // Get orders with delivery status
        $orders = Order::with(['customer', 'shipper', 'items', 'accountingReconciliation', 'shippingFeeRequest:id,status,request_title'])
            ->whereIn('status', [Order::STATUS_READY_TO_SHIP, Order::STATUS_DELIVERING, 'delivered', 'completed'])
            ->forDeliveryDate($selectedDate)
            ->orderBy('created_at', 'asc')
            ->paginate(15);

        $orderReturns = OrderReturn::query()
            ->with(['order.customer', 'warehouse'])
            ->where(function ($query) use ($selectedDate) {
                $query->whereDate('created_at', $selectedDate)
                    ->orWhereDate('updated_at', $selectedDate);
            })
            ->orderByDesc('id')
            ->get();

        $feeRequestOrders = Order::query()
            ->whereIn('status', [Order::STATUS_DELIVERED, Order::STATUS_COMPLETED])
            ->forDeliveryDate($selectedDate)
            ->where('shipping_fee', '>', 0)
            ->get(['id', 'shipping_fee', 'shipping_fee_transaction_id']);
        $feeRequestSummary = [
            'total_orders' => $feeRequestOrders->count(),
            'requested_orders' => $feeRequestOrders->whereNotNull('shipping_fee_transaction_id')->count(),
            'pending_orders' => $feeRequestOrders->whereNull('shipping_fee_transaction_id')->count(),
            'pending_total' => (float) $feeRequestOrders->whereNull('shipping_fee_transaction_id')->sum('shipping_fee'),
        ];

        $view = $request->routeIs('accounting.*')
            ? 'accounting.ship.manage-fees'
            : 'shipper.manage-fees';

        return view($view, compact('orders', 'selectedDate', 'orderReturns', 'feeRequestSummary'));
    }

    /**
     * Update shipping fee for single order
     */
    public function updateFee(Request $request, Order $order)
    {
        abort_if(DB::table('shipping_expense_order_locks')->where('order_id', $order->id)->exists(), 422, 'Đơn đang được quản lý qua quy trình chi phí ship. Vui lòng xử lý trong hồ sơ chi phí.');
        $this->authorizeManagerShipper();

        abort_if(
            $order->accountingReconciliation?->status === \App\Models\AccountingReconciliation::STATUS_CONFIRMED
                && $order->accounting_sales_import_batch_id === null,
            422,
            'Kế toán đã xác nhận đơn, không thể điều chỉnh phí ship.'
        );
        abort_if($order->shipping_fee_transaction_id, 422, 'Đơn đã được đưa vào phiếu yêu cầu chi phí ship.');

        $request->validate([
            'shipping_fee' => 'required|numeric|min:0',
            'notes' => 'nullable|string|max:500',
        ]);

        $oldFee = (float) ($order->shipping_fee ?? 0);
        $newFee = round((float) $request->input('shipping_fee'));

        $order->update([
            'shipping_fee' => $newFee,
        ]);

        // Recalculate order total
        $itemsSubtotal = (float) $order->items->sum(function ($item) {
            return (float) ($item->total ?? (($item->price ?? 0) * ($item->display_total_value ?? 0)));
        });
        $foamBoxFee = (float) (($order->charge_foam_box_fee ?? false) ? ($order->foam_box_price ?? 0) : 0);
        [$newTotal, $vatAmount] = $this->customerOrderTotal($order, $itemsSubtotal, $newFee, $foamBoxFee);

        if ($order->accounting_sales_import_batch_id) {
            $order->accountingReconciliation?->update(['shipping_fee' => $newFee]);
        } else {
            $order->update(['vat_amount' => $vatAmount, 'total' => $newTotal]);
        }

        OrderHistory::create([
            'order_id' => $order->id,
            'action' => 'shipping_fee_updated',
            'user_id' => Auth::id(),
            'role' => 'manager_shipper',
            'note' => 'Cập nhật phí ship từ '.number_format($oldFee, 0, ',', '.').' đ thành '.
                              number_format($newFee, 0, ',', '.').' đ'.
                              ($request->filled('notes') ? ' - '.$request->notes : ''),
        ]);

        $this->syncCustomerShippingFeeHistory($order, $oldFee, $newFee, $request->input('notes'));

        $message = 'Cập nhật phí ship cho đơn #'.($order->code ?: $order->id).' thành công!';

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
                'order_id' => (int) $order->id,
                'shipping_fee' => $newFee,
                'total' => $newTotal,
            ]);
        }

        return back()->with('success', $message);
    }

    /**
     * Bulk update shipping fees
     */
    public function bulkUpdateFees(Request $request)
    {
        abort_if(DB::table('shipping_expense_order_locks')->whereIn('order_id', (array) $request->input('order_ids', []))->exists(), 422, 'Có đơn đang được quản lý qua quy trình chi phí ship.');
        $this->authorizeManagerShipper();

        $request->validate([
            'fee_adjustment' => 'required|numeric',
            'adjustment_type' => 'required|in:fixed,percent',
            'order_ids' => 'required|array|min:1',
            'order_ids.*' => 'exists:orders,id',
            'notes' => 'nullable|string|max:500',
        ]);

        $orders = Order::with('accountingReconciliation')->whereIn('id', $request->input('order_ids'))->get();
        abort_if($orders->contains(fn (Order $order) => $order->accountingReconciliation?->status === \App\Models\AccountingReconciliation::STATUS_CONFIRMED
            && $order->accounting_sales_import_batch_id === null), 422, 'Danh sách có đơn đã được kế toán xác nhận. Vui lòng bỏ các đơn đã chốt.');
        abort_if($orders->contains(fn (Order $order) => $order->shipping_fee_transaction_id), 422, 'Danh sách có đơn đã được đưa vào phiếu yêu cầu chi phí ship.');
        $adjustmentType = $request->input('adjustment_type');
        $adjustmentValue = (float) $request->input('fee_adjustment');
        $notes = $request->input('notes', '');

        DB::transaction(function () use ($orders, $adjustmentType, $adjustmentValue, $notes) {
            foreach ($orders as $order) {
                $oldFee = (float) ($order->shipping_fee ?? 0);
                $newFee = $adjustmentType === 'fixed'
                    ? max(0, $oldFee + $adjustmentValue)
                    : max(0, $oldFee * (1 + $adjustmentValue / 100));

                $order->update(['shipping_fee' => $newFee]);

                // Recalculate order total
                $itemsSubtotal = (float) $order->items->sum(function ($item) {
                    return (float) ($item->total ?? (($item->price ?? 0) * ($item->display_total_value ?? 0)));
                });
                $foamBoxFee = (float) (($order->charge_foam_box_fee ?? false) ? ($order->foam_box_price ?? 0) : 0);
                [$newTotal, $vatAmount] = $this->customerOrderTotal($order, $itemsSubtotal, $newFee, $foamBoxFee);

                if ($order->accounting_sales_import_batch_id) {
                    $order->accountingReconciliation?->update(['shipping_fee' => $newFee]);
                } else {
                    $order->update(['vat_amount' => $vatAmount, 'total' => $newTotal]);
                }

                OrderHistory::create([
                    'order_id' => $order->id,
                    'action' => 'shipping_fee_updated',
                    'user_id' => Auth::id(),
                    'role' => 'manager_shipper',
                    'note' => 'Cập nhật hàng loạt phí ship từ '.number_format($oldFee, 0, ',', '.').' đ thành '.
                                      number_format($newFee, 0, ',', '.').' đ'.
                                      (! empty($notes) ? ' - '.$notes : ''),
                ]);

                $this->syncCustomerShippingFeeHistory($order, $oldFee, $newFee, $notes);
            }
        });

        return back()->with('success', 'Cập nhật phí ship cho '.count($orders).' đơn hàng thành công!');
    }

    public function updateReturnFee(Request $request, OrderReturn $orderReturn)
    {
        $this->authorizeManagerShipper();

        $validated = $request->validate([
            'return_shipping_fee' => ['required', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $oldFee = (float) ($orderReturn->return_shipping_fee ?? 0);
        $newFee = (float) $validated['return_shipping_fee'];

        $orderReturn->update([
            'return_shipping_fee' => $newFee,
            'note' => trim((string) ($orderReturn->note ?? '').(! empty($validated['notes']) ? ' | '.$validated['notes'] : ''), ' |'),
        ]);

        if ($orderReturn->order_id) {
            OrderHistory::create([
                'order_id' => $orderReturn->order_id,
                'action' => 'return_shipping_fee_updated',
                'user_id' => Auth::id(),
                'role' => Auth::user()?->hasRole(['account', 'accountant', 'accounting']) ? 'accounting' : 'manager_shipper',
                'note' => 'Cập nhật phí ship trả về từ '.number_format($oldFee, 0, ',', '.').' đ thành '
                    .number_format($newFee, 0, ',', '.').' đ'
                    .(! empty($validated['notes']) ? ' - '.$validated['notes'] : ''),
            ]);
        }

        return back()->with('success', 'Đã cập nhật phí ship trả về.');
    }

    public function createShippingFeeRequest(Request $request)
    {
        abort_if(DB::table('shipping_expense_order_locks')->whereIn('order_id', (array) $request->input('request_order_ids', []))->exists(), 422, 'Phí trong quy trình mới phải được Shipper gửi thanh toán từ hồ sơ đã chốt.');
        $this->authorizeManagerShipper();

        $validated = $request->validate([
            'selected_date' => ['required', 'date'],
            'request_order_ids' => ['required', 'array', 'min:1'],
            'request_order_ids.*' => ['integer', 'distinct', 'exists:orders,id'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        $selectedDate = Carbon::parse($validated['selected_date'])->toDateString();
        $requestedIds = collect($validated['request_order_ids'])->map(fn ($id) => (int) $id)->values();
        $transaction = null;

        DB::transaction(function () use ($selectedDate, $requestedIds, $validated, &$transaction): void {
            $orders = Order::query()
                ->with(['customer:id,name', 'shipper:id,name'])
                ->whereIn('id', $requestedIds)
                ->whereIn('status', [Order::STATUS_DELIVERED, Order::STATUS_COMPLETED])
                ->forDeliveryDate($selectedDate)
                ->whereNull('shipping_fee_transaction_id')
                ->where('shipping_fee', '>', 0)
                ->lockForUpdate()
                ->get();

            if ($orders->count() !== $requestedIds->count()) {
                abort(422, 'Có đơn không hợp lệ, chưa giao, phí ship bằng 0 hoặc đã được tạo phiếu. Vui lòng tải lại danh sách.');
            }

            $category = TransactionCategory::query()
                ->where('flow_direction', 'out')
                ->where('is_active', true)
                ->where(function ($query): void {
                    $query->whereIn('code', ['SHIP', 'SHIPPING', 'SHIP_FEE'])
                        ->orWhere('name', 'like', '%ship%')
                        ->orWhere('name', 'like', '%giao hàng%');
                })
                ->orderBy('sort_order')
                ->first();

            $category ??= TransactionCategory::query()->updateOrCreate(
                ['code' => 'SHIP_FEE'],
                [
                    'name' => 'Chi phí giao hàng',
                    'flow_direction' => 'out',
                    'sort_order' => (int) TransactionCategory::query()->max('sort_order') + 1,
                    'is_active' => true,
                ]
            );

            $items = $orders->values()->map(function (Order $order, int $index): array {
                $fee = round((float) $order->shipping_fee, 2);

                return [
                    'stt' => $index + 1,
                    'content' => 'Đơn #'.$order->code.' · '.($order->customer?->name ?? 'Khách hàng').' · Shipper: '.($order->shipper?->name ?? 'Chưa gán'),
                    'unit' => 'đơn',
                    'quantity' => 1,
                    'unit_price' => $fee,
                    'line_total' => $fee,
                ];
            });
            $total = round((float) $items->sum('line_total'), 2);

            $transaction = Transaction::create([
                'amount' => $total,
                'type' => 'extra_expense',
                'transaction_category_id' => $category->id,
                'account_id' => null,
                'note' => $validated['note'] ?? ('Tổng hợp '.$orders->count().' đơn giao ngày '.Carbon::parse($selectedDate)->format('d/m/Y')),
                'status' => Transaction::STATUS_PENDING_APPROVAL,
                'submitted_by' => Auth::id(),
                'request_source' => 'shipper',
                'request_department' => 'Điều phối ship',
                'request_form_type' => Transaction::REQUEST_FORM_PAYMENT,
                'request_title' => 'Chi phí ship ngày '.Carbon::parse($selectedDate)->format('d/m/Y'),
                'request_items' => $items->all(),
                'request_subtotal' => $total,
                'request_vat' => 0,
                'request_total' => $total,
            ]);

            Order::query()->whereIn('id', $orders->pluck('id'))->update([
                'shipping_fee_transaction_id' => $transaction->id,
            ]);

            app(\App\Services\ApprovalService::class)->initTransactionApproval($transaction);
        });

        return redirect()->route('shipper.finance-requests.index')
            ->with('success', 'Đã tạo phiếu yêu cầu chi phí ship #'.$transaction->id.' từ '.$requestedIds->count().' đơn.');
    }

    /**
     * Manager Shipper: Route planning view
     */
    public function routePlanning(Request $request)
    {
        $this->authorizeManagerShipper();

        $selectedDate = $request->filled('date')
            ? Carbon::parse($request->input('date'))->toDateString()
            : Carbon::tomorrow()->toDateString();

        // Group orders by shipper for route optimization
        $orders = Order::with(['customer', 'shipper', 'items.variant'])
            ->whereIn('status', [Order::STATUS_READY_TO_SHIP, Order::STATUS_DELIVERING])
            ->forDeliveryDate($selectedDate)
            ->orderBy('shipper_id')
            ->orderBy('created_at', 'asc')
            ->get();

        // Group by shipper
        $ordersByShipper = $orders->groupBy('shipper_id');

        $shippers = \App\Models\User::query()
            ->whereHas('roles', function ($q) {
                $q->whereIn('name', ['shipper', 'manager_shipper']);
            })
            ->orderBy('name')
            ->get();

        return view('shipper.route-planning', compact('orders', 'ordersByShipper', 'shippers', 'selectedDate'));
    }

    /**
     * Manager Shipper: Team performance report
     */
    public function teamReport(Request $request)
    {
        $this->authorizeManagerShipper();

        $fromDate = $request->filled('from_date')
            ? Carbon::parse($request->input('from_date'))->toDateString()
            : Carbon::today()->toDateString();

        $toDate = $request->filled('to_date')
            ? Carbon::parse($request->input('to_date'))->toDateString()
            : Carbon::today()->toDateString();

        if ($fromDate > $toDate) {
            [$fromDate, $toDate] = [$toDate, $fromDate];
        }

        $shipperIds = User::query()
            ->whereHas('roles', function ($q) {
                $q->where('name', 'shipper');
            })
            ->pluck('id');

        $orders = Order::query()
            ->whereIn('shipper_id', $shipperIds)
            ->whereDate('updated_at', '>=', $fromDate)
            ->whereDate('updated_at', '<=', $toDate)
            ->get([
                'id',
                'shipper_id',
                'status',
                'shipping_fee',
                'charge_shipping_fee',
                'collected_amount',
            ]);

        $ordersByShipper = $orders->groupBy('shipper_id');
        $shippers = User::query()
            ->whereIn('id', $shipperIds)
            ->orderBy('name')
            ->get(['id', 'name', 'phone', 'email']);

        $shipperStats = $shippers->map(function (User $shipper) use ($ordersByShipper) {
            $shipperOrders = $ordersByShipper->get($shipper->id, collect());

            $totalOrders = $shipperOrders->count();
            $delivering = $shipperOrders->where('status', Order::STATUS_DELIVERING)->count();
            $delivered = $shipperOrders->where('status', 'delivered')->count();
            $completed = $shipperOrders->where('status', Order::STATUS_COMPLETED)->count();
            $returning = $shipperOrders->where('status', Order::STATUS_RETURNING)->count();
            $returnedCompleted = $shipperOrders->where('status', Order::STATUS_RETURNED_COMPLETED)->count();
            $doneOrders = $delivered + $completed;

            $totalShipFee = $shipperOrders->sum(function ($order) {
                return ($order->charge_shipping_fee ?? true) ? (float) ($order->shipping_fee ?? 0) : 0;
            });

            $totalCollected = $shipperOrders->sum(function ($order) {
                return (float) ($order->collected_amount ?? 0);
            });

            $completionRate = $totalOrders > 0
                ? round(($doneOrders / $totalOrders) * 100, 1)
                : 0;

            return [
                'shipper' => $shipper,
                'total_orders' => $totalOrders,
                'delivering' => $delivering,
                'delivered' => $delivered,
                'completed' => $completed,
                'returning' => $returning,
                'returned_completed' => $returnedCompleted,
                'done_orders' => $doneOrders,
                'completion_rate' => $completionRate,
                'total_ship_fee' => (float) $totalShipFee,
                'total_collected' => (float) $totalCollected,
            ];
        })->sortByDesc('total_orders')->values();

        $teamSummary = [
            'total_shippers' => $shippers->count(),
            'active_shippers' => $shipperStats->where('total_orders', '>', 0)->count(),
            'total_orders' => $orders->count(),
            'delivering' => $orders->where('status', Order::STATUS_DELIVERING)->count(),
            'done_orders' => $orders->whereIn('status', ['delivered', Order::STATUS_COMPLETED])->count(),
            'returning' => $orders->where('status', Order::STATUS_RETURNING)->count(),
            'total_ship_fee' => (float) $orders->sum(function ($order) {
                return ($order->charge_shipping_fee ?? true) ? (float) ($order->shipping_fee ?? 0) : 0;
            }),
            'total_collected' => (float) $orders->sum(function ($order) {
                return (float) ($order->collected_amount ?? 0);
            }),
        ];

        $unassignedReadyOrders = Order::query()
            ->whereNull('shipper_id')
            ->where('status', Order::STATUS_READY_TO_SHIP)
            ->whereDate('updated_at', '>=', $fromDate)
            ->whereDate('updated_at', '<=', $toDate)
            ->count();

        $filters = [
            'from_date' => $fromDate,
            'to_date' => $toDate,
        ];

        return view('shipper.team-report', compact(
            'filters',
            'teamSummary',
            'shipperStats',
            'unassignedReadyOrders'
        ));
    }

    public function shippingFeeReport(Request $request)
    {
        $this->authorizeManagerShipper();

        $reportMode = in_array($request->input('mode'), ['day', 'range'], true)
            ? $request->input('mode')
            : 'day';
        $selectedDate = $request->filled('date')
            ? Carbon::parse($request->input('date'))->toDateString()
            : Carbon::today()->toDateString();
        $fromDate = $reportMode === 'day'
            ? $selectedDate
            : ($request->filled('from_date') ? Carbon::parse($request->input('from_date'))->toDateString() : Carbon::today()->startOfMonth()->toDateString());
        $toDate = $reportMode === 'day'
            ? $selectedDate
            : ($request->filled('to_date') ? Carbon::parse($request->input('to_date'))->toDateString() : Carbon::today()->toDateString());

        if ($fromDate > $toDate) {
            [$fromDate, $toDate] = [$toDate, $fromDate];
        }

        $dailyOrders = Order::query()
            ->with(['customer', 'shipper', 'shippingFeeRequest:id,status,request_title'])
            ->whereIn('status', [Order::STATUS_DELIVERED, Order::STATUS_COMPLETED])
            ->whereDate('delivery_date', '>=', $fromDate)
            ->whereDate('delivery_date', '<=', $toDate)
            ->orderByDesc('delivery_date')
            ->orderByDesc('updated_at')
            ->get();

        $dailySummary = [
            'total_orders' => $dailyOrders->count(),
            'total_ship_fee' => (float) $dailyOrders->sum('shipping_fee'),
            'customers' => $dailyOrders->pluck('customer_id')->filter()->unique()->count(),
            'shippers' => $dailyOrders->pluck('shipper_id')->filter()->unique()->count(),
            'requested_orders' => $dailyOrders->whereNotNull('shipping_fee_transaction_id')->count(),
            'requested_fee' => (float) $dailyOrders->whereNotNull('shipping_fee_transaction_id')->sum('shipping_fee'),
            'pending_orders' => $dailyOrders->whereNull('shipping_fee_transaction_id')->count(),
            'pending_fee' => (float) $dailyOrders->whereNull('shipping_fee_transaction_id')->sum('shipping_fee'),
        ];

        $dailyBreakdown = $dailyOrders
            ->groupBy(fn (Order $order) => optional($order->delivery_date)->toDateString() ?: $order->updated_at->toDateString())
            ->map(function ($orders, string $date): array {
                return [
                    'date' => Carbon::parse($date),
                    'orders' => $orders->count(),
                    'shippers' => $orders->pluck('shipper_id')->filter()->unique()->count(),
                    'total_fee' => (float) $orders->sum('shipping_fee'),
                    'requested_fee' => (float) $orders->whereNotNull('shipping_fee_transaction_id')->sum('shipping_fee'),
                    'pending_fee' => (float) $orders->whereNull('shipping_fee_transaction_id')->sum('shipping_fee'),
                ];
            })
            ->sortByDesc('date')
            ->values();

        $shipperBreakdown = $dailyOrders
            ->groupBy(fn (Order $order) => (int) ($order->shipper_id ?? 0))
            ->map(function ($orders): array {
                return [
                    'shipper' => $orders->first()?->shipper,
                    'orders' => $orders->count(),
                    'total_fee' => (float) $orders->sum('shipping_fee'),
                    'requested_orders' => $orders->whereNotNull('shipping_fee_transaction_id')->count(),
                    'requested_fee' => (float) $orders->whereNotNull('shipping_fee_transaction_id')->sum('shipping_fee'),
                    'pending_orders' => $orders->whereNull('shipping_fee_transaction_id')->count(),
                    'pending_fee' => (float) $orders->whereNull('shipping_fee_transaction_id')->sum('shipping_fee'),
                ];
            })
            ->sortByDesc('total_fee')
            ->values();

        $feeChanges = CustomerShippingFeeHistory::query()
            ->with(['customer', 'order', 'user'])
            ->whereDate('changed_at', '>=', $fromDate)
            ->whereDate('changed_at', '<=', $toDate)
            ->whereHas('customer.orders', function ($query) {
                $query->whereIn('status', [Order::STATUS_DELIVERED, Order::STATUS_COMPLETED, Order::STATUS_RETURNED_COMPLETED]);
            })
            ->orderByDesc('changed_at')
            ->get();

        return view('shipper.shipping-fee-report', compact(
            'reportMode',
            'selectedDate',
            'fromDate',
            'toDate',
            'dailyOrders',
            'dailySummary',
            'dailyBreakdown',
            'shipperBreakdown',
            'feeChanges'
        ));
    }

    private function syncCustomerShippingFeeHistory(Order $order, float $oldFee, float $newFee, ?string $note = null): void
    {
        $customer = $order->customer;
        if (! $customer || abs($oldFee - $newFee) < 0.00001) {
            return;
        }

        $normalizedNewFee = round(max(0, $newFee), 2);

        CustomerShippingFeeHistory::create([
            'customer_id' => $customer->id,
            'order_id' => $order->id,
            'old_fee' => $oldFee,
            'new_fee' => $normalizedNewFee,
            'changed_by' => Auth::id(),
            'note' => $note ? mb_substr((string) $note, 0, 500) : 'Điều chỉnh riêng trên đơn hàng',
            'changed_at' => now(),
        ]);
    }

    /**
     * Tính số tiền khách phải trả. shipping_fee chỉ được cộng khi đơn đánh dấu
     * thu khoản phí nội bộ đó; customer_shipping_fee luôn là khoản thu khách riêng.
     *
     * @return array{0: float, 1: float}
     */
    private function customerOrderTotal(Order $order, float $itemsSubtotal, float $assignedShippingFee, float $foamBoxFee): array
    {
        $orderAdjustment = (float) ($order->extra_discount_total ?? 0);
        $productTotal = max(0, $itemsSubtotal - $orderAdjustment);
        $vatAmount = $order->resolvedVatAmount($productTotal);
        $customerShippingFee = (bool) ($order->collect_customer_shipping_fee ?? false)
            ? max(0, (float) ($order->customer_shipping_fee ?? 0))
            : 0.0;
        $billableAssignedShippingFee = (bool) ($order->charge_shipping_fee ?? false)
            ? max(0, $assignedShippingFee)
            : 0.0;

        return [
            $productTotal + $vatAmount + $customerShippingFee + $billableAssignedShippingFee + max(0, $foamBoxFee),
            $vatAmount,
        ];
    }

    public function updateCustomerShippingFee(Request $request, Customer $customer)
    {
        $this->authorizeManagerShipper();

        $validated = $request->validate([
            'shipping_fee' => ['required', 'numeric', 'min:0'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $oldFee = $customer->shipping_fee === null ? null : (float) $customer->shipping_fee;
        $newFee = round((float) $validated['shipping_fee'], 2);
        $customer->update(['shipping_fee' => $newFee]);

        CustomerShippingFeeHistory::create([
            'customer_id' => $customer->id,
            'order_id' => null,
            'old_fee' => $oldFee,
            'new_fee' => $newFee,
            'changed_by' => Auth::id(),
            'note' => $validated['note'] ?? 'Cập nhật phí ship mặc định theo khách hàng',
            'changed_at' => now(),
        ]);

        return back()->with('success', 'Đã cập nhật phí ship mặc định cho khách hàng '.$customer->name.'.');
    }

    protected function authorizeManagerShipper(): void
    {
        if (! Auth::user()->hasRole(['manager_shipper', 'account', 'accountant', 'accounting', 'admin'])) {
            abort(403, 'Bạn không có quyền truy cập tính năng này.');
        }
    }
}
