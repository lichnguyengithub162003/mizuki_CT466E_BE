<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->foreignId('representative_variant_id')->nullable()->constrained('product_variants')->nullOnDelete();
        });
        Schema::create('product_regroup_operations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('intent_hash', 64);
            $table->json('result');
            $table->timestamp('created_at')->useCurrent();
        });
        Schema::create('product_regroup_aliases', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('source_product_id')->unique()->constrained('products')->restrictOnDelete();
            $table->string('slug')->unique();
            $table->foreignId('product_variant_id')->constrained('product_variants')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_regroup_aliases');
        Schema::dropIfExists('product_regroup_operations');
        Schema::table('products', fn (Blueprint $table) => $table->dropConstrainedForeignId('representative_variant_id'));
    }
};
