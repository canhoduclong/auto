<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->bigInteger('selling_price_markup')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::table('customers')->where('selling_price_markup', '<', 0)->exists()) {
            throw new RuntimeException('Cannot restore an unsigned column while customer price reductions exist.');
        }

        Schema::table('customers', function (Blueprint $table) {
            $table->unsignedBigInteger('selling_price_markup')->nullable()->change();
        });
    }
};
