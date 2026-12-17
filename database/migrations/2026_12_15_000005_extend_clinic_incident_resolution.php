<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('appointment_equipment_incidents', function (Blueprint $table): void {
            $table->unsignedBigInteger('equipment_unit_event_id')->nullable()->change();
            $table->string('kind', 32)->default('equipment');
            $table->foreignId('technician_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('reason')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('resolution_notes')->nullable();
        });
    }

    public function down(): void
    {
        // Technician incidents have no equipment event. Do not destroy their history on rollback.
        if (DB::table('appointment_equipment_incidents')->whereNull('equipment_unit_event_id')->exists()) {
            throw new RuntimeException('Cannot roll back while technician incident history exists.');
        }
        Schema::table('appointment_equipment_incidents', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('technician_id');
            $table->dropConstrainedForeignId('resolved_by');
            $table->dropColumn(['kind', 'reason', 'resolution_notes']);
            $table->unsignedBigInteger('equipment_unit_event_id')->nullable(false)->change();
        });
    }
};
