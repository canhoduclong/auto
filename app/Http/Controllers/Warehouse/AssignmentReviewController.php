<?php

namespace App\Http\Controllers\Warehouse;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderHistory;
use App\Models\ShipperDispatchHistory;
use App\Models\WarehouseTransfer;
use App\Services\OrderOldDebtCollection;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Enums\OrderStatus;

class AssignmentReviewController extends Controller
{
    public function progressCounts(string $date): array
    {
        $dispatch = $this->latestDispatch($date);
        $orders = $this->printableOrders($dispatch ? $this->dispatchOrderIds($dispatch) : [], $date);
        $lastPrinted = OrderHistory::whereIn('order_id', $orders->pluck('id')->all())
            ->where('action', 'warehouse_delivery_note_printed')
            ->selectRaw('order_id, MAX(created_at) AS printed_at')->groupBy('order_id')->pluck('printed_at', 'order_id');
        $printed = $orders->filter(fn ($order) => isset($lastPrinted[$order->id])
            && (!$order->updated_at || Carbon::parse($lastPrinted[$order->id])->gte($order->updated_at)))->count();

        return ['review_total' => $orders->count(), 'review_printed' => $printed];
    }

    public function index(Request $request)
    {
        $selectedDate = $request->filled('date')
            ? Carbon::parse($request->input('date'))->toDateString()
            : Carbon::today()->toDateString();

        $quickDates = collect(range(0, 6))->map(function (int $offset): array {
            $date = Carbon::today()->subDays($offset)->toDateString();
            $dispatch = $this->latestDispatch($date);

            return [
                'date' => $date,
                'label' => Carbon::parse($date)->format('d/m'),
                'count' => $this->printableOrders(
                    $dispatch ? $this->dispatchOrderIds($dispatch) : [],
                    $date
                )->count(),
            ];
        });

        $dispatch = $this->latestDispatch($selectedDate);
        $routeMeta = $dispatch ? $this->dispatchOrderMeta($dispatch) : [];
        $orders = $this->printableOrders(
            $dispatch ? $this->dispatchOrderIds($dispatch) : [],
            $selectedDate
        );
        $printHistories = OrderHistory::query()
            ->with('user:id,name')
            ->whereIn('order_id', $orders->pluck('id'))
            ->where('action', 'warehouse_delivery_note_printed')
            ->latest('id')
            ->get()
            ->unique('order_id')
            ->keyBy('order_id');

        $oldDebtCollections = app(OrderOldDebtCollection::class)->forOrders($orders);

        return view('warehouse.assignment-review.index', compact(
            'selectedDate', 'quickDates', 'dispatch', 'orders', 'routeMeta', 'printHistories', 'oldDebtCollections'
        ));
    }

    public function print(Request $request)
    {
        $validated = $request->validate([
            'date' => ['required', 'date'],
            'order_ids' => ['required', 'array', 'min:1'],
            'order_ids.*' => ['integer', 'distinct', 'exists:orders,id'],
        ], [
            'order_ids.required' => 'Vui lòng chọn ít nhất một phiếu để in.',
            'order_ids.min' => 'Vui lòng chọn ít nhất một phiếu để in.',
        ]);

        $selectedDate = Carbon::parse($validated['date'])->toDateString();
        $dispatch = $this->latestDispatch($selectedDate);
        $allowedOrders = $this->printableOrders(
            $dispatch ? $this->dispatchOrderIds($dispatch) : [],
            $selectedDate
        );
        $requestedIds = collect($validated['order_ids'])->map(fn ($id) => (int) $id)->values();
        abort_if(
            $requestedIds->diff($allowedOrders->pluck('id')->map(fn ($id) => (int) $id))->isNotEmpty(),
            403,
            'Có phiếu không thuộc ngày giao hoặc lộ trình đã chọn.'
        );
        $ordersById = $allowedOrders->keyBy('id');
        $orders = $requestedIds->map(fn (int $id) => $ordersById->get($id))->filter()->values();

        $html = DB::transaction(function () use ($orders, $selectedDate) {
            $oldDebtCollections = app(OrderOldDebtCollection::class)->captureForPrint($orders);
            $html = view('shipper.assignment-documents-print', compact('orders', 'selectedDate', 'oldDebtCollections') + [
                'hideOrderNote' => true,
            ])->render();
            foreach ($orders as $order) {
                OrderHistory::create([
                    'order_id' => $order->id,
                    'action' => 'warehouse_delivery_note_printed',
                    'user_id' => Auth::id(),
                    'role' => 'warehouse',
                    'status_before' => $order->status,
                    'status_after' => $order->status,
                    'note' => 'Kho đã in phiếu giao hàng từ trang Review & In ấn.',
                ]);
            }

            return $html;
        });

        return response($html);
    }

