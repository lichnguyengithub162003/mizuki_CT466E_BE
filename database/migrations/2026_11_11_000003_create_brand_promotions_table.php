<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('brand_promotions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('brand_id')->constrained('brands');
            $table->foreignId('promotion_id')->constrained('promotions');
            $table->boolean('show_on_storefront')->default(false);
            $table->timestamps();
            $table->unique(['brand_id', 'promotion_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('brand_promotions');
    }
};
