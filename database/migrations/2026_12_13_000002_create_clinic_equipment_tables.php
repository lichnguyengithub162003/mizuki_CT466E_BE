<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('equipment_types', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 50)->unique();
            $table->string('name');
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();
        });
        Schema::create('branch_equipment_capacities', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('equipment_type_id')->index()->constrained()->restrictOnDelete();
            $table->unsignedInteger('quantity');
            $table->timestamps();
            $table->unique(['branch_id', 'equipment_type_id']);
        });
        Schema::create('service_equipment_requirements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('service_id')->constrained()->restrictOnDelete();
            $table->foreignId('equipment_type_id')->index()->constrained()->restrictOnDelete();
            $table->unsignedInteger('quantity');
            $table->timestamps();
            $table->unique(['service_id', 'equipment_type_id'], 'service_equipment_type_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_equipment_requirements');
        Schema::dropIfExists('branch_equipment_capacities');
        Schema::dropIfExists('equipment_types');
    }
};
