<?php

namespace App\Services;

use App\Models\Order;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrderOldDebtCollection
{
    public function __construct(private CustomerDebtVouchers $vouchers) {}

    public function recordForNewOrder(Order $order, ?int $amount, bool $rememberDefault = false): void
    {
        $amount ??= $this->vouchers->repaymentDefaults(collect([$order->customer_id]))->get($order->customer_id);
        if ($amount === null) {
            return;
        }

        DB::table('order_old_debt_collections')->insert([
            'order_id' => $order->id,
            'customer_id' => $order->customer_id,
            'amount' => $amount,
        ]);

        if ($rememberDefault) {
            $this->vouchers->rememberRepaymentDefault((int) $order->customer_id, $amount);
        }
    }

    public function forOrders(Collection $orders): Collection
    {
        if ($orders->isEmpty()) {
            return collect();
        }

        $records = DB::table('order_old_debt_collections')->whereIn('order_id', $orders->pluck('id')->all())->get()->keyBy('order_id');
        $customerIds = $orders->filter(fn (Order $order) => $this->usesCurrentPlan($order, $records->get($order->id)))
            ->pluck('customer_id')->filter()->unique();
        $plans = $this->vouchers->repaymentDefaults($customerIds);

        return $orders->mapWithKeys(fn (Order $order) => [
            $order->id => $this->details($order, $records->get($order->id), (int) $plans->get($order->customer_id, 0)),
        ]);
    }

    /** Called within the delivery-note print transaction. */
    public function captureForPrint(Collection $orders): Collection
    {
        $locked = Order::query()->whereKey($orders->pluck('id')->all())->orderBy('id')->lockForUpdate()->get();
        $collections = $this->forOrders($locked);
        foreach ($locked as $order) {
            $details = $collections[$order->id];
            if ($details['amount'] > 0) {
                DB::table('order_old_debt_collections')->updateOrInsert(['order_id' => $order->id], [
                    'customer_id' => $order->customer_id,
                    'amount' => $details['amount'],
                ]);
            }
        }

        return $collections;
    }

    public function approve(Order $order, int $amount, int $actor): array
    {
        return DB::transaction(function () use ($order, $amount, $actor) {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            $record = DB::table('order_old_debt_collections')->where('order_id', $locked->id)->first();
            $default = $this->usesCurrentPlan($locked, $record) && $locked->customer_id
                ? (int) $this->vouchers->repaymentDefaults(collect([$locked->customer_id]))->get($locked->customer_id, 0)
                : 0;
            $details = $this->details($locked, $record, $default);
            if ($details['amount'] !== $amount || ! ($details['approved'] || $details['can_approve'])) {
                throw ValidationException::withMessages(['amount' => 'Khoản thu đã thay đổi hoặc đơn chưa đủ điều kiện duyệt. Vui lòng mở lại chi tiết đơn.']);
            }
            if ($details['approved']) {
                return $details;
            }

            $approvedAt = now();
            DB::table('order_old_debt_collections')->updateOrInsert(['order_id' => $locked->id], [
                'customer_id' => $locked->customer_id,
                'amount' => $amount,
                'approved_by' => $actor,
                'approved_at' => $approvedAt,
            ]);
            $locked->histories()->create([
                'action' => 'accounting_approved_old_debt_collection',
                'user_id' => $actor,
                'role' => 'accounting',
                'status_before' => $locked->status,
                'status_after' => $locked->status,
                'note' => 'Đã duyệt thu công nợ cũ '.number_format($amount, 0, ',', '.').' đ.',
            ]);

            return $this->details($locked, (object) ['customer_id' => $locked->customer_id, 'amount' => $amount, 'approved_at' => $approvedAt], 0);
        }, 3);
    }

    private function usesCurrentPlan(Order $order, ?object $record): bool
    {
        return ! $record || ($record->approved_at === null && (int) $record->customer_id !== (int) $order->customer_id);
    }

    private function details(Order $order, ?object $record, int $default): array
    {
        $matches = $record && (int) $record->customer_id === (int) $order->customer_id;
        $eligible = ! empty($order->customer_id) && ! $order->is_return_order && ! $order->trash_at
            && $order->status !== Order::STATUS_CANCELLED;
        $amount = $eligible ? ($matches ? (int) $record->amount : $default) : 0;
        $approvedAt = $amount > 0 && $matches ? $record->approved_at : null;

        return [
            'amount' => $amount,
            'approved' => $approvedAt !== null,
            'approved_at' => $approvedAt ? Carbon::parse($approvedAt)->timezone(config('app.display_timezone'))->format('d/m/Y H:i') : null,
            'can_approve' => $amount > 0 && $approvedAt === null
                && in_array($order->status, [Order::STATUS_DELIVERED, Order::STATUS_COMPLETED], true),
        ];
    }
}
