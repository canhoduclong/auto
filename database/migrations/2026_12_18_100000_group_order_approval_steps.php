<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE approval_orders MODIFY status ENUM('pending','approved','rejected','skipped') NOT NULL DEFAULT 'pending'");
        Schema::table('approval_steps', function (Blueprint $table) {
            $table->unsignedInteger('approval_level')->nullable();
            $table->boolean('any_approver')->default(false);
        });
    }

    public function down(): void
    {
        if (DB::table('approval_steps')->whereNotNull('approval_level')->exists()
            || DB::table('approval_orders')->where('status', 'skipped')->exists()) {
            throw new RuntimeException('Đã có quy trình nhiều cấp, cần giữ thông tin cấp duyệt.');
        }
        Schema::table('approval_steps', fn (Blueprint $table) => $table->dropColumn(['approval_level', 'any_approver']));
        DB::statement("ALTER TABLE approval_orders MODIFY status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending'");
    }
};
