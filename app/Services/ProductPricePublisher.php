<?php

namespace App\Services;

use App\Models\ProductPriceLog;
use App\Models\ProductPriceRule;
use App\Models\ProductVariant;
use Carbon\Carbon;

class ProductPricePublisher
{
    public function publish(
        ProductVariant $variant,
        float $newPrice,
        float $newMinPrice,
        string $effectiveDate,
        string $reason,
        ?int $actorId,
    ): bool {
        $currentRule = $variant->priceRules()
            ->where(function ($query) use ($effectiveDate) {
                $query->whereNull('start_date')
                    ->orWhereDate('start_date', '<=', $effectiveDate);
            })
            ->where(function ($query) use ($effectiveDate) {
                $query->whereNull('end_date')
                    ->orWhereDate('end_date', '>=', $effectiveDate);
            })
            ->orderByDesc('start_date')
            ->orderByDesc('id')
            ->first();

        $oldPrice = (float) ($currentRule?->price ?? $variant->final_price ?? 0);

        if (
            $currentRule
            && (float) $currentRule->price === $newPrice
            && (float) ($currentRule->min_price ?? 0) === $newMinPrice
        ) {
            return false;
        }

        $variant->priceRules()
            ->where(function ($query) use ($effectiveDate) {
                $query->whereNull('start_date')
                    ->orWhereDate('start_date', '<=', $effectiveDate);
            })
            ->where(function ($query) use ($effectiveDate) {
                $query->whereNull('end_date')
                    ->orWhereDate('end_date', '>=', $effectiveDate);
            })
            ->update([
                'end_date' => Carbon::parse($effectiveDate)->subDay()->toDateString(),
            ]);

        $nextRule = $variant->priceRules()
            ->whereDate('start_date', '>', $effectiveDate)
            ->orderBy('start_date')
            ->first();

        $endDate = null;
        if ($nextRule && !empty($nextRule->start_date)) {
            $endDate = Carbon::parse($nextRule->start_date)->subDay()->toDateString();
        }

        $newRule = ProductPriceRule::create([
            'product_variant_id' => $variant->id,
            'reason' => $reason,
            'price' => $newPrice,
            'min_price' => $newMinPrice,
            'start_date' => $effectiveDate,
            'end_date' => $endDate,
            'created_by' => $actorId,
        ]);

        ProductPriceLog::create([
            'product_variant_id' => $variant->id,
            'price_rule_id' => $newRule->id,
            'old_price' => $oldPrice,
            'new_price' => $newPrice,
            'applied_at' => now(),
            'applied_by' => $actorId,
            'user_id' => $actorId,
        ]);

        return true;
    }
}
