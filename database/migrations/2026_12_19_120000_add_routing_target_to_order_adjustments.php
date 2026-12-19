<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_adjustments', function (Blueprint $table) {
            $table->string('routing_target', 20)->nullable()->after('workflow_code');
        });
    }

    public function down(): void
    {
        Schema::table('order_adjustments', function (Blueprint $table) {
            $table->dropColumn('routing_target');
        });
    }
};
