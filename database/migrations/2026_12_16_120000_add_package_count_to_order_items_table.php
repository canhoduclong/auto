<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('order_items', 'package_count')) {
            Schema::table('order_items', function (Blueprint $table) {
                $table->unsignedInteger('package_count')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropColumns('order_items', ['package_count']);
    }
};
