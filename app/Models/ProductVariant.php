<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class ProductVariant extends Model
{
    use HasFactory;
    protected $fillable = ['product_id', 'sku', 'inventory_name', 'name', 'slug', 'size', 'quality', 'production_date', 'stock', 'kg', 'is_priced_by_kg', 'sale_price_fixed_override', 'sort_order']; // đã có sku, giá xử lý qua priceRules

    protected $casts = [
        'kg' => 'float',
        'is_priced_by_kg' => 'boolean',
        'sale_price_fixed_override' => 'boolean',
        'status' => 'boolean',
        'sort_order' => 'integer',
    ];

    public function isSalePriceFixed(): bool
    {
        if ($this->sale_price_fixed_override !== null) {
            return (bool) $this->sale_price_fixed_override;
        }

        return (bool) ($this->product?->sale_price_fixed ?? false);
    }

    public function scopeWithAvailableStock(Builder $query): Builder
    {
        return $query->addSelect([
            'available_stock' => Inventory::query()
                ->selectRaw('COALESCE(SUM(quantity - reserved_quantity), 0)')
                ->whereColumn('product_variant_id', 'product_variants.id'),
        ]);
    }

    public function scopeInStock(Builder $query): Builder
    {
        return $query->whereHas('inventories', function ($inventoryQuery) {
            $inventoryQuery->whereRaw('(quantity - reserved_quantity) > 0');
        });
    }

    protected static function booted(): void
    {
        static::creating(function (ProductVariant $variant) {
            if (!empty($variant->slug)) {
                return;
            }

            $productName = $variant->product?->name ?? 'variant';
            $sku = $variant->sku ?? '';
            $size = $variant->size ?? '';
            $attributes = [$productName, $sku, $size];

            $baseSlug = Str::slug(implode('-', array_filter($attributes, fn ($value) => filled($value))));
            $baseSlug = $baseSlug !== '' ? $baseSlug : 'variant';

            $slug = $baseSlug;
            $suffix = 2;

            while (static::where('slug', $slug)->exists()) {
                $slug = $baseSlug . '-' . $suffix;
                $suffix++;
            }

            $variant->slug = $slug;
        });
    }
 
    public function taxPercentFor(string $entityType = 'other'): ?string
    {
        $column = ProductTaxRate::ENTITY_COLUMNS[$entityType] ?? throw new \InvalidArgumentException('Nhóm pháp nhân không hợp lệ.');
        return $this->product?->$column;
    }

    public function getTaxPercentAttribute(): ?string
    {
        return $this->product?->tax_percent;
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    // Alias used by warehouse product page to load stock per variant.
    public function inventory()
    {
        return $this->hasMany(Inventory::class, 'product_variant_id');
    }

    public function inventories()
    {
        return $this->hasMany(Inventory::class, 'product_variant_id');
    }

    public function getAvailableStockAttribute(): int
    {
        if (array_key_exists('available_stock', $this->attributes)) {
            return max(0, (int) $this->attributes['available_stock']);
        }

        if ($this->relationLoaded('inventories')) {
            return (int) $this->inventories->sum(function (Inventory $inventory) {
                return max(0, (int) $inventory->quantity - (int) $inventory->reserved_quantity);
            });
        }

        return (int) $this->inventories()
            ->selectRaw('COALESCE(SUM(quantity - reserved_quantity), 0) as available_sum')
            ->value('available_sum');
    }

    public function values()
    {
        return $this->belongsToMany(AttributeValue::class, 'product_variant_values', 'product_variant_id', 'product_attribute_value_id');
    }

    public function priceRules()
    {
        return $this->hasMany(ProductPriceRule::class);
    }

    public function priceLogs()
    {
        return $this->hasMany(ProductPriceLog::class);
    }

    public function latestPriceLog()
    {
        return $this->hasOne(ProductPriceLog::class)->latestOfMany('applied_at');
    }

    public function latestPriceRule()
    {
        return $this->hasOne(ProductPriceRule::class, 'product_variant_id')
            ->where(function ($q) {
                $q->whereNull('start_date')
                    ->orWhereDate('start_date', '<=', now()->toDateString());
            })
            ->where(function ($q) {
                $q->whereNull('end_date')
                    ->orWhereDate('end_date', '>=', now()->toDateString());
            })
            // Match the price board: prefer a published positive price that is still valid.
            ->orderByRaw('CASE WHEN price > 0 THEN 0 ELSE 1 END')
            ->orderByDesc('start_date')
            ->orderByDesc('id');
    }

    public function componentRatios()
    {
        return $this->hasMany(ProductComponentRatio::class, 'source_product_variant_id');
    }

    public function asComponentRatios()
    {
        return $this->hasMany(ProductComponentRatio::class, 'component_product_variant_id');
    }

    // helper: lấy giá cuối cùng
    public function getFinalPriceAttribute()
    {
        $activeRulePrice = $this->latestPriceRule()->value('price');

        if ($activeRulePrice !== null) {
            return (float) $activeRulePrice;
        }

        if (array_key_exists('price', $this->attributes) && $this->attributes['price'] !== null) {
            return (float) $this->attributes['price'];
        }

        return (float) ($this->product?->default_price ?? $this->product?->price ?? 0);
    }

    public function sellingPriceForCustomer(?Customer $customer): float
    {
        $rule = $this->latestPriceRule;
        return \App\Support\OrderPriceBounds::forCustomer(
            (float) ($rule?->price ?? $this->final_price),
            \App\Support\OrderPriceBounds::minimum((float) ($rule?->min_price ?? 0)),
            (int) $customer?->selling_price_markup,
        );
    }

    public function getUnitLabelAttribute(): string
    {
        return strtolower($this->product?->unit_label ?? 'cai');
    }

    /** Unit weight for order entry; a numeric size is kg per item, never a line total. */
    public function getOrderUnitWeightAttribute(): float
    {
        $size = trim((string) $this->size);
        if (preg_match('/^(\d+(?:[.,]\d+)?)\s*(kg|g)?$/iu', $size, $matches)) {
            $weight = (float) str_replace(',', '.', $matches[1]);
            if (strtolower($matches[2] ?? '') === 'g') {
                $weight /= 1000;
            }
            if ($weight > 0) {
                return round($weight, 3);
            }
        }

        return (float) $this->effective_kg;
    }

    public function getEffectiveKgAttribute(): float
    {
        $variantKg = (float) ($this->kg ?? 0);
        if ($variantKg > 0) {
            return $variantKg;
        }

        $productKg = (float) ($this->product?->kg ?? 0);
        if ($productKg > 0) {
            return $productKg;
        }

        return 1.0;
    }

    public function getEffectivePricedByKgAttribute(): bool
    {
        $unit = mb_strtolower(trim((string) ($this->product?->unit ?? '')));
        if (in_array($unit, ['cai', 'cái', 'bo', 'bộ', 'banh', 'bánh'], true)) {
            return false;
        }

        if ($this->is_priced_by_kg !== null) {
            return (bool) $this->is_priced_by_kg;
        }

        return (bool) ($this->product?->is_priced_by_kg ?? true);
    }

    public function mediaLinks()
    {
        return $this->morphMany(MediaLink::class, 'model');
    }

    public function mediaLink()
    {
        return $this->morphOne(MediaLink::class, 'model')->where('role', 'variant')->with('media');
    }

    public function avatar()
    {
        return $this->mediaLink();
    }

    public function getMediaAttribute()
    {
        return $this->mediaLink?->media;
    }

    public function getMediaIdAttribute()
    {
        return $this->mediaLink?->media_id;
    }

    public function getMediaUrlAttribute()
    {
        return $this->media?->url;
    }

}
