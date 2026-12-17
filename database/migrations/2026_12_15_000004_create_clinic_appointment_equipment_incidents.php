<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('appointment_equipment_incidents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('appointment_id')->constrained()->restrictOnDelete();
            $table->foreignId('equipment_unit_event_id')->constrained()->restrictOnDelete();
            $table->uuid('notification_id')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->unique(['appointment_id', 'equipment_unit_event_id'], 'appt_equipment_incident_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('appointment_equipment_incidents');
    }
};
