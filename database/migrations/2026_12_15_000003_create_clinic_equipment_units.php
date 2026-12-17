<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('clinic_equipment_codes')->insert(['id' => 2, 'next_number' => 1]);
        Schema::create('equipment_units', function (Blueprint $table): void {
            $table->id();
            $table->string('asset_code', 64)->unique();
            $table->foreignId('equipment_type_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->string('name');
            foreach (['manufacturer', 'model', 'serial_number'] as $field) {
                $table->string($field)->nullable();
            }
            foreach (['acquired_on', 'commissioned_on', 'warranty_until', 'next_maintenance_on'] as $field) {
                $table->date($field)->nullable();
            }
            $table->unsignedSmallInteger('expected_life_months')->nullable();
            $table->string('status', 16)->default('active');
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index(['branch_id', 'equipment_type_id', 'status'], 'equipment_units_pool_status');
        });

        Schema::create('equipment_unit_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('equipment_unit_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('kind', 24);
            $table->string('previous_status', 16)->nullable();
            $table->string('new_status', 16)->nullable();
            $table->text('reason')->nullable();
            $table->dateTime('starts_at')->nullable();
            $table->dateTime('ends_at')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->dateTime('expected_restoration_at')->nullable();
            $table->text('resolution_notes')->nullable();
            $table->timestamps();
            $table->index(['equipment_unit_id', 'kind', 'starts_at'], 'unit_events_kind_start');
        });

        Schema::table('equipment_types', function (Blueprint $table): void {
            foreach (['english_name', 'technology_family', 'image_url'] as $field) {
                $table->string($field, $field === 'image_url' ? 2048 : 255)->nullable();
            }
            foreach (['overview', 'operating_principle', 'technical_characteristics', 'operating_guidance', 'safety_precautions', 'maintenance_guidance'] as $field) {
                $table->text($field)->nullable();
            }
            $table->unsignedSmallInteger('recommended_operator_count')->nullable();
            $table->json('reference_sources')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('equipment_types', fn (Blueprint $table) => $table->dropColumn([
            'english_name', 'technology_family', 'image_url', 'overview', 'operating_principle',
            'technical_characteristics', 'operating_guidance', 'safety_precautions',
            'maintenance_guidance', 'recommended_operator_count', 'reference_sources',
        ]));
        Schema::dropIfExists('equipment_unit_events');
        Schema::dropIfExists('equipment_units');
        DB::table('clinic_equipment_codes')->where('id', 2)->delete();
    }
};
