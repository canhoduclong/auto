<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('warehouse_notes')) {
            Schema::create('warehouse_notes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id');
                $table->date('note_date');
                $table->string('title', 200);
                $table->text('content')->nullable();
                $table->date('appointment_date')->nullable();
                $table->boolean('appointment_completed')->default(false);
                $table->timestamps();
            });
        }

        // MySQL can retain the table if an earlier index or foreign key statement failed.
        $dateColumns = ['user_id', 'note_date', 'id'];
        $appointmentColumns = ['user_id', 'appointment_completed', 'appointment_date'];
        $hasDateIndex = Schema::hasIndex('warehouse_notes', $dateColumns);
        $hasAppointmentIndex = Schema::hasIndex('warehouse_notes', $appointmentColumns);
        $hasUserForeignKey = collect(Schema::getForeignKeys('warehouse_notes'))
            ->contains(fn (array $key) => $key['columns'] === ['user_id'] && $key['foreign_columns'] === ['id']);

        Schema::table('warehouse_notes', function (Blueprint $table) use ($dateColumns, $appointmentColumns, $hasDateIndex, $hasAppointmentIndex, $hasUserForeignKey) {
            if (!$hasDateIndex) {
                $table->index($dateColumns, 'warehouse_notes_user_date_idx');
            }
            if (!$hasAppointmentIndex) {
                $table->index($appointmentColumns, 'warehouse_notes_user_appointment_idx');
            }
            if (!$hasUserForeignKey) {
                $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('warehouse_notes');
    }
};
