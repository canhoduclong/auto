<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderHistory;
use App\Models\User;
use App\Models\WarehouseTransfer;
use App\Notifications\ShipperDeliveryScheduleUpdated;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

class ShipperAssignmentService
{
    public function resumeOverdueOrder(int $orderId, ?int $actorId, string $actorRole = 'admin', ?int $warehouseId = null): string
    {
        return DB::transaction(function () use ($orderId, $actorId, $actorRole, $warehouseId): string {
            $order = Order::query()->lockForUpdate()->findOrFail($orderId);
            $assignedWarehouseId = (int) $order->warehouse_id;
            if ($warehouseId !== null && ($warehouseId <= 0 || ($assignedWarehouseId > 0 && $assignedWarehouseId !== $warehouseId))) {
                throw new AuthorizationException('Đơn hàng không thuộc kho của bạn.');
            }

            return $this->resumeLockedOverdueOrder($order, $actorId, $actorRole);
        });
    }

    private function resumeLockedOverdueOrder(Order $order, ?int $actorId, string $actorRole): string
    {
        if ($order->status !== Order::STATUS_OVERDUE_DELIVERY || $order->trash_at !== null) {
            throw new \RuntimeException('Chỉ có thể tiếp tục đơn đang ở trạng thái quá hạn giao.');
        }

        $previousStatus = $order->histories()
            ->where('action', 'mark_overdue_delivery')->latest('id')->value('status_before');
        if (! in_array($previousStatus, Order::RESTORABLE_AFTER_CANCEL_STATUSES, true)) {
            throw new \RuntimeException('Không xác định được công đoạn hợp lệ trước khi đơn quá hạn giao.');
        }

        $order->update(['status' => $previousStatus, 'skip_auto_cancel' => true]);
        $order->histories()->create([
            'action' => 'resume_overdue_delivery',
            'user_id' => $actorId,
            'role' => $actorRole,
            'status_before' => Order::STATUS_OVERDUE_DELIVERY,
            'status_after' => $previousStatus,
            'note' => 'Cho phép tiếp tục xử lý đơn quá hạn giao.',
        ]);

        return $previousStatus;
    }

    public function assignmentStatuses(): array
    {
        return [
            Order::STATUS_OVERDUE_DELIVERY,
            Order::STATUS_APPROVED,
            Order::STATUS_READY_TO_PACK,
            Order::STATUS_PACKING,
            Order::STATUS_PACKED,
            Order::STATUS_READY_TO_SHIP,
            // Once a shipper has accepted a stop it remains part of the
            // published route. Refreshing dispatch must not make an active
            // delivery disappear or turn the whole schedule into "changed".
            Order::STATUS_DELIVERING,
            Order::STATUS_SHIPPING,
            Order::STATUS_IN_DELIVERY,
        ];
    }

    private function constrainAssignmentOrders($query): void
    {
        $query->where(function ($eligibleStatuses): void {
            $eligibleStatuses->whereIn('status', $this->assignmentStatuses())
                ->orWhere(function ($importedOrderQuery): void {
                    $importedOrderQuery
                        ->where('status', Order::STATUS_COMPLETED)
                        ->whereNotNull('accounting_sales_import_batch_id')
                        ->where('needs_operational_completion', true)
                        ->whereHas('warehouseTransfers', fn ($transferQuery) => $transferQuery
                            ->where('status', WarehouseTransfer::STATUS_RECEIVED_COMPLETED));
                });
        })->whereDoesntHave('histories', fn ($historyQuery) => $historyQuery
            ->whereIn('action', ['delivered', 'mobile_delivered', 'shipper_delivered_bulk']));
    }

