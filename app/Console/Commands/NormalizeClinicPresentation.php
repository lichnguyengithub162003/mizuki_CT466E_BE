<?php

namespace App\Console\Commands;

use App\Models\Appointment;
use App\Models\EquipmentUnit;
use App\Models\User;
use App\Services\Admin\ClinicDevelopmentIdentity;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class NormalizeClinicPresentation extends Command
{
    protected $signature = 'clinic:normalize-presentation {--apply} {--report=}';

    protected $description = 'Normalize only known generated Clinic display names; dry run by default.';

    public function handle(): int
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->error('Local/testing only.');

            return self::FAILURE;
        }
        if (app()->environment('local')) {
            $db = DB::connection();
            if ($db->getDriverName() !== 'mysql' || ! in_array($db->getConfig('host'), ['localhost', '127.0.0.1', '::1'], true)
                || $db->selectOne('SELECT DATABASE() AS db')->db !== 'mizuki_db') {
                $this->error('Unexpected database.');

                return self::FAILURE;
            }
        }
        $apply = (bool) $this->option('apply');
        $report = ['apply' => $apply, 'customers' => 0, 'technicians' => 0, 'units' => 0, 'snapshots' => 0, 'preserved_custom_names' => 0];
        $users = User::query()->where('email', 'like', 'clinic-multibranch-v1.%@demo.invalid')->get()
            ->filter(fn ($u) => ClinicDevelopmentIdentity::generatedEmail($u->email));
        $units = EquipmentUnit::with('equipmentType')->where(fn ($q) => $q->where('notes', 'like', 'clinic-multibranch-v1;%')
            ->orWhere('notes', 'like', 'clinic-resources-v2-enrichment:%'))->get();
        $appointments = Appointment::where('customer_note', 'like', 'clinic-multibranch-v1:%')->get();
        if ($apply) {
            $path = storage_path('app/private/clinic-backups/presentation-'.now()->format('Ymd-His-u').'.json');
            if (! is_dir(dirname($path))) {
                mkdir(dirname($path), 0700, true);
            }
            file_put_contents($path, json_encode(['users' => $users->map->only(['id', 'name', 'email'])->all(),
                'units' => $units->map->only(['id', 'name', 'asset_code', 'notes'])->all(),
                'appointments' => $appointments->map->only(['id', 'customer_name', 'staff_note', 'customer_note'])->all()], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
            $report['backup'] = $path;
        }
        $work = function () use ($users, $units, $appointments, $apply, &$report): void {
            foreach ($users as $user) {
                if (! preg_match('/^DEMO (Khách|Kỹ thuật viên)/u', $user->name)) {
                    $report['preserved_custom_names']++;

                    continue;
                }
                $name = ClinicDevelopmentIdentity::name($user->email);
                foreach ($appointments->where('user_id', $user->id) as $appointment) {
                    if ($appointment->customer_name === $user->name) {
                        if ($apply) {
                            DB::table('appointments')->where('id', $appointment->id)->update(['customer_name' => $name]);
                        }
                        $report['snapshots']++;
                    }
                }
                if ($apply) {
                    DB::table('users')->where('id', $user->id)->where('name', $user->name)->update(['name' => $name]);
                }
                $report[$user->role->value === 'technician' ? 'technicians' : 'customers']++;
            }
            foreach ($units as $unit) {
                if ($unit->equipmentType === null || ! preg_match('/^\[?DEMO\]?\s/u', $unit->name)) {
                    continue;
                }
                if ($apply) {
                    DB::table('equipment_units')->where('id', $unit->id)->where('name', $unit->name)->update(['name' => $unit->equipmentType->name]);
                }
                $report['units']++;
            }
        };
        if ($apply) {
            DB::transaction($work);
        } else {
            $work();
        }
        $json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if ($this->option('report')) {
            file_put_contents($this->option('report'), $json);
        }
        $this->line($json);

        return self::SUCCESS;
    }
}
