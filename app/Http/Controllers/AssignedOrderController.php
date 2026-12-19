<?php

namespace App\Http\Controllers;

use App\Models\ApprovalStep;
use App\Models\Order;
use App\Models\OrderAutoApprovalRule;
use App\Services\OrderAutoApprovalService;
use Illuminate\Http\Request;

class AssignedOrderController extends Controller
{
    private function pending(int $userId)
    {
        return Order::query()->whereIn('orders.status', ['pending', 'pending_leader_approval', 'pending_manager_approval'])
            ->whereDoesntHave('accountingReconciliation', fn ($q) => $q->where('status', \App\Models\AccountingReconciliation::STATUS_CONFIRMED))
            ->awaitingApprovalBy($userId);
    }

    public function index(Request $request)
    {
        $id = $request->user()->id;
        $orders = $this->pending($id)->with(['user', 'items.variant.product', 'approvals.step.assignee'])
            ->oldest('orders.id')->paginate(25);
        $rule = OrderAutoApprovalRule::where('user_id', $id)->where('order_type', 'new_order')->first();
        $assigned = ApprovalStep::where('assigned_user_id', $id)->whereNull('retired_at')
            ->whereHas('workflow', fn ($q) => $q->where('is_active', true))->exists();

        return view('approval_workflows.inbox', compact('orders', 'rule', 'assigned'));
    }

    public function save(Request $request, OrderAutoApprovalService $automatic)
    {
        $id = $request->user()->id;
        abort_unless(ApprovalStep::where('assigned_user_id', $id)->whereNull('retired_at')
            ->whereHas('workflow', fn ($q) => $q->where('is_active', true))->exists() || $this->pending($id)->exists(), 403);
        $data = $request->validate([
            'bulk_min_quantity' => 'required|integer|min:1|max:1000000',
            'bulk_below_min_amount' => 'required|numeric|min:0|max:1000000000',
        ]);
        foreach (['enabled', 'require_min_price', 'allow_bulk_below_min'] as $field) {
            $data[$field] = $request->boolean($field);
        }
        OrderAutoApprovalRule::updateOrCreate(['user_id' => $id, 'order_type' => 'new_order'], $data);
        if ($data['enabled']) {
            $this->pending($id)->eachById(fn ($order) => $automatic->processOrder($order));
        }

        return back()->with('success', 'Đã lưu cấu hình duyệt đơn mới của bạn.');
    }
}
