<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('warehouse_quantity_change_default')->default(false);
        });

        DB::table('products')
            ->where('slug', 'vit-bong')
            ->orWhere('name', 'Vịt bọng')
            ->orWhere('name', 'like', 'Vịt bọng %')
            ->update(['warehouse_quantity_change_default' => true]);
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('warehouse_quantity_change_default');
        });
    }
};
