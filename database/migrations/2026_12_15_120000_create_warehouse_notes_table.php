<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('warehouse_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('note_date');
            $table->string('title', 200);
            $table->text('content')->nullable();
            $table->date('appointment_date')->nullable();
            $table->boolean('appointment_completed')->default(false);
            $table->timestamps();

            $table->index(['user_id', 'note_date', 'id']);
            $table->index(['user_id', 'appointment_completed', 'appointment_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('warehouse_notes');
    }
};
