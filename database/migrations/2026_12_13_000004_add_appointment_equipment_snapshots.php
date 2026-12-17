<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('appointments', fn (Blueprint $table) => $table->timestamp('equipment_snapshot_captured_at')->nullable());
        Schema::create('appointment_equipment_requirements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('appointment_id')->constrained()->restrictOnDelete();
            $table->foreignId('equipment_type_id')->index()->constrained()->restrictOnDelete();
            $table->unsignedInteger('quantity');
            $table->timestamps();
            $table->unique(['appointment_id', 'equipment_type_id'], 'appointment_equipment_type_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('appointment_equipment_requirements');
        Schema::table('appointments', fn (Blueprint $table) => $table->dropColumn('equipment_snapshot_captured_at'));
    }
};
