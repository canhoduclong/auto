<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\OrderAdjustment;
use App\Models\OrderAdjustmentItem;
use App\Models\OrderReturn;
use App\Models\ProductVariant;
use App\Models\ReturnItem;
use App\Models\Setting;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ApprovalService;
use App\Services\OrderAutoApprovalService;
use App\Services\OrderFeeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class OrderAdjustmentController extends Controller
{
    protected $settings;

    public function __construct()
    {
        $this->settings = Cache::remember('settings', 60, function () {
            return Setting::all()->keyBy('key');
        });
    }

    public function index(Request $request): View
    {
        $user = $request->user();
        abort_unless($user, 403);
        abort_unless($user->canManageOrderAdjustments(), 403, 'Chỉ Leader hoặc Manager được truy cập Fix số liệu.');

        $managerRoles = ['manager', 'manager_sale', 'director'];
        $leaderRoles = ['leader', 'leader_sale', 'sale_manager'];
        $isAdminOrManager = $user->hasRole('admin') || $user->hasRole($managerRoles);
        $isLeader = $user->hasRole($leaderRoles);
        $status = (string) $request->input('status', OrderAdjustment::STATUS_PENDING_APPROVAL);
        $keyword = trim((string) $request->input('keyword', ''));

        $query = OrderAdjustment::query()
            ->with([
                'order.customer:id,name,customer_code',
                'order.user:id,name,team_id',
                'requester:id,name',
                'items.variant.product:id,name',
                'approvalSteps.step:id,role_slug,step_order',
                'approvalSteps.approver:id,name',
            ])
            ->whereHas('order', fn ($orderQuery) => $orderQuery->whereIn('status', Order::ADJUSTMENT_REQUESTABLE_STATUSES));

        if (! $isAdminOrManager) {
            if ($isLeader) {
                $query->whereHas('order', function ($orderQuery) use ($user): void {
                    $orderQuery->where(function ($scope) use ($user): void {
                        $scope->where('user_id', $user->id);
                        if ((int) ($user->team_id ?? 0) > 0) {
                            $scope->orWhereHas('user', fn ($saleQuery) => $saleQuery->where('team_id', $user->team_id));
                        }
                    });
                });
            } else {
                $query->where('requested_by', $user->id);
            }
        }

        if ($status !== '' && in_array($status, [
            OrderAdjustment::STATUS_DRAFT,
            OrderAdjustment::STATUS_PENDING_APPROVAL,
            OrderAdjustment::STATUS_APPROVED,
            OrderAdjustment::STATUS_REJECTED,
            OrderAdjustment::STATUS_COMPLETED,
        ], true)) {
            $query->where('status', $status);
        }

        if ($keyword !== '') {
            $query->where(function ($scope) use ($keyword): void {
                $scope->where('id', $keyword)
                    ->orWhereHas('order', function ($orderQuery) use ($keyword): void {
                        $orderQuery->where('code', 'like', "%{$keyword}%")
                            ->orWhereHas('customer', fn ($customerQuery) => $customerQuery->where('name', 'like', "%{$keyword}%"));
                    });
            });
        }

        $adjustments = $query
            ->latest('submitted_at')
            ->latest('id')
            ->paginate(20)
            ->appends($request->query());

        $approvalService = app(ApprovalService::class);
        $currentSteps = [];
        $canApproveByAdjustment = [];
        foreach ($adjustments as $adjustment) {
            $currentSteps[$adjustment->id] = $approvalService->getCurrentPendingAdjustmentStep($adjustment);
            $canApproveByAdjustment[$adjustment->id] = $adjustment->status === OrderAdjustment::STATUS_PENDING_APPROVAL
                && ($user->hasRole('admin') || $approvalService->canApproveAdjustmentStep($adjustment, $user));
        }

        return view('site.orders.adjustments.index', [
            'adjustments' => $adjustments,
            'currentSteps' => $currentSteps,
            'canApproveByAdjustment' => $canApproveByAdjustment,
            'status' => $status,
            'keyword' => $keyword,
            'settings' => $this->settings,
        ]);
    }

    public function create(Request $request, Order $order): View|JsonResponse
    {
        $this->authorizeCreate($order);
        $settings = $this->settings;
        $order->load([
            'customer.addresses',
            'items.product.avatar.media',
            'items.variant.avatar.media',
            'items.variant.product',
            'additionalFees',
        ]);
        $warehouses = Warehouse::query()->orderBy('name')->get();
        $feeService = app(OrderFeeService::class);
        $feeTypes = $feeService->availableTypesForOrder($order);
        $feeStates = $feeTypes->mapWithKeys(fn ($type): array => [$type->id => $feeService->currentState($order, $type)]);

        $viewData = [
            'order' => $order,
            'warehouses' => $warehouses,
            'feeTypes' => $feeTypes,
            'feeStates' => $feeStates,
            'settings' => $settings,
        ];

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'html' => view('site.orders.adjustments._inline_form', $viewData)->render(),
            ]);
        }

        return view('site.orders.adjustments.create', $viewData);
    }

    public function store(Request $request, Order $order): RedirectResponse|JsonResponse
    {
        $this->authorizeCreate($order);

        $data = $request->validate([
            'action' => 'required|in:draft,submit',
            'adjustment_note' => 'nullable|string|max:5000',
            'routing_target' => 'nullable|in:warehouse,accounting',
            'recipient_name' => 'nullable|string|max:255',
            'recipient_phone' => 'nullable|string|max:50',
            'delivery_time' => 'nullable|string|max:255',
            'fees' => 'nullable|array',
            'fees.*.type_id' => 'required_with:fees|integer|exists:order_fee_types,id',
            'fees.*.enabled' => 'nullable|boolean',
            'fees.*.value' => 'nullable|numeric|min:0|max:999999999999.99',
            'return_warehouse_id' => 'nullable|exists:warehouses,id',
            'items' => 'required|array|min:1',
            'items.*.order_item_id' => 'nullable|required_without:items.*.product_variant_id|exists:order_items,id',
            'items.*.product_variant_id' => 'nullable|required_without:items.*.order_item_id|exists:product_variants,id',
            'items.*.adjusted_quantity' => 'required|integer|min:0',
            'items.*.adjusted_price' => 'required|numeric|min:0',
            'items.*.adjusted_weight' => 'nullable|numeric|min:0|max:999999999.999',
            'items.*.note' => 'nullable|string|max:1000',
            'evidence_images' => 'nullable|array|max:8',
            'evidence_images.*' => 'image|max:5120',
        ]);

        $order->load(['items.variant.product', 'additionalFees']);
        $feeService = app(OrderFeeService::class);
        $feeTypes = $feeService->availableTypesForOrder($order);
        $submittedFeeIds = collect(array_keys($data['fees'] ?? []))->map(fn ($id): int => (int) $id);
        if ($submittedFeeIds->diff($feeTypes->pluck('id'))->isNotEmpty()) {
            throw ValidationException::withMessages(['fees' => 'Có loại phí không còn được phép sử dụng.']);
        }
        foreach ($feeTypes as $feeType) {
            $submittedValue = (float) data_get($data, 'fees.'.$feeType->id.'.value', 0);
            if ($feeType->code !== 'vat' && $feeType->calculation_type === 'percent' && $submittedValue > 100) {
                throw ValidationException::withMessages(['fees.'.$feeType->id.'.value' => 'Phí tính theo phần trăm không được vượt quá 100%.']);
            }
        }
        $feeChanges = $feeService->prepareChanges($order, $feeTypes, $data['fees'] ?? []);
        $orderChanges = collect(['recipient_name', 'recipient_phone', 'delivery_time'])
            ->mapWithKeys(function (string $field) use ($data, $order): array {
                if (! array_key_exists($field, $data)) {
                    return [];
                }

                $original = trim((string) ($order->{$field} ?? ''));
                $adjusted = trim((string) ($data[$field] ?? ''));

                return $original === $adjusted ? [] : [$field => compact('original', 'adjusted')];
            })
            ->all();
        $orderItems = $order->items->keyBy('id');
        $newVariantIds = collect($data['items'])
            ->filter(fn (array $itemData): bool => empty($itemData['order_item_id']))
            ->pluck('product_variant_id')
            ->filter()
            ->map(fn ($id): int => (int) $id)
            ->values();
        $newVariants = ProductVariant::query()
            ->with('product')
            ->whereIn('id', $newVariantIds->unique()->all())
            ->where('status', true)
            ->whereHas('product', fn ($query) => $query->where('status', true))
            ->get()
            ->keyBy('id');

        $requiresReturn = false;
        $requiresWarehouse = false;
        $preparedItems = [];
        $seenNewVariantIds = [];
        foreach ($data['items'] as $itemData) {
            $orderItemId = (int) ($itemData['order_item_id'] ?? 0);
            $orderItem = $orderItemId > 0 ? $orderItems->get($orderItemId) : null;

            if ($orderItemId > 0 && ! $orderItem) {
                throw ValidationException::withMessages(['items' => 'Có sản phẩm không thuộc đơn gốc.']);
            }

            if (! $orderItem) {
                $variantId = (int) ($itemData['product_variant_id'] ?? 0);
                $variant = $newVariants->get($variantId);
                if (! $variant) {
                    throw ValidationException::withMessages(['items' => 'Loại hàng thêm mới không tồn tại hoặc đã ngừng sử dụng.']);
                }
                if ($order->items->contains(fn ($existingItem): bool => (int) $existingItem->product_variant_id === $variantId)) {
                    throw ValidationException::withMessages(['items' => 'Loại hàng này đã có trong đơn. Hãy điều chỉnh số lượng ở dòng hiện có.']);
                }
                if (in_array($variantId, $seenNewVariantIds, true)) {
                    throw ValidationException::withMessages(['items' => 'Không thể thêm trùng một loại hàng mới trong cùng yêu cầu.']);
                }
                if ((int) $itemData['adjusted_quantity'] <= 0) {
                    throw ValidationException::withMessages(['items' => 'Số lượng hàng thêm mới phải lớn hơn 0.']);
                }

                $seenNewVariantIds[] = $variantId;
                $requiresWarehouse = true;
                if ($variant->effective_priced_by_kg && ! isset($itemData['adjusted_weight'])) {
                    throw ValidationException::withMessages(['items' => 'Nhập khối lượng điều chỉnh cho hàng tính theo kg được thêm vào đơn.']);
                }
                $preparedItems[] = [
                    'order_item_id' => null,
                    'product_id' => (int) $variant->product_id,
                    'product_variant_id' => $variantId,
                    'original_quantity' => 0,
                    'adjusted_quantity' => (int) $itemData['adjusted_quantity'],
                    'original_price' => 0,
                    'adjusted_price' => (float) $itemData['adjusted_price'],
                    'original_weight' => 0,
                    'adjusted_weight' => isset($itemData['adjusted_weight'])
                        ? (float) $itemData['adjusted_weight']
                        : null,
                    'note' => $itemData['note'] ?? 'Bổ sung hàng thiếu trong đơn',
                ];

                continue;
            }

            if ((int) $itemData['adjusted_quantity'] < (int) ($orderItem->quantity ?? 0)) {
                $requiresReturn = true;
            }

            if ((int) $itemData['adjusted_quantity'] !== (int) ($orderItem->quantity ?? 0)) {
                $requiresWarehouse = true;
            }

            $originalWeight = $orderItem->effective_priced_by_kg ? $orderItem->accountingChargeQuantity($order) : null;
            if ($orderItem->effective_priced_by_kg && (int) $itemData['adjusted_quantity'] > 0
                && (int) $itemData['adjusted_quantity'] !== (int) $orderItem->quantity
                && ! isset($itemData['adjusted_weight'])) {
                throw ValidationException::withMessages(['items' => 'Nhập khối lượng điều chỉnh khi thay đổi số lượng hàng tính theo kg.']);
            }
            $preparedItems[] = [
                'order_item_id' => (int) $orderItem->id,
                'product_id' => $orderItem->product_id ? (int) $orderItem->product_id : null,
                'product_variant_id' => $orderItem->product_variant_id ? (int) $orderItem->product_variant_id : null,
                'original_quantity' => (int) ($orderItem->quantity ?? 0),
                'adjusted_quantity' => (int) $itemData['adjusted_quantity'],
                'original_price' => (float) ($orderItem->price ?? 0),
                'adjusted_price' => (float) $itemData['adjusted_price'],
                'original_weight' => $originalWeight,
                'adjusted_weight' => (int) $itemData['adjusted_quantity'] === 0 ? 0 : (isset($itemData['adjusted_weight'])
                    ? (float) $itemData['adjusted_weight']
                    : null),
                'note' => $itemData['note'] ?? null,
            ];
        }

        if ($requiresReturn && empty($data['return_warehouse_id'])) {
            throw ValidationException::withMessages(['return_warehouse_id' => 'Bắt buộc chọn kho trả hàng khi giảm số lượng.']);
        }

        $imagePaths = [];
        foreach ($request->file('evidence_images', []) as $file) {
            $imagePaths[] = $file->store('orders/adjustments', 'public');
        }

        $status = $data['action'] === 'submit'
            ? OrderAdjustment::STATUS_PENDING_APPROVAL
            : OrderAdjustment::STATUS_DRAFT;

        $adjustment = DB::transaction(function () use ($order, $data, $preparedItems, $feeChanges, $orderChanges, $status, $requiresWarehouse, $imagePaths) {
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $this->authorizeCreate($order);
            if ($order->adjustments()->whereIn('status', [OrderAdjustment::STATUS_PENDING_APPROVAL, OrderAdjustment::STATUS_APPROVED])->exists()) {
                throw ValidationException::withMessages(['adjustment_note' => 'Đơn đang có yêu cầu điều chỉnh chưa xử lý xong. Vui lòng chờ kết quả trước khi gửi thêm.']);
            }
            $adjustment = OrderAdjustment::create([
                'order_id' => $order->id,
                'requested_by' => (int) auth()->id(),
                'workflow_code' => 'order_adjustments',
                'routing_target' => $this->resolveRoutingTarget($order, $data['routing_target'] ?? null),
                'status' => $status,
                'adjustment_note' => $data['adjustment_note'] ?? null,
                'order_changes' => $orderChanges ?: null,
                'fee_changes' => $feeChanges,
                'evidence_images' => $imagePaths ?: null,
                'return_warehouse_id' => $data['return_warehouse_id'] ?? null,
                'warehouse_confirmation_status' => $requiresWarehouse ? 'pending' : 'not_required',
                'submitted_at' => $status === OrderAdjustment::STATUS_PENDING_APPROVAL ? now() : null,
            ]);

            foreach ($preparedItems as $itemData) {
                OrderAdjustmentItem::create(array_merge($itemData, [
                    'order_adjustment_id' => $adjustment->id,
                ]));
            }

            return $adjustment;
        });

        if ($adjustment->status === OrderAdjustment::STATUS_PENDING_APPROVAL) {
            $this->createOrSyncReturnOrder($adjustment->fresh('items', 'order'));
            app(ApprovalService::class)->initAdjustmentApproval($adjustment);
            $autoApproval = app(OrderAutoApprovalService::class)->processAdjustment($adjustment);
            if ($autoApproval['all_approved'] && $autoApproval['approver']) {
                $this->finalizeAutoApprovedAdjustment($adjustment, $autoApproval['approver']);
            }
        }

        $message = $adjustment->status === OrderAdjustment::STATUS_DRAFT
            ? 'Đã lưu bản nháp điều chỉnh đơn hàng.'
            : 'Đã gửi yêu cầu điều chỉnh đơn hàng cho quy trình duyệt.';

        if ($request->expectsJson()) {
            $adjustment->loadMissing(['approvalSteps.step', 'items.variant.product', 'items.orderItem.product', 'requester']);
            $order->loadMissing(['customer', 'user']);

            return response()->json([
                'success' => true,
                'message' => $message,
                'zalo_text' => app(\App\Services\OrderAdjustmentZaloService::class)->text($adjustment, $order),
                'adjustment_id' => $adjustment->id,
                'url' => route('site.order-adjustments.show', $adjustment),
                'status_label' => $adjustment->progressLabel(),
                'status_tone' => $adjustment->progressTone(),
                'requested_at' => optional($adjustment->submitted_at ?? $adjustment->created_at)->format('d/m/Y H:i'),
                'can_delete' => $adjustment->canBeDeletedBy($request->user()),
                'delete_url' => route('site.order-adjustments.destroy', $adjustment),
            ]);
        }

        return redirect()
            ->route('site.order-adjustments.show', $adjustment)
            ->with('success', $message);
    }

    private function resolveRoutingTarget(Order $order, ?string $requestedTarget): string
    {
        if (in_array((string) $order->status, [Order::STATUS_DELIVERED, Order::STATUS_COMPLETED], true)) {
            return 'accounting';
        }

        if (in_array((string) $order->status, [
            Order::STATUS_PACKING,
            Order::STATUS_PACKED,
            Order::STATUS_READY_TO_SHIP,
            'picking',
        ], true)) {
            return 'warehouse';
        }

        return $requestedTarget === 'accounting' ? 'accounting' : 'warehouse';
    }

    public function show(OrderAdjustment $orderAdjustment): View
    {
        $settings = $this->settings;
        $this->authorizeView($orderAdjustment);

        $orderAdjustment->load([
            'order.customer.addresses',
            'order.user',
            'order.items.product',
            'order.items.variant.product',
            'order.additionalFees',
            'items.variant.product',
            'items.orderItem',
            'requester',
            'approver',
            'rejecter',
            'completer',
            'returnWarehouse',
            'warehouseConfirmer',
            'orderReturn',
            'approvalSteps.step',
            'approvalSteps.approver',
        ]);

        $user = auth()->user();

        return view('site.orders.adjustments.show', [
            'adjustment' => $orderAdjustment,
            'canApprove' => $user ? $this->canApprove($user, $orderAdjustment) : false,
            'canWarehouseConfirm' => $user ? $this->canWarehouseConfirm($user, $orderAdjustment) : false,
            'settings' => $settings,
        ]);
    }

    public function warehouseIndex(Request $request, ApprovalService $approvalService): View
    {
        $keyword = mb_strtolower(trim((string) $request->input('keyword', '')));
        $adjustments = $approvalService->warehouseAdjustmentQueue();

        if ($keyword !== '') {
            $adjustments = $adjustments->filter(function (OrderAdjustment $adjustment) use ($keyword): bool {
                return str_contains(mb_strtolower((string) $adjustment->order?->code), $keyword)
                    || str_contains(mb_strtolower((string) $adjustment->order?->customer?->name), $keyword)
                    || str_contains(mb_strtolower((string) $adjustment->requester?->name), $keyword)
                    || str_contains((string) $adjustment->id, $keyword);
            })->values();
        }

        return view('warehouse.order_adjustments', [
            'adjustments' => $adjustments,
            'keyword' => trim((string) $request->input('keyword', '')),
        ]);
    }

    public function approve(Request $request, OrderAdjustment $orderAdjustment): RedirectResponse
    {
        $user = auth()->user();
        abort_unless($user && $this->canApprove($user, $orderAdjustment), 403);

        if ($orderAdjustment->status !== OrderAdjustment::STATUS_PENDING_APPROVAL) {
            return back()->with('error', 'Yeu cau dieu chinh khong o trang thai cho duyet.');
        }

        $note = trim((string) $request->input('note', ''));

        $approvalService = app(ApprovalService::class);
        $hasPendingStep = $orderAdjustment->approvalSteps()->where('status', 'pending')->exists();
        $approvalActor = $user;

        DB::transaction(function () use ($orderAdjustment, $user, $note, $approvalService, $hasPendingStep, &$approvalActor): void {
            if ($user->canManageCustomerDebt() && $orderAdjustment->requiresAccountingWeightConfirmation()) {
                $orderAdjustment->update(['weight_confirmed_by' => $user->id, 'weight_confirmed_at' => now()]);
            }
            if ($hasPendingStep) {
                $allApproved = $approvalService->approveAdjustmentStep($orderAdjustment, $user, $note !== '' ? $note : null);

                if (! $allApproved) {
                    $autoApproval = app(OrderAutoApprovalService::class)->processAdjustment($orderAdjustment);
                    if (! $autoApproval['all_approved']) {
                        return;
                    }
                    $approvalActor = $autoApproval['approver'] ?: $user;
                }
            }

            // All steps approved (or no workflow) — finalize
            $orderAdjustment->update([
                'status' => OrderAdjustment::STATUS_APPROVED,
                'approved_by' => $approvalActor->id,
                'approved_at' => now(),
                'approval_note' => $note !== '' ? $note : null,
            ]);

            $this->createOrSyncReturnOrder($orderAdjustment->fresh(['items', 'order']));
        });

        $orderAdjustment->refresh();

        if ($orderAdjustment->status === OrderAdjustment::STATUS_APPROVED
            && $orderAdjustment->warehouse_confirmation_status === 'not_required') {
            $this->completeAdjustment($orderAdjustment, $approvalActor);

            return back()->with('success', $orderAdjustment->status === OrderAdjustment::STATUS_COMPLETED
                ? 'Đã duyệt và hoàn tất điều chỉnh đơn hàng.'
                : 'Đã duyệt yêu cầu. Khối lượng điều chỉnh đang chờ kế toán xác nhận.');
        }

        if ($orderAdjustment->status === OrderAdjustment::STATUS_APPROVED) {
            return back()->with('success', 'Đã duyệt yêu cầu điều chỉnh. Chờ Kho xác nhận hàng hóa và sản lượng.');
        }

        return back()->with('success', 'Da duyet buoc nay. Yeu cau chuyen sang buoc tiep theo.');
    }

    public function confirmWeight(OrderAdjustment $orderAdjustment): RedirectResponse
    {
        $user = auth()->user();
        abort_unless($user?->canManageCustomerDebt(), 403);
        DB::transaction(function () use ($orderAdjustment, $user) {
            $locked = OrderAdjustment::query()->lockForUpdate()->findOrFail($orderAdjustment->id);
            abort_unless($locked->status === OrderAdjustment::STATUS_APPROVED && $locked->requiresAccountingWeightConfirmation(), 422);
            abort_if($locked->weight_confirmed_by, 409, 'Khối lượng điều chỉnh đã được xác nhận.');
            $locked->update(['weight_confirmed_by' => $user->id, 'weight_confirmed_at' => now()]);

            if ($locked->warehouse_confirmation_status !== 'pending') {
                $this->completeAdjustment($locked, $user);
            }
        });

        return back()->with('success', 'Đã xác nhận khối lượng điều chỉnh.');
    }

    public function finalizeAutoApprovedAdjustment(OrderAdjustment $orderAdjustment, User $approver): void
    {
        if ($orderAdjustment->status !== OrderAdjustment::STATUS_PENDING_APPROVAL) {
            return;
        }

        $orderAdjustment->update([
            'status' => OrderAdjustment::STATUS_APPROVED,
            'approved_by' => $approver->id,
            'approved_at' => now(),
            'approval_note' => 'Đã tự động duyệt theo tiêu chí giá Min và sản lượng.',
        ]);

        $this->createOrSyncReturnOrder($orderAdjustment->fresh(['items', 'order']));
        $orderAdjustment->refresh();

        if ($orderAdjustment->warehouse_confirmation_status === 'not_required') {
            $this->completeAdjustment($orderAdjustment, $approver);
        }
    }

    public function reject(Request $request, OrderAdjustment $orderAdjustment): RedirectResponse
    {
        $user = auth()->user();
        abort_unless($user && $this->canApprove($user, $orderAdjustment), 403);

        if ($orderAdjustment->status !== OrderAdjustment::STATUS_PENDING_APPROVAL) {
            return back()->with('error', 'Yeu cau dieu chinh khong o trang thai cho duyet.');
        }

        $data = $request->validate([
            'reason' => 'required|string|max:2000',
        ]);

        $approvalService = app(ApprovalService::class);
        $hasPendingStep = $orderAdjustment->approvalSteps()->where('status', 'pending')->exists();

        if ($hasPendingStep) {
            $approvalService->rejectAdjustmentStep($orderAdjustment, $user, $data['reason']);
        }

        $orderAdjustment->update([
            'status' => OrderAdjustment::STATUS_REJECTED,
            'rejected_by' => $user->id,
            'rejected_at' => now(),
            'reject_reason' => $data['reason'],
        ]);

        return back()->with('success', 'Da tu choi yeu cau dieu chinh.');
    }

    public function destroy(Request $request, OrderAdjustment $orderAdjustment): RedirectResponse|JsonResponse
    {
        $user = $request->user();
        abort_unless($user, 403);

        $evidenceImages = [];

        DB::transaction(function () use ($orderAdjustment, $user, &$evidenceImages): void {
            $adjustment = OrderAdjustment::query()
                ->with(['approvalSteps', 'orderReturn'])
                ->lockForUpdate()
                ->findOrFail($orderAdjustment->id);

            abort_unless(
                $adjustment->canBeDeletedBy($user),
                403,
                'Yêu cầu đã có người xử lý nên không thể xóa.'
            );

            if ($adjustment->orderReturn
                && ! in_array((string) $adjustment->orderReturn->status, ['pending', 'ship_confirmed'], true)) {
                abort(403, 'Phiếu trả hàng đã được xử lý nên không thể xóa yêu cầu.');
            }

            $evidenceImages = collect((array) $adjustment->evidence_images)
                ->filter(fn ($path) => is_string($path) && $path !== '')
                ->values()
                ->all();

            $adjustment->approvalSteps()->delete();
            $adjustment->orderReturn?->delete();
            $adjustment->delete();
        });

        if ($evidenceImages !== []) {
            Storage::disk('public')->delete($evidenceImages);
        }

        $message = 'Đã xóa yêu cầu điều chỉnh gửi trùng.';
        if ($request->expectsJson()) {
            return response()->json(['success' => true, 'message' => $message]);
        }

        return back()->with('success', $message);
    }

    public function warehouseConfirm(Request $request, OrderAdjustment $orderAdjustment): RedirectResponse
    {
        $user = auth()->user();
        abort_unless($user && $this->canWarehouseConfirm($user, $orderAdjustment), 403);

        $data = $request->validate([
            'mode' => 'required|in:confirm_full,confirm_partial,reject',
            'note' => 'nullable|string|max:2000',
            'items' => 'nullable|array',
            'items.*.id' => 'required_with:items|exists:order_adjustment_items,id',
            'items.*.warehouse_received_quantity' => 'nullable|integer|min:0',
            'items.*.warehouse_received_weight' => 'nullable|numeric|min:0',
            'items.*.warehouse_condition' => 'nullable|string|max:255',
        ]);

        if ($data['mode'] === 'reject') {
            $orderAdjustment->update([
                'warehouse_confirmation_status' => 'rejected',
                'warehouse_confirmed_by' => $user->id,
                'warehouse_confirmed_at' => now(),
                'warehouse_confirmation_note' => $data['note'] ?? null,
                'status' => OrderAdjustment::STATUS_REJECTED,
                'rejected_by' => $user->id,
                'rejected_at' => now(),
                'reject_reason' => $data['note'] ?? 'Kho tu choi nhan hang tra cho yeu cau dieu chinh.',
            ]);

            return back()->with('success', 'Kho da tu choi xac nhan hang tra.');
        }

        DB::transaction(function () use ($orderAdjustment, $data, $user): void {
            $items = collect($data['items'] ?? [])->keyBy('id');
            $orderAdjustment->loadMissing(['items', 'orderReturn.returnItems', 'order']);

            $orderStatus = (string) $orderAdjustment->order?->status;
            if (in_array($orderStatus, [
                Order::STATUS_PACKING,
                Order::STATUS_PACKED,
                Order::STATUS_READY_TO_SHIP,
                'picking',
            ], true)) {
                $orderAdjustment->order->update(['status' => Order::STATUS_PACKING]);
            }

            foreach ($orderAdjustment->items as $item) {
                $posted = $items->get($item->id, []);
                $expectedDecrease = max((int) $item->original_quantity - (int) $item->adjusted_quantity, 0);
                $receivedQty = (int) ($posted['warehouse_received_quantity'] ?? $expectedDecrease);
                $receivedQty = max(0, min($receivedQty, $expectedDecrease));

                $item->update([
                    'warehouse_received_quantity' => $receivedQty,
                    'warehouse_received_weight' => isset($posted['warehouse_received_weight']) ? (float) $posted['warehouse_received_weight'] : null,
                    'warehouse_condition' => $posted['warehouse_condition'] ?? null,
                ]);
            }

            if ($orderAdjustment->orderReturn) {
                $returnsByVariant = $orderAdjustment->orderReturn->returnItems->keyBy('product_variant_id');

                foreach ($orderAdjustment->items as $adjItem) {
                    $returnItem = $returnsByVariant->get($adjItem->product_variant_id);
                    if (! $returnItem) {
                        continue;
                    }

                    $expectedDecrease = max((int) $adjItem->original_quantity - (int) $adjItem->adjusted_quantity, 0);
                    $receivedQty = (int) ($adjItem->warehouse_received_quantity ?? $expectedDecrease);
                    $receivedQty = max(0, min($receivedQty, $expectedDecrease));

                    $returnItem->update([
                        'quantity' => $receivedQty,
                        'condition' => $adjItem->warehouse_condition,
                    ]);
                }

                if ($orderAdjustment->orderReturn->status === 'ship_confirmed') {
                    app(OrderReturnController::class)->warehouseConfirm($orderAdjustment->orderReturn);
                }
            }

            $resetWeightApproval = $data['mode'] === 'confirm_partial' && $orderAdjustment->requiresAccountingWeightConfirmation();
            $orderAdjustment->update([
                'warehouse_confirmation_status' => $data['mode'] === 'confirm_full' ? 'confirmed_full' : 'confirmed_partial',
                'warehouse_confirmed_by' => $user->id,
                'warehouse_confirmed_at' => now(),
                'warehouse_confirmation_note' => $data['note'] ?? null,
            ] + ($resetWeightApproval ? ['weight_confirmed_by' => null, 'weight_confirmed_at' => null] : []));
        });

        $orderAdjustment->refresh();
        $this->completeAdjustment($orderAdjustment, $user);

        return back()->with('success', $orderAdjustment->status === OrderAdjustment::STATUS_COMPLETED
            ? 'Kho đã xác nhận và hoàn tất điều chỉnh.'
            : 'Kho đã xác nhận. Khối lượng điều chỉnh đang chờ kế toán xác nhận.');
    }

    private function authorizeCreate(Order $order): void
    {
        $user = auth()->user();
        abort_unless($user, 403);
        abort_unless(
            $order->canRequestAdjustment(),
            422,
            'Chỉ có thể gửi yêu cầu điều chỉnh từ khi đơn đã được Kho nhận đóng hàng.'
        );

        abort_unless($order->canRequestAdjustmentBy($user), 403, 'Chỉ người tạo đơn thuộc bộ phận kinh doanh hoặc quản trị viên được gửi yêu cầu điều chỉnh đơn này.');
    }

    private function authorizeView(OrderAdjustment $orderAdjustment): void
    {
        $user = auth()->user();
        abort_unless($user, 403);

        if ($user->hasRole('admin')
            || $user->hasRole(['account', 'accountant', 'accounting'])
            || $user->hasRole('warehouse')) {
            return;
        }

        if ((int) $orderAdjustment->requested_by === (int) $user->id) {
            return;
        }

        if ($user->hasRole(['manager', 'manager_sale', 'director'])) {
            return;
        }

        if ($user->hasRole(['leader', 'leader_sale', 'sale_manager'])
            && app(ApprovalService::class)->leaderCanReviewAdjustment($user, $orderAdjustment)) {
            return;
        }

        abort(403);
    }

    private function canApprove(User $user, OrderAdjustment $adjustment): bool
    {
        if ($adjustment->status !== OrderAdjustment::STATUS_PENDING_APPROVAL) {
            return false;
        }

        if ($user->hasRole('admin')) {
            return true;
        }

        $approvalService = app(ApprovalService::class);

        // Check if workflow steps exist for this adjustment
        $hasPendingStep = $adjustment->approvalSteps()->where('status', 'pending')->exists();

        if ($hasPendingStep) {
            if (! $approvalService->canApproveAdjustmentStep($adjustment, $user)) {
                return false;
            }

            $currentRole = strtolower((string) ($approvalService->getCurrentPendingAdjustmentStep($adjustment)?->step?->role_slug ?? ''));
            $activeRole = strtolower(trim((string) (session('active_role') ?: $user->defaultRole?->name)));
            $acceptedActiveRoles = match (true) {
                in_array($currentRole, ['leader', 'leader_sale', 'sale_manager'], true) => ['leader', 'leader_sale', 'sale_manager'],
                in_array($currentRole, ['manager', 'manager_sale', 'director'], true) => ['manager', 'manager_sale', 'director'],
                in_array($currentRole, ['account', 'accountant', 'accounting'], true) => ['account', 'accountant', 'accounting'],
                default => [$currentRole],
            };
            // Sale và Leader có thể dùng chung một workspace. Khi workspace lưu
            // active_role = sale, quyền thật của tài khoản vẫn quyết định khả năng duyệt.
            if ($activeRole !== ''
                && $activeRole !== 'sale'
                && ! in_array($activeRole, $acceptedActiveRoles, true)) {
                return false;
            }

            if (in_array($currentRole, ['leader', 'leader_sale', 'sale_manager'], true)) {
                return $approvalService->leaderCanReviewAdjustment($user, $adjustment);
            }

            return true;
        }

        // Fallback: no workflow configured → accountant can approve
        return $user->hasRole(['account', 'accountant', 'accounting']);
    }

    private function canWarehouseConfirm(User $user, OrderAdjustment $adjustment): bool
    {
        if (! $user->hasRole('admin') && ! $user->hasRole('warehouse')) {
            return false;
        }

        return $adjustment->status === OrderAdjustment::STATUS_APPROVED
            && $adjustment->warehouse_confirmation_status === 'pending'
            && $adjustment->requiresWarehouseConfirmation();
    }

    private function createOrSyncReturnOrder(OrderAdjustment $adjustment): void
    {
        $adjustment->loadMissing(['order', 'items']);

        $returnItemsPayload = $adjustment->items
            ->map(function (OrderAdjustmentItem $item): ?array {
                $decreaseQty = max((int) $item->original_quantity - (int) $item->adjusted_quantity, 0);
                if ($decreaseQty <= 0) {
                    return null;
                }

                return [
                    'product_variant_id' => (int) $item->product_variant_id,
                    'quantity' => $decreaseQty,
                    'condition' => $item->note,
                ];
            })
            ->filter()
            ->values();

        if ($returnItemsPayload->isEmpty()) {
            $adjustment->update([
                'warehouse_confirmation_status' => $adjustment->requiresWarehouseConfirmation() ? 'pending' : 'not_required',
                'order_return_id' => null,
            ]);

            return;
        }

        $firstEvidence = (array) ($adjustment->evidence_images ?? []);

        $orderReturn = $adjustment->orderReturn;
        if (! $orderReturn) {
            $orderReturn = OrderReturn::create([
                'order_id' => $adjustment->order_id,
                'order_adjustment_id' => $adjustment->id,
                'customer_id' => $adjustment->order?->customer_id,
                'warehouse_id' => $adjustment->return_warehouse_id,
                'created_by' => $adjustment->requested_by,
                'ship_confirmed_by' => $adjustment->requested_by,
                'ship_confirmed_at' => now(),
                'status' => 'ship_confirmed',
                'reason' => 'Don hoan tra tu yeu cau dieu chinh #'.$adjustment->id,
                'evidence_image_path' => $firstEvidence[0] ?? null,
                'note' => $adjustment->adjustment_note,
            ]);

            $adjustment->update(['order_return_id' => $orderReturn->id]);
        } else {
            $orderReturn->update([
                'warehouse_id' => $adjustment->return_warehouse_id,
                'order_adjustment_id' => $adjustment->id,
                'status' => 'ship_confirmed',
                'ship_confirmed_by' => $adjustment->requested_by,
                'ship_confirmed_at' => now(),
                'reason' => 'Don hoan tra tu yeu cau dieu chinh #'.$adjustment->id,
                'evidence_image_path' => $firstEvidence[0] ?? $orderReturn->evidence_image_path,
                'note' => $adjustment->adjustment_note,
            ]);

            $orderReturn->returnItems()->delete();
        }

        foreach ($returnItemsPayload as $itemPayload) {
            ReturnItem::create([
                'order_return_id' => $orderReturn->id,
                'product_variant_id' => $itemPayload['product_variant_id'],
                'quantity' => $itemPayload['quantity'],
                'condition' => $itemPayload['condition'],
            ]);
        }

        $adjustment->order?->update(['has_return_order' => true]);
    }

    private function completeAdjustment(OrderAdjustment $adjustment, User $actor): void
    {
        if ($adjustment->status === OrderAdjustment::STATUS_COMPLETED
            || ($adjustment->requiresAccountingWeightConfirmation() && ! $adjustment->weight_confirmed_by)) {
            return;
        }

        DB::transaction(function () use ($adjustment, $actor): void {
            $adjustment = OrderAdjustment::query()->lockForUpdate()->findOrFail($adjustment->id);
            if ($adjustment->status !== OrderAdjustment::STATUS_APPROVED
                || $adjustment->warehouse_confirmation_status === 'pending'
                || ($adjustment->requiresAccountingWeightConfirmation() && ! $adjustment->weight_confirmed_by)) {
                return;
            }
            $order = Order::query()->lockForUpdate()->findOrFail($adjustment->order_id);
            $order->load('items.variant.product');
            $adjustment->loadMissing('items.variant.product');
            $orderItems = $order->items->keyBy('id');

            foreach ($adjustment->items as $adjItem) {
                $orderItem = $orderItems->get((int) $adjItem->order_item_id);
                if (! $orderItem) {
                    $variant = $adjItem->variant;
                    $adjustedQty = (int) $adjItem->adjusted_quantity;
                    if (! $variant || $adjustedQty <= 0) {
                        continue;
                    }

                    $unitWeight = (float) ($variant->effective_kg ?? 1);
                    $isPricedByKg = (bool) ($variant->effective_priced_by_kg ?? true);
                    $finalWeight = (float) ($adjItem->adjusted_weight ?? ($adjustedQty * max($unitWeight, 0)));
                    $finalPrice = (float) $adjItem->adjusted_price;

                    $order->items()->create([
                        'product_id' => $adjItem->product_id ?: $variant->product_id,
                        'product_variant_id' => $variant->id,
                        'quantity' => $adjustedQty,
                        'price' => $finalPrice,
                        'base_price' => $finalPrice,
                        'unit_discount' => 0,
                        'discount_type' => 'decrease',
                        'discount_total' => 0,
                        'unit_weight' => $unitWeight,
                        'is_priced_by_kg' => $isPricedByKg,
                        'accounting_adjusted_weight' => $isPricedByKg && $adjustment->weight_confirmed_by ? $finalWeight : null,
                        'total_weight' => round($adjustedQty * max($unitWeight, 0), 3),
                        'total' => round($finalPrice * ($isPricedByKg ? ($adjustment->weight_confirmed_by ? $finalWeight : 0) : $adjustedQty), 2),
                    ]);

                    continue;
                }

                $originalQty = (int) $adjItem->original_quantity;
                $adjustedQty = (int) $adjItem->adjusted_quantity;
                $expectedDecrease = max($originalQty - $adjustedQty, 0);

                if ($expectedDecrease > 0) {
                    $confirmedDecrease = $adjustment->warehouse_confirmation_status === 'not_required'
                        ? $expectedDecrease
                        : (int) ($adjItem->warehouse_received_quantity ?? 0);

                    $confirmedDecrease = max(0, min($confirmedDecrease, $expectedDecrease));
                    $finalQty = max($originalQty - $confirmedDecrease, 0);
                } else {
                    $finalQty = $adjustedQty;
                }

                $finalPrice = (float) $adjItem->adjusted_price;
                $finalWeight = $adjItem->weightAfterWarehouse($adjustment->warehouse_confirmation_status)
                    ?? (float) ($adjItem->original_weight ?? 0);
                $targetVariant = $adjItem->variant;
                $isPricedByKg = $targetVariant
                    ? (bool) ($targetVariant->effective_priced_by_kg ?? true)
                    : (bool) $orderItem->effective_priced_by_kg;
                $unitWeight = $targetVariant
                    ? (float) ($targetVariant->effective_kg ?? $orderItem->unit_weight ?? 1)
                    : (float) ($orderItem->unit_weight ?? 1);

                $changesWeight = $isPricedByKg && $adjItem->changesWeight() && $adjustment->weight_confirmed_by;
                $billableWeight = $changesWeight ? $finalWeight : $orderItem->accountingChargeQuantity($order);
                $lineAmounts = \App\Support\OrderAdjustmentLine::amounts($finalQty, (float) $billableWeight, $finalPrice, $isPricedByKg);
                $finalWeight = $lineAmounts['weight'];
                $lineTotal = $lineAmounts['total'];

                $orderItem->update([
                    'product_id' => $adjItem->product_id ?: $orderItem->product_id,
                    'product_variant_id' => $adjItem->product_variant_id ?: $orderItem->product_variant_id,
                    'quantity' => $finalQty,
                    'price' => $finalPrice,
                    'unit_weight' => $unitWeight,
                    'is_priced_by_kg' => $isPricedByKg,
                    'accounting_adjusted_weight' => $changesWeight ? $finalWeight : $orderItem->accounting_adjusted_weight,
                    'total' => round($lineTotal, 2),
                ]);
            }

            $feeChanges = (array) ($adjustment->fee_changes ?? []);
            $feeService = app(OrderFeeService::class);
            $feeService->applySystemChanges($order, $feeChanges);

            $allowedOrderChanges = ['recipient_name', 'recipient_phone', 'delivery_time'];
            $approvedOrderChanges = collect((array) ($adjustment->order_changes ?? []))
                ->only($allowedOrderChanges)
                ->mapWithKeys(fn ($change, $field): array => [$field => trim((string) data_get($change, 'adjusted', ''))])
                ->all();
            if ($approvedOrderChanges !== []) {
                $order->update($approvedOrderChanges);
            }

            $order->load(['items.product', 'items.variant.product']);
            foreach ($order->items as $item) {
                if ($item->effective_priced_by_kg) {
                    $total = round(($item->accountingChargeQuantity($order) ?? 0) * (float) $item->price, 2);
                    if ((float) $item->total !== $total) {
                        $item->update(['total' => $total]);
                    }
                }
            }
            $subtotal = (float) $order->items->sum(fn ($item) => (float) ($item->total ?? 0));
            $extraDiscount = (float) ($order->extra_discount_total ?? 0);
            $productTotal = max($subtotal - $extraDiscount, 0);
            $vatAmount = $order->resolvedVatAmount($productTotal);
            $customerShippingFee = (bool) ($order->collect_customer_shipping_fee ?? false)
                ? max(0, (float) ($order->customer_shipping_fee ?? 0))
                : 0;
            $foamBoxFee = (bool) ($order->charge_foam_box_fee ?? false)
                ? max(0, (float) ($order->foam_box_price ?? 0))
                : 0;
            $customFeeNet = $feeService->syncCustomFees($order, $feeChanges, $productTotal, $adjustment->id);
            $internalShipping = $order->charge_shipping_fee ? max(0, (float) $order->shipping_fee) : 0;
            $newTotal = max(0, $productTotal + $vatAmount + $customerShippingFee + $foamBoxFee + $customFeeNet + $internalShipping);

            $order->update([
                'subtotal_amount' => round($subtotal, 2),
                'item_discount_total' => 0,
                'total_discount' => round($extraDiscount, 2),
                'vat_amount' => $vatAmount,
                'total' => round($newTotal, 2),
            ]);

            $adjustment->update([
                'status' => OrderAdjustment::STATUS_COMPLETED,
                'completed_by' => $actor->id,
                'completed_at' => now(),
            ]);
            app(\App\Services\OrderAdjustmentSettlementService::class)->sync($order);
        });
        $adjustment->refresh();
    }
}
