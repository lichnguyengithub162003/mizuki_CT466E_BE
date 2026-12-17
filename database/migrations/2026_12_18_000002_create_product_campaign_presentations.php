<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_campaigns', function (Blueprint $t): void {
            $t->id();
            $t->string('name');
            $t->foreignId('brand_id')->nullable()->constrained()->restrictOnDelete();
            $t->string('preset', 20)->default('featured');
            $t->string('badge', 60)->nullable();
            $t->string('placement', 30)->default('catalog');
            $t->unsignedInteger('priority')->default(0);
            $t->timestamp('starts_at');
            $t->timestamp('ends_at');
            $t->boolean('is_active')->default(false);
            $t->timestamps();
            $t->index(['is_active', 'starts_at', 'ends_at']);
        });
        Schema::create('product_campaign_items', function (Blueprint $t): void {
            $t->foreignId('product_id')->constrained()->restrictOnDelete();
            $t->foreignId('product_campaign_id')->constrained()->cascadeOnDelete();
            $t->primary(['product_id', 'product_campaign_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_campaign_items');
        Schema::dropIfExists('product_campaigns');
    }
};
