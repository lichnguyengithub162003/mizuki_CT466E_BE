<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('equipment_types', fn (Blueprint $table) => $table->json('image_provenance')->nullable());
        Schema::table('services', function (Blueprint $table): void {
            $table->json('image_provenance')->nullable();
            $table->json('equipment_review')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('equipment_types', fn (Blueprint $table) => $table->dropColumn('image_provenance'));
        Schema::table('services', fn (Blueprint $table) => $table->dropColumn(['image_provenance', 'equipment_review']));
    }
};