    private function plannedOrderIdsForShipper(array $routePlan, int $shipperId): array
    {
        $shipperPlan = collect($routePlan)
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

    public function hasUnpublishedDailySchedule(int $shipperId, Carbon|string|null $date = null): bool
    {
        $dateString = $date instanceof Carbon
            ? $date->toDateString()
            : Carbon::parse($date ?: now())->toDateString();

        $orders = Order::query()
            ->where('shipper_id', $shipperId)
            ->where(fn ($query) => $this->constrainAssignmentOrders($query))
            ->forWorkflowDate($dateString)
            ->orderByRaw('CASE WHEN daily_sequence IS NULL THEN 1 ELSE 0 END')
            ->orderBy('daily_sequence')
            ->orderBy('delivery_time')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        if ($orders->isEmpty()) {
            return false;
        }

        $snapshot = $orders->map(fn (Order $order) => [
            'order_id' => (int) $order->id,
            'delivery_date' => optional($order->delivery_date)->toDateString(),
            'delivery_time' => $order->delivery_time,
        ])->sortBy('order_id')->values()->all();
        $snapshotHash = hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $latestHistory = OrderHistory::query()
            ->join('orders', 'orders.id', '=', 'order_histories.order_id')
            ->where('orders.shipper_id', $shipperId)
            ->where(function ($dateQuery) use ($dateString): void {
                $dateQuery->whereDate('orders.created_at', $dateString);
                if (Carbon::parse($dateString)->isToday()) {
                    $dateQuery->orWhere('orders.skip_auto_cancel', true);
                }
            })
            ->whereIn('order_histories.action', ['schedule_created', 'schedule_confirmed', 'schedule_rejected', 'schedule_revoked'])
            ->orderByDesc('order_histories.created_at')
            ->orderByDesc('order_histories.id')
            ->select('order_histories.*')
            ->first();

        if (! $latestHistory) {
            return true;
        }

        $savedSnapshot = json_decode((string) $latestHistory->schedule_snapshot, true);
        $normalize = static fn (array $rows): array => collect($rows)
            ->filter(fn ($row) => is_array($row) && (int) ($row['order_id'] ?? 0) > 0)
            ->map(fn ($row) => [
                'order_id' => (int) $row['order_id'],
                'delivery_date' => $row['delivery_date'] ?? null,
                'delivery_time' => $row['delivery_time'] ?? null,
            ])->sortBy('order_id')->values()->all();

        return ! is_array($savedSnapshot) || $normalize($savedSnapshot) !== $normalize($snapshot);
    }

    public function publishDailySchedule(
        int $shipperId,
        Carbon|string|null $date = null,
        ?int $actorId = null,
        string $actorRole = 'system',
        ?string $notes = null,
        array $routePlan = [],
    ): bool {
        return DB::transaction(fn () => $this->publishLockedDailySchedule(
            $shipperId, $date, $actorId, $actorRole, $notes, $routePlan
        ));
    }

    private function publishLockedDailySchedule(
        int $shipperId,
        Carbon|string|null $date = null,
        ?int $actorId = null,
        string $actorRole = 'system',
        ?string $notes = null,
        array $routePlan = [],
    ): bool {
        $dateString = $date instanceof Carbon
            ? $date->toDateString()
            : Carbon::parse($date ?: now())->toDateString();

        $plannedOrderIds = $this->plannedOrderIdsForShipper($routePlan, $shipperId);

        $orders = Order::query()
            ->where('shipper_id', $shipperId)
            ->where(fn ($query) => $this->constrainAssignmentOrders($query))
            ->when(
                $plannedOrderIds !== [],
                fn ($query) => $query->whereIn('id', $plannedOrderIds)
                    ->where(function ($dateQuery) use ($dateString, $plannedOrderIds): void {
                        $dateQuery->forWorkflowDate($dateString)
                            ->orWhere(function ($exceptionQuery) use ($plannedOrderIds): void {
                                $exceptionQuery->where('skip_auto_cancel', true)
                                    ->whereIn('id', $plannedOrderIds);
                            });
                    }),
                fn ($query) => $query->forWorkflowDate($dateString)
            )
            ->orderByRaw('CASE WHEN daily_sequence IS NULL THEN 1 ELSE 0 END')
            ->orderBy('daily_sequence')
            ->orderBy('delivery_time')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        if ($orders->isEmpty()) {
            return false;
        }

        if ($plannedOrderIds !== [] && $orders->count() !== count($plannedOrderIds)) {
            return false;
        }

        foreach ($orders as $order) {
            $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);
            if ($lockedOrder->status === Order::STATUS_CANCELLED) {
                abort(422, 'Đơn đã bị hủy. Vui lòng tải lại điều phối.');
            }
            if ($lockedOrder->status !== Order::STATUS_OVERDUE_DELIVERY) {
                continue;
            }

            try {
                $this->resumeLockedOverdueOrder($lockedOrder, $actorId, $actorRole);
            } catch (\RuntimeException $exception) {
                abort(422, $exception->getMessage().' Đơn #'.$lockedOrder->code.'.');
            }
            $order->refresh();
        }

        $shipperRoutePlan = collect($routePlan)
            ->first(fn ($shipperPlan) => (int) ($shipperPlan['shipper_id'] ?? 0) === $shipperId);

        // This payload must stay identical to the snapshot used by the web
        // and mobile status checks. Runtime fields (updated_at) and route UI
        // metadata made a freshly published schedule look changed instantly.
        $snapshot = $orders->map(fn (Order $order) => [
            'order_id' => (int) $order->id,
            'delivery_date' => optional($order->delivery_date)->toDateString(),
            'delivery_time' => $order->delivery_time,
        ])->sortBy('order_id')->values()->all();
        // Preserve route grouping/name in the publication hash so a real
        // route-layout edit can be resent. Status readers deliberately
        // normalize this metadata away when comparing the order snapshot.
        if ($shipperRoutePlan) {
            $snapshot[] = ['route_plan' => $this->canonicalRoutePlan($shipperRoutePlan)];
        }
        $snapshotJson = json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $snapshotHash = hash('sha256', $snapshotJson);

        $latestHistory = OrderHistory::query()
            ->join('orders', 'orders.id', '=', 'order_histories.order_id')
            ->where('orders.shipper_id', $shipperId)
            ->where(function ($dateQuery) use ($dateString): void {
                $dateQuery->whereDate('orders.created_at', $dateString);
                if (Carbon::parse($dateString)->isToday()) {
                    $dateQuery->orWhere('orders.skip_auto_cancel', true);
                }
            })
            ->whereIn('order_histories.action', ['schedule_created', 'schedule_confirmed', 'schedule_rejected', 'schedule_revoked'])
            ->orderByDesc('order_histories.created_at')
            ->orderByDesc('order_histories.id')
            ->select('order_histories.*')
            ->first();

        if (in_array($latestHistory?->action, ['schedule_created', 'schedule_confirmed'], true)
            && $latestHistory?->schedule_snapshot_hash === $snapshotHash
        ) {
            return false;
        }

        $routeChanged = $latestHistory !== null
            && $latestHistory->schedule_snapshot_hash !== $snapshotHash;
        $note = $routeChanged
            ? 'Manager đã cập nhật lộ trình giao hàng. Vui lòng kiểm tra và xác nhận.'
            : 'Manager đã gửi lộ trình giao hàng. Vui lòng kiểm tra và xác nhận.';
        if (filled($notes)) {
            $note .= ' Ghi chú: '.trim($notes);
        }

        foreach ($orders as $order) {
            OrderHistory::create([
                'order_id' => $order->id,
                'action' => 'schedule_created',
                'user_id' => $actorId,
                'role' => $actorRole,
                'status_before' => $order->status,
                'status_after' => $order->status,
                'note' => $note,
                'schedule_snapshot_hash' => $snapshotHash,
                'schedule_snapshot' => $snapshotJson,
            ]);
        }

        $shipper = User::query()->find($shipperId);
        $shipper?->notify(new ShipperDeliveryScheduleUpdated($dateString, $orders->count(), $routeChanged));

        return true;
    }

    private function canonicalRoutePlan(array $plan): array
    {
        unset($plan['shipper_name']);

        $plan['routes'] = collect($plan['routes'] ?? [])->map(function (array $route): array {
            $route['orders'] = collect($route['orders'] ?? [])->map(function (array $order): array {
                unset($order['sequence'], $order['daily_sequence']);

                return $order;
            })->sortBy(fn (array $order) => (int) ($order['order_id'] ?? 0))->values()->all();

            return $route;
        })->values()->all();

        return $plan;
    }
}
