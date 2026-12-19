<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('approval_steps', function (Blueprint $table) {
            $table->unsignedBigInteger('assigned_user_id')->nullable()->index();
            $table->boolean('parallel')->default(false);
            $table->timestamp('retired_at')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('approval_steps')->whereNotNull('assigned_user_id')->orWhereNotNull('retired_at')->exists()) {
            throw new RuntimeException('Cần giữ thông tin phân công và lịch sử duyệt đơn.');
        }
        Schema::table('approval_steps', fn (Blueprint $table) => $table->dropColumn(['assigned_user_id', 'parallel', 'retired_at']));
    }
};
