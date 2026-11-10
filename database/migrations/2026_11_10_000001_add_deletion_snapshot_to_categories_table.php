<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('categories', function (Blueprint $table): void {
            $table->unsignedBigInteger('deleted_from_parent_id')->nullable();
            $table->boolean('delete_snapshot_captured')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('categories', function (Blueprint $table): void {
            $table->dropColumn(['deleted_from_parent_id', 'delete_snapshot_captured']);
        });
    }
};
