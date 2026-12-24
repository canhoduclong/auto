<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->boolean('sale_price_fixed')->default(false);
        });
        Schema::table('product_variants', function (Blueprint $table): void {
            $table->boolean('sale_price_fixed_override')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->dropColumn('sale_price_fixed');
        });
        Schema::table('product_variants', function (Blueprint $table): void {
            $table->dropColumn('sale_price_fixed_override');
        });
    }
};
