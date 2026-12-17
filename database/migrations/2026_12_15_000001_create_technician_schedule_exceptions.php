<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('technician_schedule_exceptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('technician_id')->constrained('users')->restrictOnDelete();
            $table->date('date');
            $table->string('mode', 16);
            $table->json('intervals');
            $table->string('reason', 500)->nullable();
            $table->timestamps();
            $table->unique(['technician_id', 'date'], 'tech_schedule_exception_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('technician_schedule_exceptions');
    }
};
