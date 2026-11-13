<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('brands', function (Blueprint $table): void {
            $table->string('status', 16)->default('published')->index();
            $table->string('origin_country', 100)->nullable();
            $table->string('official_website', 2048)->nullable();
            $table->unsignedSmallInteger('established_year')->nullable();
            $table->string('partner_name')->nullable();
            $table->string('partner_relationship', 32)->nullable();
            $table->date('partnership_started_at')->nullable();
            $table->date('joined_at')->nullable();
            $table->string('seo_title')->nullable();
            $table->text('seo_description')->nullable();
            $table->timestamp('availability_changed_at')->nullable();
            $table->json('storefront_published')->nullable();
            $table->json('storefront_draft')->nullable();
        });

        DB::table('brands')->where('is_active', false)->update(['status' => 'hidden']);

        Schema::table('products', function (Blueprint $table): void {
            $table->timestamp('availability_changed_at')->nullable();
            $table->unsignedInteger('brand_featured_sort_order')->nullable()->index();
        });

        Schema::create('brand_deletion_batches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('brand_id')->constrained('brands');
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('mode', 24);
            $table->unsignedInteger('affected_product_count');
            $table->timestamps();
        });

        Schema::create('brand_deletion_products', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('batch_id')->constrained('brand_deletion_batches')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products');
            $table->timestamp('deleted_at');
            $table->unique(['batch_id', 'product_id']);
        });

        Schema::create('brand_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('brand_id')->constrained('brands');
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 48);
            $table->json('changes')->nullable();
            $table->timestamps();
            $table->index(['brand_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('brand_events');
        Schema::dropIfExists('brand_deletion_products');
        Schema::dropIfExists('brand_deletion_batches');
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn(['availability_changed_at', 'brand_featured_sort_order']));
        Schema::table('brands', fn (Blueprint $table) => $table->dropColumn([
            'status', 'origin_country', 'official_website', 'established_year', 'partner_name',
            'partner_relationship', 'partnership_started_at', 'joined_at', 'seo_title',
            'seo_description', 'availability_changed_at', 'storefront_published', 'storefront_draft',
        ]));
    }
};
