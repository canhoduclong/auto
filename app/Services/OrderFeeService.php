<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderFee;
use App\Models\OrderFeeType;
use Illuminate\Support\Collection;

class OrderFeeService
{
    private const SYSTEM_CODES = ['vat', 'shipping', 'discount', 'foam_box'];

    public const ENTRY_RULES = [
        'manual_fees' => 'sometimes|array',
        'manual_fees.*' => 'required|array:name,direction,amount',
        'manual_fees.*.name' => 'required|string|max:150',
        'manual_fees.*.direction' => 'required|in:charge,discount',
        'manual_fees.*.amount' => 'required|integer|min:1|max:999999999999',
    ];

    public function manualRows(array $fees, float $base): array
    {
        $rows = [];
        foreach (array_values($fees) as $index => $fee) {
            $rows[] = [
                'fee_code' => 'sale_manual_'.$index,
                'fee_name' => trim($fee['name']),
                'direction' => $fee['direction'],
                'calculation_type' => 'fixed',
                'base_amount' => round($base, 2),
                'rate' => (int) $fee['amount'],
                'amount' => (int) $fee['amount'],
            ];
        }

        return $rows;
    }

    public static function net(iterable $fees): float
    {
        $net = 0;
        foreach ($fees as $fee) {
            $net += ($fee['direction'] === OrderFeeType::DIRECTION_DISCOUNT ? -1 : 1) * (float) $fee['amount'];
        }

        return round($net, 2);
    }

    public function availableTypesForOrder(Order $order): Collection
    {
        if (! $order->relationLoaded('additionalFees')) {
            $order->load('additionalFees');
        }
        $appliedTypeIds = $order->additionalFees->pluck('order_fee_type_id')->filter()->all();

        return OrderFeeType::query()
            ->where(function ($query) use ($appliedTypeIds): void {
                $query->where('is_active', true)
                    ->orWhere('is_system', true);
                if ($appliedTypeIds !== []) {
                    $query->orWhereIn('id', $appliedTypeIds);
                }
            })
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->filter(fn (OrderFeeType $type): bool => $type->is_active || $this->currentState($order, $type)['enabled'])
            ->map(function (OrderFeeType $type) {
                if ($type->code === 'shipping') $type->name = 'Phí giao hàng thu khách';
                return $type;
            })->values();
    }

    public function prepareChanges(Order $order, Collection $types, array $submittedFees): array
    {
        return $types->mapWithKeys(function (OrderFeeType $type) use ($order, $submittedFees): array {
            $original = $this->currentState($order, $type);
            $calculationType = $this->effectiveCalculationType($type);
            $submitted = (array) ($submittedFees[$type->id] ?? []);
            $enabled = array_key_exists('enabled', $submitted)
                ? filter_var($submitted['enabled'], FILTER_VALIDATE_BOOLEAN)
                : $original['enabled'];
            $value = array_key_exists('value', $submitted)
                ? (float) $submitted['value']
                : $original['value'];
            $max = $calculationType === OrderFeeType::CALCULATION_PERCENT ? 100 : 999999999999.99;
            $value = round(min(max($value, 0), $max), 2);

            return [$type->code => [
                'fee_type_id' => $type->id,
                'name' => $type->code === 'shipping' ? 'Phí giao hàng thu khách' : $type->name,
                'shipping_target' => $type->code === 'shipping' ? 'customer' : null,
                'calculation_type' => $calculationType,
                'direction' => $type->direction,
                'is_system' => $type->is_system,
                'original' => $original,
                'adjusted' => ['enabled' => $enabled, 'value' => $enabled ? $value : 0],
            ]];
        })->all();
    }

    public static function customerShippingState(Order $order): array
    {
        $enabled = (bool)$order->collect_customer_shipping_fee;
        return ['enabled'=>$enabled || (bool)$order->charge_shipping_fee, 'value'=>$enabled ? (float)$order->customer_shipping_fee : ((bool)$order->charge_shipping_fee ? (float)$order->shipping_fee : 0)];
    }

    public static function shippingChange(Order $order, array $change): array
    {
        if (($change['shipping_target'] ?? null) !== 'customer') {
            $old = (array)($change['original'] ?? []);
            $new = (array)($change['adjusted'] ?? []);
            $changed = (bool)($old['enabled'] ?? false) !== (bool)($new['enabled'] ?? false) || abs((float)($old['value'] ?? 0)-(float)($new['value'] ?? 0)) > 0.001;
            $change['original'] = self::customerShippingState($order);
            if (!$changed) $change['adjusted'] = $change['original'];
        }
        $change['name'] = 'Phí giao hàng thu khách';
        return $change;
    }

    public function currentState(Order $order, OrderFeeType $type): array
    {
        return match ($type->code) {
            'vat' => ['enabled' => (bool) ($order->charge_vat ?? false), 'value' => (float) ($order->vat_amount ?? 0)],
            'shipping' => self::customerShippingState($order),
            'discount' => ['enabled' => (float) ($order->extra_discount_total ?? 0) > 0, 'value' => max(0, (float) ($order->extra_discount_total ?? 0))],
            'foam_box' => ['enabled' => (bool) ($order->charge_foam_box_fee ?? false), 'value' => (float) ($order->foam_box_price ?? 0)],
            default => $this->customCurrentState($order, $type),
        };
    }

