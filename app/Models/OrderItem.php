<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class OrderItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'order_id',
        'accounting_sales_entry_id',
        'product_id',
        'product_variant_id',
        'imported_name',
        'quantity',
        'price',
        'base_price',
        'company_price_at_order',
        'unit_discount',
        'discount_type',
        'discount_total',
        'unit_weight',
        'is_priced_by_kg',
        'total_weight',
        'packed_quantity',
        'package_count',
        'actual_weight',
        'delivered_weight',
        'packed_weight',
        'accounting_adjusted_weight',
        'total',
    ];

    protected $casts = [
        'package_count' => 'integer',
        'company_price_at_order' => 'decimal:2',
        'actual_weight'  => 'decimal:3',
        'delivered_weight' => 'decimal:3',
        'packed_weight'  => 'decimal:3',
        'accounting_adjusted_weight' => 'decimal:3',
        'is_priced_by_kg' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::creating(function (OrderItem $item): void {
            if ($item->company_price_at_order !== null) {
                return;
            }

            $orderDate = $item->order?->created_at?->toDateString() ?? now()->toDateString();
            $rulePrice = $item->product_variant_id
                ? ProductPriceRule::query()
                    ->where('product_variant_id', $item->product_variant_id)
                    ->where(fn ($query) => $query->whereNull('start_date')->orWhereDate('start_date', '<=', $orderDate))
                    ->where(fn ($query) => $query->whereNull('end_date')->orWhereDate('end_date', '>=', $orderDate))
                    ->orderByRaw('CASE WHEN price > 0 THEN 0 ELSE 1 END')
                    ->orderByDesc('start_date')
                    ->orderByDesc('id')
                    ->value('price')
                : null;

            $item->company_price_at_order = $rulePrice !== null
                ? (float) $rulePrice
                : (float) ($item->base_price ?? $item->price ?? 0);
        });
    }

    public function getEffectivePricedByKgAttribute(): bool
    {
        // Discrete-unit legacy rows can carry the old kg=true default.
        $product = ($this->relationLoaded('product') || $this->product_id) ? $this->product : null;
        $variant = ($this->relationLoaded('variant') || $this->product_variant_id) ? $this->variant : null;
        $unit = mb_strtolower(trim((string) ($product?->unit ?? $variant?->product?->unit ?? '')));
        if (in_array($unit, ['cai', 'cái', 'bo', 'bộ', 'banh', 'bánh'], true)) {
            return false;
        }

        if ($this->is_priced_by_kg !== null) {
            return (bool) $this->is_priced_by_kg;
        }

        if ($this->variant) {
            return (bool) ($this->variant->effective_priced_by_kg ?? true);
        }

        return (bool) ($this->product?->is_priced_by_kg ?? true);
    }

    public function getEffectiveUnitWeightAttribute(): float
    {
        $unitWeight = (float) ($this->unit_weight ?? 0);
        if ($unitWeight > 0) {
            return $unitWeight;
        }

        if ($this->variant) {
            $variantKg = (float) ($this->variant->order_unit_weight ?? 0);
            if ($variantKg > 0) {
                return $variantKg;
            }
        }

        $productKg = (float) ($this->product?->kg ?? 0);
        if ($productKg > 0) {
            return $productKg;
        }

        return 1.0;
    }

    public function usesBagCount(): bool
    {
        $unit = $this->product?->unit ?? $this->variant?->product?->unit;

        return !in_array(mb_strtolower(trim((string) $unit)), ['cai', 'cái'], true);
    }

    public function usesPieceUnit(): bool
    {
        return ($this->variant?->product?->unit_label ?? $this->product?->unit_label) === 'Cái';
    }

    public function getExportActualWeightAttribute(): ?float
    {
        $weight = $this->actual_weight ?? $this->packed_weight;
        return $weight === null ? null : max(0, (float) $weight);
    }

    public function getReconciliationPricingQuantityAttribute(): float
    {
        if ((float) ($this->quantity ?? 0) <= 0) {
            return 0.0;
        }

        if (! $this->effective_priced_by_kg) {
            return max(0, (float) $this->quantity);
        }

        return max(0, (float) ($this->actual_weight ?? $this->packed_weight ?? $this->display_total_value));
    }

    public function getWarehousePackedWeightAttribute(): ?float
    {
        $weight = $this->packed_weight ?? $this->actual_weight;
        return $weight === null ? null : max(0, (float) $weight);
    }

    public function accountingPackedQuantity(Order $order): ?float
    {
        if ($this->packed_quantity === null || ! $order->allowsWarehouseQuantityChange((int) ($this->product_id ?? $this->variant?->product_id))) {
            return null;
        }

        return (float) $this->packed_quantity;
    }

    public function accountingWeights(Order $order, bool $hasPackingRecord = false): array
    {
        $delivered = $order->delivered_at !== null || in_array($order->status, $this->deliveryMeasuredStatuses(), true);
        $packed = $this->packed_weight;
        if ($packed === null && ! $delivered && ($hasPackingRecord || in_array($order->status, $this->warehouseMeasuredStatuses(), true))) {
            $packed = $this->actual_weight;
        }

        return [
            'packed_weight' => $packed === null ? null : max(0, (float) $packed),
            'delivered_weight' => $delivered && $this->delivered_weight !== null ? max(0, (float) $this->delivered_weight) : null,
        ];
    }

    public function accountingChargeQuantity(Order $order, bool $hasPackingRecord = false): ?float
    {
        if ((float) $this->quantity <= 0 || ! $this->effective_priced_by_kg) {
            return max(0, (float) $this->quantity);
        }

        $weights = $this->accountingWeights($order, $hasPackingRecord);

        return $this->accounting_adjusted_weight !== null
            ? max(0, (float) $this->accounting_adjusted_weight)
            : ($weights['delivered_weight'] ?? $weights['packed_weight']);
    }

    public function getRequiredPackingWeightAttribute(): float
    {
        $weight = (float) $this->total_weight;

        return round($weight > 0 ? $weight : (float) $this->quantity * $this->effective_unit_weight, 3);
    }

    public function getDisplayTotalValueAttribute(): float
    {
        if ($this->effective_priced_by_kg && (float) $this->total_weight > 0) {
            return round(max(0, (float) $this->total_weight), 3);
        }

        $quantity = (float) ($this->quantity ?? 0);
        $factor = $this->effective_priced_by_kg ? $this->effective_unit_weight : 1;

        return round($quantity * $factor, 3);
    }

    public function getDisplayTotalUnitAttribute(): string
    {
        if ($this->effective_priced_by_kg) {
            return 'kg';
        }

        return $this->product?->unit_label
            ?? $this->variant?->product?->unit_label
            ?? 'Cái';
    }

    public function getDisplayTotalLabelAttribute(): string
    {
        return $this->formatDisplayTotalValue($this->display_total_value) . ' ' . $this->display_total_unit;
    }

    /**
     * Use the measurement belonging to the order's current workflow stage.
     * packed_weight preserves the warehouse measurement, while actual_weight
     * is overwritten with the delivered/customer measurement at delivery.
     */
    public function displayValueForStage(string $status): float
    {
        if ((float) ($this->quantity ?? 0) <= 0) {
            return 0.0;
        }

        if (! $this->effective_priced_by_kg) {
            return max(0, (float) ($this->quantity ?? 0));
        }

        if (in_array($status, $this->deliveryMeasuredStatuses(), true)) {
            if ($this->actual_weight !== null) {
                return max(0, (float) $this->actual_weight);
            }

            if ($this->packed_weight !== null) {
                return max(0, (float) $this->packed_weight);
            }
        }

        if (in_array($status, $this->warehouseMeasuredStatuses(), true)) {
            if ($this->packed_weight !== null) {
                return max(0, (float) $this->packed_weight);
            }

            if ($this->actual_weight !== null) {
                return max(0, (float) $this->actual_weight);
            }
        }

        return (float) $this->display_total_value;
    }

    public function displayLabelForStage(string $status): string
    {
        return $this->formatDisplayTotalValue($this->displayValueForStage($status))
            .' '.$this->display_total_unit;
    }

    public function displaySourceForStage(string $status): string
    {
        if (in_array($status, $this->deliveryMeasuredStatuses(), true)
            && ($this->actual_weight !== null || ! $this->effective_priced_by_kg)
        ) {
            return 'Thực giao / khách cân';
        }

        if (in_array($status, $this->warehouseMeasuredStatuses(), true)
            && $this->effective_priced_by_kg
            && ($this->packed_weight !== null || $this->actual_weight !== null)
        ) {
            return 'Kho cân';
        }

        return 'Theo đơn';
    }

    public function lineTotalForStage(string $status): float
    {
        if ((float) ($this->quantity ?? 0) <= 0) {
            return 0.0;
        }

        if ($this->effective_priced_by_kg) {
            return round($this->displayValueForStage($status) * (float) ($this->price ?? 0), 2);
        }

        return round((float) ($this->quantity ?? 0) * (float) ($this->price ?? 0), 2);
    }

    private function warehouseMeasuredStatuses(): array
    {
        return [
            Order::STATUS_PACKED,
            Order::STATUS_READY_TO_SHIP,
            Order::STATUS_DELIVERING,
            Order::STATUS_IN_DELIVERY,
            'shipping',
            'picked_up',
        ];
    }

    private function deliveryMeasuredStatuses(): array
    {
        return [
            Order::STATUS_DELIVERED,
            Order::STATUS_COMPLETED,
            Order::STATUS_RETURNING,
            Order::STATUS_RETURNED,
            Order::STATUS_RETURNED_COMPLETED,
        ];
    }

    public function getDisplayNameAttribute(): string
    {
        return $this->product?->name
            ?? $this->variant?->product?->name
            ?? $this->imported_name
            ?? $this->variant?->name
            ?? 'Sản phẩm';
    }

    private function formatDisplayTotalValue(float $value): string
    {
        $formatted = number_format($value, 3, ',', '.');

        return rtrim(rtrim($formatted, '0'), ',');
    }

    public function order() { return $this->belongsTo(Order::class); }
    public function accountingSalesEntry() { return $this->belongsTo(AccountingSalesEntry::class); }
    public function product() { return $this->belongsTo(Product::class); }
    public function variant() { return $this->belongsTo(ProductVariant::class, 'product_variant_id'); }
    public function reservations() { return $this->hasMany(InventoryReservation::class); }
    public function packingAverageSize(): float
    {
        $allocations = $this->packingSizeAllocations;
        if ($allocations->isNotEmpty() && (int) $allocations->sum('quantity') === (int) $this->quantity) {
            return (float) $allocations->sum(fn ($allocation) => $allocation->quantity * (float) $allocation->variant?->size)
                / max(1, (int) $this->quantity);
        }

        return (float) ($this->variant?->size ?? 0);
    }

    public function packingSizeAllocations() { return $this->hasMany(OrderItemPackingSizeAllocation::class); }
}