    public function openPrintReview(Request $request)
    {
        $date = $request->query('date');
        $filters = is_string($date) && Carbon::canBeCreatedFromFormat($date, 'Y-m-d') ? ['date' => $date] : [];

        return redirect()->route('warehouse.assignment-review.index', $filters);
    }

    public function printTruckLabel(Request $request, Order $order)
    {
        $validated = $request->validate(['date' => ['required', 'date']]);
        $selectedDate = Carbon::parse($validated['date'])->toDateString();
        $dispatch = $this->latestDispatch($selectedDate);
        $allowedOrders = $this->printableOrders(
            $dispatch ? $this->dispatchOrderIds($dispatch) : [],
            $selectedDate
        );
        abort_unless($allowedOrders->contains('id', $order->id), 403, 'Đơn hàng không thuộc danh sách rà soát của ngày đã chọn.');
        abort_unless((bool) $order->use_truck_station, 404, 'Đơn hàng không giao qua nhà xe.');

        $order->forceFill([
            'truck_label_print_count' => ((int) $order->truck_label_print_count) + 1,
            'truck_label_printed_at' => now(),
            'truck_label_printed_by' => Auth::id(),
        ])->save();
        OrderHistory::create([
            'order_id' => $order->id,
            'action' => 'print_truck_label',
            'user_id' => Auth::id(),
            'role' => 'warehouse',
            'status_before' => $order->status,
            'status_after' => $order->status,
            'note' => 'Kho in tờ dán thùng xốp từ trang Rà soát phân công.',
        ]);

        $order->loadMissing(['customer.addresses', 'truckStation']);

        return view('warehouse.orders.print-truck-label', compact('order'));
    }

    private function latestDispatch(string $date): ?ShipperDispatchHistory
    {
        return ShipperDispatchHistory::query()
            ->whereDate('schedule_date', $date)
            ->whereNull('revoked_at')
            ->latest('version')
            ->latest('id')
            ->first();
    }

    private function dispatchOrderIds(ShipperDispatchHistory $dispatch): array
    {
        return collect($dispatch->route_plan ?? [])
            ->flatMap(fn ($plan) => collect($plan['routes'] ?? [])->flatMap(fn ($route) => $route['orders'] ?? []))
            ->pluck('order_id')
            ->filter(fn ($id) => (int) $id > 0)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    private function printableOrders(array $orderIds, string $date): Collection
    {
        return Order::query()
            ->with(['customer', 'shipper:id,name,phone', 'user:id,name', 'warehouse:id,name,short_name', 'items.product', 'items.variant.product'])
            ->where(function ($query) use ($orderIds, $date) {
                $query->where(function ($dateQuery) use ($date): void {
                    $dateQuery->whereDate('created_at', $date)
                        ->orWhereDate('delivery_date', $date);
                });
                if ($orderIds !== []) {
                    $query->orWhereIn('id', $orderIds);
                }
            })
            ->whereNull('trash_at')
            ->where(function ($query): void {
                $query->whereIn('status', [
                    Order::STATUS_PACKED,
                    OrderStatus::PackedWaitingPickup->value,
                    OrderStatus::PickedUp->value,
                    OrderStatus::Delivering->value,
                    Order::STATUS_SHIPPING,
                    Order::STATUS_IN_DELIVERY,
                    Order::STATUS_DELIVERED,
                    Order::STATUS_COMPLETED,
                ])->orWhereHas('warehouseTransfers', function ($transferQuery): void {
                    $transferQuery->where('status', WarehouseTransfer::STATUS_RECEIVED_COMPLETED);
                });
            })
            ->whereNotIn('status', [Order::STATUS_CANCELLED, 'canceled'])
            ->get()
            ->sortBy(function (Order $order) use ($orderIds) {
                $routePosition = array_search((int) $order->id, $orderIds, true);

                return $routePosition === false
                    ? PHP_INT_MAX - (int) $order->id
                    : $routePosition;
            })
            ->values();
    }

    private function dispatchOrderMeta(ShipperDispatchHistory $dispatch): array
    {
        $meta = [];
        foreach ($dispatch->route_plan ?? [] as $plan) {
            foreach ($plan['routes'] ?? [] as $routeIndex => $route) {
                foreach ($route['orders'] ?? [] as $orderIndex => $entry) {
                    $orderId = (int) ($entry['order_id'] ?? 0);
                    if ($orderId > 0 && ! isset($meta[$orderId])) {
                        $meta[$orderId] = [
                            'shipper_name' => $plan['shipper_name'] ?? null,
                            'route_name' => $route['name'] ?? 'Chuyến '.($routeIndex + 1),
                            'sequence' => $orderIndex + 1,
                        ];
                    }
                }
            }
        }

        return $meta;
    }
}
