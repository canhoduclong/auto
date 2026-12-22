<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Models\ApprovalOrder;
use App\Models\ApprovalStep;
use App\Models\ApprovalWorkflow;
use App\Models\AccountingReconciliation;
use App\Models\Order;
use App\Models\OrderAdjustment;
use App\Models\Transaction;
use App\Models\User;
use Exception;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ApprovalService
{
    private function resolveActiveWorkflowForActivity(string $activity): ?ApprovalWorkflow
    {
        if ($activity === ApprovalWorkflow::ACTIVITY_ORDER_RETURN) {
            $workflow = ApprovalWorkflow::query()
                ->where('is_active', true)
                ->where('code', ApprovalWorkflow::ACTIVITY_ORDER_RETURN)
                ->with('steps')
                ->orderByDesc('id')
                ->first();

            if ($workflow) {
                return $workflow;
            }
        }

        return ApprovalWorkflow::query()
            ->where('is_active', true)
            ->where(function ($query) use ($activity): void {
                $query->whereJsonContains('applies_to', $activity)
                    ->orWhereNull('applies_to');
            })
            ->with('steps')
            ->orderByDesc('id')
            ->first();
    }

    private function leaderRoleSlugs(): array
    {
        return ['leader_sale', 'leader', 'sale_manager'];
    }

    private function managerRoleSlugs(): array
    {
        return ['manager_sale', 'manager', 'director'];
    }

    private function financeDepartmentHeadRoleSlugs(): array
    {
        return [
            'leader_sale',
            'leader',
            'sale_manager',
            'manager_sale',
            'manager',
            'manager_shipper',
            'procurement_manager',
            'warehouse',
            'package',
        ];
    }

    private function financeDirectorRoleSlugs(): array
    {
        return ['director'];
    }

    public function financeAccountingRoleSlugs(): array
    {
        return ['account', 'accountant', 'accounting'];
    }

    public function pendingAccountingAdjustments(): Collection
    {
        $withWorkflow = $this->pendingAdjustmentsForRoles($this->financeAccountingRoleSlugs());
        $withoutWorkflow = OrderAdjustment::query()
            ->where('status', OrderAdjustment::STATUS_PENDING_APPROVAL)
            ->whereDoesntHave('approvalSteps')
            ->whereHas('order', fn ($query) => $query->whereIn('status', [Order::STATUS_DELIVERED, Order::STATUS_COMPLETED]))
            ->with($this->adjustmentQueueRelations())->get();

        $pending = $withWorkflow->concat($withoutWorkflow);
        if (Schema::hasColumn('order_adjustments', 'weight_confirmed_by')) {
            $weightConfirmation = OrderAdjustment::query()
                ->where('status', OrderAdjustment::STATUS_APPROVED)->whereNull('weight_confirmed_by')
                ->with($this->adjustmentQueueRelations())->get()
                ->filter(fn (OrderAdjustment $adjustment) => $adjustment->requiresAccountingWeightConfirmation());
            $pending = $pending->concat($weightConfirmation);
        }

        return $pending->unique('id')->sortByDesc('submitted_at')->values();
    }

    /**
     * Hồ sơ mà bước Kế toán đã thực sự duyệt hoặc từ chối.
     * Giữ ApprovalOrder trên từng hồ sơ để giao diện hiển thị người xử lý,
     * thời gian và ghi chú mà không suy đoán từ trạng thái cuối của yêu cầu.
     */
    public function reviewedAccountingAdjustments(): Collection
    {
        $roleSlugs = $this->financeAccountingRoleSlugs();

        return ApprovalOrder::query()
            ->whereNotNull('order_adjustment_id')
            ->whereNotNull('approved_by')
            ->whereIn('status', ['approved', 'rejected'])
            ->whereHas('step', fn ($step) => $step->whereIn(DB::raw('LOWER(role_slug)'), $roleSlugs))
            ->with([
                'approver:id,name',
                'step:id,role_slug,step_order',
                'orderAdjustment' => fn ($adjustments) => $adjustments->with($this->adjustmentQueueRelations()),
            ])
            ->latest('approved_at')
            ->latest('id')
            ->get()
            ->map(function (ApprovalOrder $approval): ?OrderAdjustment {
                $adjustment = $approval->orderAdjustment;
                if (! $adjustment) {
                    return null;
                }

                $adjustment->setRelation('accountingReview', $approval);

                return $adjustment;
            })
            ->filter()
            ->unique('id')
            ->values();
    }

    public function pendingWarehouseAdjustments(): Collection
    {
        return $this->pendingAdjustmentsForRoles(['warehouse'])
            ->filter(fn (OrderAdjustment $adjustment) => $adjustment->requiresWarehouseConfirmation())
            ->values();
    }

    /**
     * Yêu cầu điều chỉnh đang chờ đúng cấp duyệt bán hàng mà người dùng đang mở.
     */
    public function pendingSalesAdjustmentApprovals(User $user, ?string $activeRole = null): Collection
    {
        $activeRole = strtolower(trim((string) $activeRole));

        if (in_array($activeRole, $this->leaderRoleSlugs(), true)
            && ($user->isAdmin() || $user->hasRole($this->leaderRoleSlugs()))) {
            return $this->pendingAdjustmentsForRoles($this->leaderRoleSlugs());
        }

        if (in_array($activeRole, $this->managerRoleSlugs(), true)
            && ($user->isAdmin() || $user->hasRole($this->managerRoleSlugs()))) {
            return $this->pendingAdjustmentsForRoles($this->managerRoleSlugs());
        }

        // Một số vai trò Sale/Leader dùng chung layout nên workspace có thể lưu
        // active_role = sale dù tài khoản thực tế có quyền duyệt Leader/Manager.
        $queues = collect();
        if ($user->hasRole($this->leaderRoleSlugs())) {
            $queues = $queues->concat(
                $this->pendingAdjustmentsForRoles($this->leaderRoleSlugs())
            );
        }
        if ($user->hasRole($this->managerRoleSlugs())) {
            $queues = $queues->concat(
                $this->pendingAdjustmentsForRoles($this->managerRoleSlugs())
            );
        }

        return $queues
            ->unique('id')
            ->sortByDesc(fn (OrderAdjustment $adjustment) => $adjustment->submitted_at?->timestamp ?? $adjustment->id)
            ->values();
    }

    public function leaderCanReviewAdjustment(User $leader, OrderAdjustment $adjustment): bool
    {
        return $leader->isAdmin() || $leader->hasRole($this->leaderRoleSlugs());
    }

    public function warehouseAdjustmentQueue(): Collection
    {
        $waitingForConfirmation = OrderAdjustment::query()
            ->where('status', OrderAdjustment::STATUS_APPROVED)
            ->where('warehouse_confirmation_status', 'pending')
            ->with($this->adjustmentQueueRelations())
            ->latest('submitted_at')
            ->get()
            ->filter(fn (OrderAdjustment $adjustment) => $adjustment->requiresWarehouseConfirmation())
            ->values();

        return $this->pendingWarehouseAdjustments()
            ->concat($waitingForConfirmation)
            ->unique('id')
            ->sortByDesc(fn (OrderAdjustment $adjustment) => $adjustment->submitted_at?->timestamp ?? 0)
            ->values();
    }

    private function pendingAdjustmentsForRoles(array $roleSlugs): Collection
    {
        $roleSlugs = array_values(array_unique(array_map('strtolower', $roleSlugs)));

        return OrderAdjustment::query()
            ->where('status', OrderAdjustment::STATUS_PENDING_APPROVAL)
            ->whereHas('approvalSteps', function ($query) use ($roleSlugs): void {
                $query->where('status', 'pending')
                    ->whereHas('step', fn ($step) => $step->whereIn(DB::raw('LOWER(role_slug)'), $roleSlugs));
            })
            ->with($this->adjustmentQueueRelations())
            ->latest('submitted_at')
            ->get()
            ->filter(function (OrderAdjustment $adjustment) use ($roleSlugs): bool {
                $currentStep = $adjustment->approvalSteps
                    ->where('status', 'pending')
                    ->sortBy(fn (ApprovalOrder $approval) => $approval->step?->step_order ?? PHP_INT_MAX)
                    ->first();

                return $currentStep?->step
                    && in_array(strtolower((string) $currentStep->step->role_slug), $roleSlugs, true);
            })
            ->values();
    }

    private function adjustmentQueueRelations(): array
    {
        return [
            'order:id,code,customer_id,user_id,status,daily_sequence,created_at,delivery_date,accounting_sales_import_batch_id',
            'order.customer:id,name',
            'order.user:id,name,short_name,team_id',
            'requester:id,name,team_id',
            'items.orderItem:id,product_id,product_variant_id,quantity,price,packed_quantity,packed_weight,is_priced_by_kg',
            'items.variant.product',
            'approvalSteps.step:id,role_slug,step_order',
        ];
    }

    private function financeApprovalRoleSlugs(): array
    {
        return array_merge($this->financeAccountingRoleSlugs(), $this->financeDirectorRoleSlugs());
    }

    private function approverRoleSlugs(): array
    {
        return array_merge($this->leaderRoleSlugs(), $this->managerRoleSlugs());
    }

    private function isApproverRole(?string $roleSlug): bool
    {
        return in_array(strtolower((string) $roleSlug), $this->approverRoleSlugs(), true);
    }

    private function mapPendingStatusByRole(?string $roleSlug): string
    {
        $role = strtolower((string) $roleSlug);

        return match (true) {
            in_array($role, $this->leaderRoleSlugs(), true) => 'pending_leader_approval',
            in_array($role, $this->managerRoleSlugs(), true) => 'pending_manager_approval',
            default => OrderStatus::Pending->value,
        };
    }

    public function initOrderApproval(Order $order, string $activity = ApprovalWorkflow::ACTIVITY_ORDER_CREATE): void
    {
        DB::transaction(function () use ($order, $activity): void {
            $workflow = $this->resolveActiveWorkflowForActivity($activity);

            if (! $workflow || $workflow->steps->isEmpty()) {
                $order->update(['status' => OrderStatus::Approved->value]);

                return;
            }

            $sortedSteps = $workflow->steps
                ->sortBy('step_order')
                ->values();

            // Legacy role workflows retain the leader and manager stages.
            $leaderStep = $sortedSteps->first(fn ($step) => in_array(strtolower((string) $step->role_slug), $this->leaderRoleSlugs(), true));
            $managerStep = $sortedSteps->first(fn ($step) => in_array(strtolower((string) $step->role_slug), $this->managerRoleSlugs(), true));

            $approverSteps = collect([$leaderStep, $managerStep])->filter()->values();

            if ($activity === ApprovalWorkflow::ACTIVITY_ORDER_CREATE && $sortedSteps->first()->assigned_user_id) {
                $approverSteps = $sortedSteps;
            }
            if ($approverSteps->isEmpty()) {
                $order->update(['status' => OrderStatus::Approved->value]);

                return;
            }

            foreach ($approverSteps as $step) {
                ApprovalOrder::updateOrCreate(
                    [
                        'order_id' => $order->id,
                        'order_adjustment_id' => null,
                        'approval_step_id' => $step->id,
                    ],
                    [
                        'status' => 'pending',
                    ]
                );
            }

            $firstStep = $approverSteps->first();
            $order->update(['status' => $this->mapPendingStatusByRole($firstStep?->role_slug)]);
        });

        app(OrderNotificationService::class)->notifySubmitted($order->fresh());
        if ($activity === ApprovalWorkflow::ACTIVITY_ORDER_CREATE) {
            app(OrderAutoApprovalService::class)->processOrder($order);
        }
    }

    public function activeOrderSteps(Order $order): Collection
    {
        $steps = ApprovalOrder::query()
            ->where('approval_orders.order_id', $order->id)
            ->whereNull('approval_orders.order_adjustment_id')
            ->where('approval_orders.status', 'pending')
            ->join('approval_steps as aps', 'aps.id', '=', 'approval_orders.approval_step_id')
            ->whereIn(DB::raw('LOWER(aps.role_slug)'), [...$this->approverRoleSlugs(), 'assigned_user'])
            ->orderBy('aps.step_order')->with('step')->get(['approval_orders.*']);

        $first = $steps->first()?->step;
        if ($first?->approval_level !== null) {
            return $steps->where('step.approval_level', $first->approval_level)->values();
        }

        return $first?->parallel ? $steps : $steps->take(1);
    }

    public function getCurrentPendingStep(Order $order, ?User $actor = null): ?ApprovalOrder
    {
        if (!$order->awaitsOrderApproval()) {
            return null;
        }

        return $this->activeOrderSteps($order)->first(fn ($approval) => ! $actor
            || $approval->step->role_slug !== 'assigned_user'
            || (int) $approval->step->assigned_user_id === (int) $actor->id);
    }

    public function canApproveCurrentStep(Order $order, User $user): bool
    {
        if (!$order->awaitsOrderApproval()) {
            return false;
        }

        $isAccounted = $order->relationLoaded('accountingReconciliation')
            ? $order->accountingReconciliation?->status === AccountingReconciliation::STATUS_CONFIRMED
            : $order->accountingReconciliation()
                ->where('status', AccountingReconciliation::STATUS_CONFIRMED)
                ->exists();

        // A legacy pending approval row must never reopen an order after
        // accounting has confirmed revenue.
        if ($isAccounted) {
            return false;
        }

        $current = $this->getCurrentPendingStep($order, $user);

        if (! $current?->step) {
            return false;
        }

        $requiredRole = strtolower((string) $current->step->role_slug);
        if ($requiredRole === 'assigned_user') {
            return $user->exists && (int) $current->step->assigned_user_id === (int) $user->id;
        }
        $acceptedRoles = match (true) {
            in_array($requiredRole, $this->leaderRoleSlugs(), true) => $this->leaderRoleSlugs(),
            in_array($requiredRole, $this->managerRoleSlugs(), true) => $this->managerRoleSlugs(),
            in_array($requiredRole, $this->financeAccountingRoleSlugs(), true) => $this->financeAccountingRoleSlugs(),
            default => [$requiredRole],
        };

        return $user->roles->contains(
            fn ($role) => in_array(strtolower((string) $role->name), $acceptedRoles, true)
        );
    }

    public function canApproveCurrentRole(User $user, string $requiredRole): bool
    {
        return $user->roles->contains(
            fn ($role) => strtolower((string) $role->name) === strtolower($requiredRole)
        );
    }

    public function approve(Order $order, User $user, ?string $note = null): void
    {
        DB::transaction(function () use ($order, $user, $note) {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            $this->approveLocked($locked, $user, $note);
        });
        $order->refresh();
    }

    private function approveLocked(Order $order, User $user, ?string $note): void
    {
        $step = $this->getCurrentPendingStep($order, $user);

        if (! $step) {
            throw new Exception('Không tìm thấy bước duyệt đang chờ xử lý.');
        }

        if (! $this->canApproveCurrentStep($order, $user)) {
            throw new Exception('Bạn không có quyền duyệt bước hiện tại.');
        }

        $step->update([
            'approved_by' => $user->id,
            'approved_at' => now(),
            'status' => 'approved',
            'note' => $note,
        ]);

        if ($step->step->any_approver && $step->step->approval_level !== null) {
            // The order lock serializes simultaneous approvals of the same level.
            $order->approvals()->where('status', 'pending')
                ->whereHas('step', fn ($q) => $q->where('approval_flow_id', $step->step->approval_flow_id)
                    ->where('approval_level', $step->step->approval_level))
                ->update(['status' => 'skipped', 'note' => 'Đã đủ một người duyệt trong cấp.']);
        }

        $hasPending = $order->approvals()
            ->where('status', 'pending')
            ->whereHas('step', function ($q) {
                $q->whereIn(DB::raw('LOWER(role_slug)'), [...$this->approverRoleSlugs(), 'assigned_user']);
            })
            ->exists();
        if (! $hasPending) {
            $order->update(['status' => OrderStatus::Approved->value]);

            if ((bool) ($order->is_return_order ?? false)) {
                return;
            }

            if ($order->warehouse_id) {
                $warehouse = $order->warehouse;
                if ($warehouse) {
                    foreach ($warehouse->users as $wUser) {
                        if ($wUser->hasRole('warehouse') || $wUser->hasRole('package')) {
                            $wUser->notify(new \App\Notifications\WarehouseNewOrderApproved($order));
                        }
                    }
                }
            } else {
                $wUsers = \App\Models\User::whereHas('roles', function ($q) {
                    $q->whereIn('name', ['warehouse', 'package']);
                })->get();
                foreach ($wUsers as $wUser) {
                    $wUser->notify(new \App\Notifications\WarehouseNewOrderApproved($order));
                }
            }

            if ($user->hasRole($this->managerRoleSlugs())) {
                app(OrderNotificationService::class)->notifyApproved($order, $user);
            }

            return;
        }

        $active = $this->activeOrderSteps($order);
        $nextPending = $active->first();
        $order->update(['status' => $this->mapPendingStatusByRole($nextPending?->step?->role_slug)]);
        if ($nextPending?->step?->assigned_user_id && ($nextPending->step->approval_level !== null
            ? $step->step->approval_level !== $nextPending->step->approval_level
            : ! $nextPending->step->parallel)) {
            app(OrderNotificationService::class)->notifyAssigned($order, $active);
        }
    }

    public function reject(Order $order, User $user, ?string $note = null): void
    {
        DB::transaction(function () use ($order, $user, $note) {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            $this->rejectLocked($locked, $user, $note);
        });
        $order->refresh();
    }

    private function rejectLocked(Order $order, User $user, ?string $note): void
    {
        $step = $this->getCurrentPendingStep($order, $user);

        if (! $step) {
            throw new Exception('Không tìm thấy bước duyệt đang chờ xử lý.');
        }

        if (! $this->canApproveCurrentStep($order, $user)) {
            throw new Exception('Bạn không có quyền từ chối bước hiện tại.');
        }

        $step->update([
            'approved_by' => $user->id,
            'approved_at' => now(),
            'status' => 'rejected',
            'note' => $note,
        ]);

        $order->approvals()
            ->where('status', 'pending')
            ->where('id', '!=', $step->id)
            ->whereHas('step', function ($q) {
                $q->whereIn(DB::raw('LOWER(role_slug)'), [...$this->approverRoleSlugs(), 'assigned_user']);
            })
            ->update([
                'status' => 'rejected',
                'note' => 'Tự động kết thúc do đơn đã bị từ chối ở bước trước.',
            ]);

        $order->update(['status' => OrderStatus::Rejected->value]);
    }

    // ─── Order Adjustment Approval ───────────────────────────────────────────

    public function initAdjustmentApproval(OrderAdjustment $adjustment): bool
    {
        $workflow = $this->resolveActiveWorkflowForActivity(ApprovalWorkflow::ACTIVITY_ORDER_ADJUSTMENT_REQUEST);

        if (! $workflow || $workflow->steps->isEmpty()) {
            return false; // no workflow configured → caller handles fallback
        }

        $sortedSteps = $workflow->steps->sortBy('step_order')->values();
        $order = $adjustment->order;
        $status = (string) $order?->status;

        $prePickupStatuses = [
            Order::STATUS_PACKING,
            Order::STATUS_PACKED,
            Order::STATUS_READY_TO_SHIP,
            'picking',
        ];

        if (in_array($status, $prePickupStatuses, true)) {
            $sortedSteps = $sortedSteps->filter(
                fn ($step) => strtolower((string) $step->role_slug) === 'warehouse'
            )->values();
        } elseif (in_array($status, [Order::STATUS_DELIVERED, Order::STATUS_COMPLETED], true)) {
            $sortedSteps = $sortedSteps->filter(fn ($step) => in_array(
                strtolower((string) $step->role_slug),
                array_merge($this->financeAccountingRoleSlugs(), ['warehouse']),
                true
            ))->values();
        } elseif ($adjustment->routing_target === 'warehouse') {
            $sortedSteps = $sortedSteps->filter(
                fn ($step) => strtolower((string) $step->role_slug) === 'warehouse'
            )->values();
        } elseif ($adjustment->routing_target === 'accounting') {
            $roles = $this->financeAccountingRoleSlugs();
            if ($adjustment->requiresWarehouseConfirmation()) {
                $roles[] = 'warehouse';
            }
            $sortedSteps = $sortedSteps->filter(fn ($step) => in_array(
                strtolower((string) $step->role_slug),
                $roles,
                true
            ))->values();
        }

        if ($sortedSteps->isEmpty()) {
            return false;
        }

        DB::transaction(function () use ($adjustment, $sortedSteps): void {
            // Clear any old steps for this adjustment
            ApprovalOrder::where('order_adjustment_id', $adjustment->id)->delete();

            foreach ($sortedSteps as $step) {
                ApprovalOrder::create([
                    'order_id' => $adjustment->order_id,
                    'order_adjustment_id' => $adjustment->id,
                    'approval_step_id' => $step->id,
                    'status' => 'pending',
                ]);
            }

            $this->skipUnneededWarehouseAdjustmentSteps($adjustment);
        });

        return true;
    }

    public function getCurrentPendingAdjustmentStep(OrderAdjustment $adjustment): ?ApprovalOrder
    {
        return ApprovalOrder::query()
            ->where('order_adjustment_id', $adjustment->id)
            ->where('status', 'pending')
            ->with('step')
            ->join('approval_steps as aps', 'aps.id', '=', 'approval_orders.approval_step_id')
            ->orderBy('aps.step_order')
            ->select('approval_orders.*')
            ->first();
    }

    public function canApproveAdjustmentStep(OrderAdjustment $adjustment, User $user): bool
    {
        if ($user->hasRole('admin')) {
            return true;
        }

        $current = $this->getCurrentPendingAdjustmentStep($adjustment);

        if (! $current?->step) {
            return false;
        }

        $requiredRole = strtolower((string) $current->step->role_slug);
        $acceptedRoles = match (true) {
            in_array($requiredRole, $this->leaderRoleSlugs(), true) => $this->leaderRoleSlugs(),
            in_array($requiredRole, $this->managerRoleSlugs(), true) => $this->managerRoleSlugs(),
            in_array($requiredRole, $this->financeAccountingRoleSlugs(), true) => $this->financeAccountingRoleSlugs(),
            default => [$requiredRole],
        };

        return $user->roles->contains(
            fn ($role) => in_array(strtolower((string) $role->name), $acceptedRoles, true)
        );
    }

    public function approveAdjustmentStep(OrderAdjustment $adjustment, User $user, ?string $note = null): bool
    {
        $step = $this->getCurrentPendingAdjustmentStep($adjustment);

        if (! $step) {
            throw new Exception('Không tìm thấy bước duyệt đang chờ xử lý.');
        }

        if (! $this->canApproveAdjustmentStep($adjustment, $user)) {
            throw new Exception('Bạn không có quyền duyệt bước hiện tại.');
        }

        $step->update([
            'approved_by' => $user->id,
            'approved_at' => now(),
            'status' => 'approved',
            'note' => $note,
        ]);

        $this->skipUnneededWarehouseAdjustmentSteps($adjustment);

        $hasPending = ApprovalOrder::where('order_adjustment_id', $adjustment->id)
            ->where('status', 'pending')
            ->exists();

        return ! $hasPending; // returns true when all steps approved (adjustment can proceed)
    }

    private function skipUnneededWarehouseAdjustmentSteps(OrderAdjustment $adjustment): int
    {
        if ($adjustment->requiresWarehouseConfirmation()) {
            return 0;
        }

        $skipped = ApprovalOrder::query()
            ->where('order_adjustment_id', $adjustment->id)
            ->where('status', 'pending')
            ->whereHas('step', fn ($query) => $query->whereRaw('LOWER(role_slug) = ?', ['warehouse']))
            ->update([
                'status' => 'approved',
                'approved_at' => now(),
                'note' => 'Tự động bỏ qua: yêu cầu không thay đổi số lượng hoặc loại hàng.',
            ]);

        $adjustment->update(['warehouse_confirmation_status' => 'not_required']);

        return $skipped;
    }

    public function rejectAdjustmentStep(OrderAdjustment $adjustment, User $user, ?string $note = null): void
    {
        $step = $this->getCurrentPendingAdjustmentStep($adjustment);

        if (! $step) {
            throw new Exception('Không tìm thấy bước duyệt đang chờ xử lý.');
        }

        if (! $this->canApproveAdjustmentStep($adjustment, $user)) {
            throw new Exception('Bạn không có quyền từ chối bước hiện tại.');
        }

        $step->update([
            'approved_by' => $user->id,
            'approved_at' => now(),
            'status' => 'rejected',
            'note' => $note,
        ]);

        // Cancel remaining pending steps
        ApprovalOrder::where('order_adjustment_id', $adjustment->id)
            ->where('status', 'pending')
            ->where('id', '!=', $step->id)
            ->update([
                'status' => 'rejected',
                'note' => 'Tự động kết thúc do yêu cầu đã bị từ chối ở bước trước.',
            ]);
    }

    // ─── Transaction Approval ─────────────────────────────────────────────────

    public function initTransactionApproval(Transaction $transaction): bool
    {
        $workflow = $this->resolveActiveWorkflowForActivity(ApprovalWorkflow::ACTIVITY_TRANSACTION_CREATE);

        if (! $workflow || $workflow->steps->isEmpty()) {
            return false;
        }

        $sortedSteps = $this->resolveFinanceTransactionSteps($workflow);

        DB::transaction(function () use ($transaction, $sortedSteps): void {
            ApprovalOrder::where('transaction_id', $transaction->id)->delete();

            foreach ($sortedSteps as $step) {
                ApprovalOrder::create([
                    'order_id' => $transaction->order_id ?: null,
                    'transaction_id' => $transaction->id,
                    'approval_step_id' => $step->id,
                    'status' => 'pending',
                ]);
            }
        });

        return true;
    }

    public function ensureTransactionApprovalFlow(Transaction $transaction): bool
    {
        $workflow = $this->resolveActiveWorkflowForActivity(ApprovalWorkflow::ACTIVITY_TRANSACTION_CREATE);

        if (! $workflow || $workflow->steps->isEmpty()) {
            return false;
        }

        $sortedSteps = $this->resolveFinanceTransactionSteps($workflow);

        DB::transaction(function () use ($transaction, $sortedSteps): void {
            ApprovalOrder::query()
                ->where('transaction_id', $transaction->id)
                ->where('status', 'pending')
                ->whereHas('step', function ($query): void {
                    $query->whereNotIn(DB::raw('LOWER(role_slug)'), $this->financeApprovalRoleSlugs());
                })
                ->delete();

            foreach ($sortedSteps as $step) {
                ApprovalOrder::firstOrCreate(
                    [
                        'transaction_id' => $transaction->id,
                        'approval_step_id' => $step->id,
                    ],
                    [
                        'order_id' => $transaction->order_id ?: null,
                        'status' => 'pending',
                    ]
                );
            }
        });

        return true;
    }

    private function resolveFinanceTransactionSteps(ApprovalWorkflow $workflow)
    {
        $workflow->loadMissing('steps');
        $sortedSteps = $this->ensureFinanceTransactionWorkflowSteps($workflow);

        $financeSteps = collect([
            $sortedSteps->first(fn ($step) => in_array(strtolower((string) $step->role_slug), $this->financeAccountingRoleSlugs(), true)),
            $sortedSteps->first(fn ($step) => in_array(strtolower((string) $step->role_slug), $this->financeDirectorRoleSlugs(), true)),
        ])->filter()->unique('id')->values();

        return $financeSteps->isNotEmpty()
            ? $financeSteps
            : $sortedSteps;
    }

    private function ensureFinanceTransactionWorkflowSteps(ApprovalWorkflow $workflow)
    {
        $steps = $workflow->steps->sortBy('step_order')->values();
        $maxOrder = (int) $steps->max('step_order');

        $requiredStages = [
            ['roles' => $this->financeAccountingRoleSlugs(), 'fallback' => 'accountant'],
            ['roles' => $this->financeDirectorRoleSlugs(), 'fallback' => 'Director'],
        ];

        foreach ($requiredStages as $stage) {
            $exists = $steps->contains(fn ($step) => in_array(strtolower((string) $step->role_slug), $stage['roles'], true));

            if ($exists) {
                continue;
            }

            $steps->push(ApprovalStep::create([
                'approval_flow_id' => $workflow->id,
                'step_order' => ++$maxOrder,
                'role_slug' => $stage['fallback'],
                'can_skip' => false,
            ]));
        }

        return $steps->sortBy('step_order')->values();
    }

    public function getCurrentPendingTransactionStep(Transaction $transaction): ?ApprovalOrder
    {
        $directorRoles = implode("','", $this->financeDirectorRoleSlugs());
        $accountingRoles = implode("','", $this->financeAccountingRoleSlugs());

        return ApprovalOrder::query()
            ->where('transaction_id', $transaction->id)
            ->where('status', 'pending')
            ->with('step')
            ->join('approval_steps as aps', 'aps.id', '=', 'approval_orders.approval_step_id')
            ->orderByRaw("
                CASE
                    WHEN LOWER(aps.role_slug) IN ('{$accountingRoles}') THEN 10
                    WHEN LOWER(aps.role_slug) IN ('{$directorRoles}') THEN 20
                    ELSE 90
                END
            ")
            ->orderBy('aps.step_order')
            ->select('approval_orders.*')
            ->first();
    }

    public function canApproveTransactionStep(Transaction $transaction, User $user): bool
    {
        if ($user->hasRole('admin')) {
            return true;
        }

        $current = $this->getCurrentPendingTransactionStep($transaction);

        if (! $current?->step) {
            return false;
        }

        $requiredRole = strtolower((string) $current->step->role_slug);

        return $user->roles->contains(fn ($role) => strtolower((string) $role->name) === $requiredRole);
    }

    public function approveTransactionStep(Transaction $transaction, User $user, ?string $note = null): bool
    {
        $step = $this->getCurrentPendingTransactionStep($transaction);

        if (! $step) {
            throw new Exception('Không tìm thấy bước duyệt đang chờ xử lý.');
        }

        if (! $this->canApproveTransactionStep($transaction, $user)) {
            throw new Exception('Bạn không có quyền duyệt bước hiện tại.');
        }

        $step->update([
            'approved_by' => $user->id,
            'approved_at' => now(),
            'status' => 'approved',
            'note' => $note,
        ]);

        $hasPending = ApprovalOrder::where('transaction_id', $transaction->id)
            ->where('status', 'pending')
            ->whereHas('step', function ($query): void {
                $query->whereIn(DB::raw('LOWER(role_slug)'), $this->financeApprovalRoleSlugs());
            })
            ->exists();

        return ! $hasPending;
    }

    public function rejectTransactionStep(Transaction $transaction, User $user, string $note): void
    {
        $step = $this->getCurrentPendingTransactionStep($transaction);

        if (! $step) {
            throw new Exception('Không tìm thấy bước duyệt đang chờ xử lý.');
        }

        if (! $this->canApproveTransactionStep($transaction, $user)) {
            throw new Exception('Bạn không có quyền từ chối bước hiện tại.');
        }

        $step->update([
            'approved_by' => $user->id,
            'approved_at' => now(),
            'status' => 'rejected',
            'note' => $note,
        ]);

        ApprovalOrder::where('transaction_id', $transaction->id)
            ->where('status', 'pending')
            ->where('id', '!=', $step->id)
            ->update([
                'status' => 'rejected',
                'note' => 'Tự động kết thúc do giao dịch đã bị từ chối ở bước trước.',
            ]);
    }

    // ══════════════════════════════════════════════════════════════════
    //  TASK ASSIGNMENT
    // ══════════════════════════════════════════════════════════════════

    /**
     * Create approval_orders rows for a task.
     * Returns false when no active workflow exists for task_assignment.
     */
    public function initTaskApproval(\App\Models\TaskAssignment $task): bool
    {
        $workflow = $task->work_kind
            ? ApprovalWorkflow::with('steps')->where('is_active',true)->find($task->approval_flow_id)
            : $this->resolveActiveWorkflowForActivity(ApprovalWorkflow::ACTIVITY_TASK_ASSIGNMENT);

        if (! $workflow || $workflow->steps->isEmpty()) {
            // No workflow — mark as in_progress immediately
            $task->update(['status' => 'in_progress']);

            return false;
        }

        if ($task->approval_flow_id === null) {
            $task->update(['approval_flow_id' => $workflow->id]);
        }

        foreach ($workflow->steps as $step) {
            ApprovalOrder::create([
                'task_id' => $task->id,
                'approval_step_id' => $step->id,
                'status' => 'pending',
            ]);
        }

        $task->update(['status' => 'in_progress']);

        return true;
    }

    public function getCurrentPendingTaskStep(\App\Models\TaskAssignment $task): ?ApprovalOrder
    {
        if (in_array($task->status, ['done','cancelled'], true)) return null;
        return ApprovalOrder::where('task_id', $task->id)
            ->where('status', 'pending')
            ->with('step')
            ->orderByRaw('(SELECT step_order FROM approval_steps WHERE id = approval_step_id)')
            ->first();
    }

    public function canApproveTaskStep(\App\Models\TaskAssignment $task, User $user): bool
    {
        $step = $this->getCurrentPendingTaskStep($task);
        if (! $step) {
            return false;
        }

        $roleSlug = $step->step?->role_slug;
        if (! $roleSlug) {
            return false;
        }

        return $user->hasRole($roleSlug) || $user->hasRole('admin');
    }

    /**
     * Approve the current pending step.
     * Returns true when all steps are done (task completed).
     */
    public function approveTaskStep(\App\Models\TaskAssignment $task, User $user, ?string $note = null): bool
    {
        $step = $this->getCurrentPendingTaskStep($task);

        if (! $step || ! $this->canApproveTaskStep($task, $user)) {
            throw new Exception('Bạn không có quyền phê duyệt bước hiện tại.');
        }

        $step->update([
            'approved_by' => $user->id,
            'approved_at' => now(),
            'status' => 'approved',
            'note' => $note,
        ]);

        $remaining = ApprovalOrder::where('task_id', $task->id)->where('status', 'pending')->count();

        if ($remaining === 0) {
            $allAssigneesCompleted = $task->assignees()
                ->where('status', '!=', 'completed')
                ->doesntExist();

            if ($task->work_kind && !$allAssigneesCompleted) {
                $task->update(['status' => $task->assignees()->whereNotNull('started_at')->exists() ? 'processing' : 'pending']);
                return true;
            }
            $task->update([
                'status' => $allAssigneesCompleted
                    ? \App\Models\TaskAssignment::STATUS_COMPLETED
                    : \App\Models\TaskAssignment::STATUS_PROCESSING,
                'completed_at' => $allAssigneesCompleted ? now() : null,
            ]);

            return true;
        }

        return false;
    }

    public function rejectTaskStep(\App\Models\TaskAssignment $task, User $user, string $note): void
    {
        $step = $this->getCurrentPendingTaskStep($task);

        if (! $step || ! $this->canApproveTaskStep($task, $user)) {
            throw new Exception('Bạn không có quyền từ chối bước hiện tại.');
        }

        $step->update([
            'approved_by' => $user->id,
            'approved_at' => now(),
            'status' => 'rejected',
            'note' => $note,
        ]);

        ApprovalOrder::where('task_id', $task->id)
            ->where('status', 'pending')
            ->where('id', '!=', $step->id)
            ->update([
                'status' => 'rejected',
                'note' => 'Tu dong ket thuc do cong viec bi tu choi o buoc truoc.',
            ]);

        $task->update([
            'status' => \App\Models\TaskAssignment::STATUS_REJECTED,
            'reject_reason' => $note,
        ]);
    }
}
