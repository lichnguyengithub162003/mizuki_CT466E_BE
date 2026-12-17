<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->string('code', 40)->nullable()->unique();
            $table->string('status', 20)->nullable()->index();
            $table->unsignedBigInteger('category_id')->nullable()->change();
            $table->unsignedBigInteger('brand_id')->nullable()->change();
        });
        Schema::table('product_images', function (Blueprint $table): void {
            $table->string('role', 20)->default('gallery')->index();
        });
        Schema::create('product_management_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 40);
            $table->json('changes')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        // Nullable identity relationships remain compatible with saved drafts; rollback must not discard drafts.
        Schema::dropIfExists('product_management_events');
        Schema::table('product_images', fn (Blueprint $table) => $table->dropColumn('role'));
        Schema::table('products', function (Blueprint $table): void {
            $table->dropColumn(['code', 'status']);
        });
    }
};
