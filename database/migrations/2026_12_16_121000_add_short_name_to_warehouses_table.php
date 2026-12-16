<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('warehouses', 'short_name')) {
            Schema::table('warehouses', function (Blueprint $table) {
                $table->string('short_name', 20)->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropColumns('warehouses', ['short_name']);
    }
};
