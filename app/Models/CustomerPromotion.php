<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CustomerPromotion extends Model
{
    use HasFactory;

    protected $fillable = [
        'customer_id',
        'product_id',
        'description',
        'discount_percent',
        'starts_at',
        'ends_at',
        'active',
    ];

    protected $casts = [
        'discount_percent' => 'decimal:2',
        'starts_at' => 'date',
        'ends_at' => 'date',
        'active' => 'boolean',
    ];

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}
