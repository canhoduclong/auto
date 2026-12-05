<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Collection;

class CeoSellingPriceService
{
    public const MIN_DISCOUNT = 2000;

    public function wholeProducts()
    {
        return Product::query()->where('status', true)->where('product_type', Product::TYPE_WHOLE)
            ->whereHas('variants', fn ($query) => $query->where('status', true));
    }

    public function rows(Product $whole): Collection
    {
        $whole->load([
            'variants' => fn ($query) => $query->where('status', true)->orderBy('sort_order')->orderBy('id'),
            'variants.componentRatios',
            'cuttingComponentVariants.product',
        ]);

        $recipeIds = collect($whole->cutting_product_targets ?? [])->keys()
            ->merge(collect($whole->cutting_product_targets ?? [])->flatten())->unique();
        $ratios = $whole->variants->flatMap->componentRatios->groupBy('component_product_variant_id');
        $components = ProductVariant::query()->with(['product', 'latestPriceRule'])
            ->where('status', true)
            ->whereHas('product', fn ($query) => $query->where('status', true)->where('product_type', Product::TYPE_CUT))
            ->where(fn ($query) => $query->whereIn('product_id', $recipeIds)
                ->orWhereIn('id', $whole->cuttingComponentVariants->modelKeys())
                ->orWhereIn('id', $ratios->keys()))
            ->orderBy('sort_order')->orderBy('id')->get();

        $recipeRemainders = collect();
        foreach (array_keys($whole->cutting_product_targets ?? []) as $mainId) {
            try {
                $recipeRemainders->put($mainId, $whole->cuttingPercentagesForTarget((int) $mainId)[$mainId] ?? null);
            } catch (\RuntimeException) {
                $recipeRemainders->put($mainId, null);
            }
        }

        $whole->variants->each->setRelation('product', $whole);
        $whole->variants->load('latestPriceRule');

        return $whole->variants->mapWithKeys(fn (ProductVariant $variant) => [
            $variant->id => $this->row($variant, 100.0, true),
        ])->union($components->mapWithKeys(function (ProductVariant $variant) use ($recipeRemainders, $ratios) {
            $legacy = $ratios->get($variant->id, collect())->pluck('percentage')->map(fn ($value) => (float) $value)
                ->filter(fn ($value) => $value > 0)->unique();
            $percentage = $variant->product->cutting_percentage
                ?? ($recipeRemainders->has($variant->product_id)
                    ? $recipeRemainders->get($variant->product_id)
                    : ($legacy->count() === 1 ? $legacy->first() : null));

            return [$variant->id => $this->row($variant, $percentage)];
        }));
    }

    private function row(ProductVariant $variant, ?float $percentage, bool $whole = false): array
    {
        $byKg = $variant->effective_priced_by_kg;

        return [
            'variant' => $variant,
            'whole' => $whole,
            'percentage' => $percentage,
            'factor' => $percentage > 0 ? $percentage / 100 * ($byKg ? 1 : $variant->order_unit_weight) : null,
            'unit' => $byKg ? 'kg' : $variant->unit_label,
            'current' => (float) ($variant->latestPriceRule?->price ?? $variant->final_price),
        ];
    }

    public function monthlyAverages(Collection $rows, CompletedSalesJournalService $journal): Collection
    {
        $today = today();

        return $journal->all($today->copy()->subMonthNoOverflow()->addDay()->toDateString(), $today->toDateString(),
            variantIds: $rows->keys()->all())
            ->filter(fn ($entry) => $entry->entry_type === 'product'
                && $rows->has($entry->product_variant_id) && $entry->total_quantity > 0 && $entry->unit_price > 0
                && $entry->priced_by_kg === $rows[$entry->product_variant_id]['variant']->effective_priced_by_kg)
            ->groupBy('product_variant_id')
            ->map(fn (Collection $entries) => $entries->sum('total_amount') / $entries->sum('total_quantity'));
    }
}
