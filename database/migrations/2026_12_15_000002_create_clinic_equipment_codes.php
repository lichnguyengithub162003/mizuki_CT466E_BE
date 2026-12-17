<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clinic_equipment_codes', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedBigInteger('next_number');
        });
        DB::table('clinic_equipment_codes')->insert(['id' => 1, 'next_number' => 1]);
    }

    public function down(): void
    {
        Schema::dropIfExists('clinic_equipment_codes');
    }
};