    public function applySystemChanges(Order $order, array $changes): void
    {
        $updates = [];

        if (isset($changes['vat']['adjusted'])) {
            $state = $changes['vat']['adjusted'];
            $updates['charge_vat'] = (bool) ($state['enabled'] ?? false);
            if (($changes['vat']['calculation_type'] ?? OrderFeeType::CALCULATION_FIXED) === OrderFeeType::CALCULATION_PERCENT) {
                // Tương thích hồ sơ cũ đã gửi trước khi VAT điều chỉnh chuyển sang số tiền.
                $updates['vat_percent'] = $updates['charge_vat'] ? min(max((float) ($state['value'] ?? 0), 0), 100) : 0;
            } else {
                $updates['vat_percent'] = 0;
                $updates['vat_amount'] = $updates['charge_vat'] ? max(0, (float) ($state['value'] ?? 0)) : 0;
            }
        }
        if (isset($changes['shipping']['adjusted'])) {
            $state = self::shippingChange($order, $changes['shipping'])['adjusted'];
            $updates['collect_customer_shipping_fee'] = (bool) ($state['enabled'] ?? false);
            $updates['customer_shipping_fee'] = $updates['collect_customer_shipping_fee'] ? max(0, (float) ($state['value'] ?? 0)) : 0;
            $updates['charge_shipping_fee'] = false;
        }
        if (isset($changes['discount']['adjusted'])) {
            $state = $changes['discount']['adjusted'];
            $amount = (bool) ($state['enabled'] ?? false) ? max(0, (float) ($state['value'] ?? 0)) : 0;
            $updates['extra_discount_total'] = $amount;
            $updates['order_discount'] = $amount;
            $updates['order_discount_type'] = 'decrease';
        }
        if (isset($changes['foam_box']['adjusted'])) {
            $state = $changes['foam_box']['adjusted'];
            $updates['charge_foam_box_fee'] = (bool) ($state['enabled'] ?? false);
            $updates['foam_box_price'] = $updates['charge_foam_box_fee'] ? max(0, (float) ($state['value'] ?? 0)) : 0;
        }

        if ($updates !== []) {
            $order->forceFill($updates)->save();
        }
    }

    public function syncCustomFees(Order $order, array $changes, float $baseAmount, ?int $adjustmentId = null): float
    {
        foreach ($changes as $code => $change) {
            if (in_array($code, self::SYSTEM_CODES, true) || (bool) ($change['is_system'] ?? false)) {
                continue;
            }

            $state = (array) ($change['adjusted'] ?? []);
            if (! (bool) ($state['enabled'] ?? false)) {
                $order->additionalFees()->where('fee_code', $code)->delete();
                continue;
            }

            $calculationType = ($change['calculation_type'] ?? 'fixed') === OrderFeeType::CALCULATION_PERCENT
                ? OrderFeeType::CALCULATION_PERCENT
                : OrderFeeType::CALCULATION_FIXED;
            $rate = max(0, (float) ($state['value'] ?? 0));
            $amount = $calculationType === OrderFeeType::CALCULATION_PERCENT
                ? round(max(0, $baseAmount) * min($rate, 100) / 100, 2)
                : round($rate, 2);

            OrderFee::query()->updateOrCreate(
                ['order_id' => $order->id, 'fee_code' => $code],
                [
                    'order_fee_type_id' => $change['fee_type_id'] ?? null,
                    'order_adjustment_id' => $adjustmentId,
                    'fee_name' => $change['name'] ?? $code,
                    'calculation_type' => $calculationType,
                    'direction' => ($change['direction'] ?? 'charge') === OrderFeeType::DIRECTION_DISCOUNT ? OrderFeeType::DIRECTION_DISCOUNT : OrderFeeType::DIRECTION_CHARGE,
                    'rate' => $rate,
                    'base_amount' => round(max(0, $baseAmount), 2),
                    'amount' => $amount,
                ]
            );
        }

        $order->unsetRelation('additionalFees');

        return $this->customNetAmount($order);
    }

    public function customNetAmount(Order $order): float
    {
        return self::net($order->additionalFees()->get());
    }

    private function customCurrentState(Order $order, OrderFeeType $type): array
    {
        if (! $order->relationLoaded('additionalFees')) {
            $order->load('additionalFees');
        }
        $fee = $order->additionalFees->first(fn (OrderFee $fee): bool => (int) $fee->order_fee_type_id === (int) $type->id || $fee->fee_code === $type->code);

        return [
            'enabled' => (bool) $fee,
            'value' => $fee ? (float) $fee->rate : (float) $type->default_value,
        ];
    }

    private function effectiveCalculationType(OrderFeeType $type): string
    {
        // VAT trong yêu cầu điều chỉnh là một khoản tiền bổ sung trực tiếp.
        // VAT lúc tạo đơn vẫn có thể dùng vat_percent theo quy trình cũ.
        if ($type->code === 'vat') {
            return OrderFeeType::CALCULATION_FIXED;
        }

        return $type->calculation_type === OrderFeeType::CALCULATION_PERCENT
            ? OrderFeeType::CALCULATION_PERCENT
            : OrderFeeType::CALCULATION_FIXED;
    }
}
