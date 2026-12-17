<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branch_equipment_capacities', function (Blueprint $table): void {
            $table->timestamp('managed_at')->nullable();
        });
        // SQL preview must not open transactions or read production data.
        if (DB::pretending()) {
            return;
        }
        // Preserve legacy quantities, even ambiguous mixed rows; only mark the authoritative inventory mode.
        DB::transaction(function (): void {
            foreach (DB::table('equipment_units')->select('branch_id', 'equipment_type_id')->distinct()->get() as $pool) {
                $query = DB::table('branch_equipment_capacities')->where('branch_id', $pool->branch_id)->where('equipment_type_id', $pool->equipment_type_id);
                if ($query->exists()) {
                    $query->update(['managed_at' => now()]);
                } else {
                    DB::table('branch_equipment_capacities')->insert([
                        'branch_id' => $pool->branch_id, 'equipment_type_id' => $pool->equipment_type_id,
                        'quantity' => 0, 'managed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('branch_equipment_capacities', fn (Blueprint $table) => $table->dropColumn('managed_at'));
    }
};
