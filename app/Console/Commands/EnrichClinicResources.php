<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Http\Controllers\Api\V1\Admin\EquipmentUnitController;
use App\Models\Branch;
use App\Models\BranchEquipmentCapacity;
use App\Models\EquipmentType;
use App\Models\EquipmentUnit;
use App\Models\Service;
use App\Models\User;
use App\Services\Admin\ClinicCatalogEvidence;
use App\Services\Admin\EquipmentManagementService;
use App\Services\ClinicBookingCapacityService;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EnrichClinicResources extends Command
{
    protected $signature = 'clinic:enrich-resources {--apply : Write verified mappings and clearly marked demo assets} {--report= : JSON coverage report path}';

    protected $description = 'Dry-run by default; additive reviewed Clinic equipment enrichment without overwriting manually maintained data.';

    public function handle(ClinicCatalogEvidence $evidence, EquipmentManagementService $equipment): int
    {
        $apply = (bool) $this->option('apply');
        if ($apply && ! app()->environment(['local', 'testing'])) {
            $this->error('Apply is restricted to local/testing environments.');

            return self::FAILURE;
        }
        if ($apply && $this->option('report') && ! is_dir(dirname((string) $this->option('report')))) {
            $this->error('Report directory does not exist; no database writes.');

            return self::FAILURE;
        }
        if ($apply && app()->environment('local')) {
            $connection = DB::connection();
            if ($connection->getDriverName() !== 'mysql'
                || ! in_array($connection->getConfig('host'), ['localhost', '127.0.0.1', '::1'], true)
                || $connection->selectOne('SELECT DATABASE() AS db')->db !== 'mizuki_db') {
                $this->error('Unexpected development database; no writes.');

                return self::FAILURE;
            }
            $directory = storage_path('app/private/clinic-backups');
            if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
                throw new \RuntimeException('Cannot create Clinic backup directory; no writes.');
            }
            $before = [
                'schema' => 'mizuki_db', 'captured_at' => now()->toIso8601String(),
                'services' => DB::table('services')->whereIn('id', [6, 69])->get(['id', 'slug', 'equipment_review', 'admin_managed_at'])->toArray(),
                'requirements' => DB::table('service_equipment_requirements')->whereIn('service_id', [6, 69])->get()->toArray(),
                'omega_types' => DB::table('equipment_types')->where('name', 'Đèn ánh sáng sinh học Omega Slim Light')->get()->toArray(),
            ];
            $backup = $directory.'/acceptance-'.now()->format('Ymd-His').'-'.bin2hex(random_bytes(3)).'.json';
            if (file_put_contents($backup, json_encode($before, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), LOCK_EX) === false) {
                throw new \RuntimeException('Cannot write Clinic backup; no database writes.');
            }
            $this->comment('Scoped pre-apply backup: '.$backup);
        }
        $actor = $apply ? User::query()->where('role', UserRole::SuperAdmin)->orderBy('id')->firstOrFail() : null;
        $report = ['apply' => $apply, 'services' => [], 'created_types' => 0, 'created_mappings' => 0,
            'created_units' => 0, 'skipped_manual' => 0, 'skipped_legacy' => 0];
        $work = function () use ($apply, $actor, $evidence, $equipment, &$report): void {
            $branches = Branch::query()->whereIn('branch_type', ['clinic', 'hybrid'])->where('is_active', true)->orderBy('id');
            $branches = ($apply ? $branches->lockForUpdate() : $branches)->get()->keyBy('id');
            $types = [];
            foreach (Service::query()->with(['equipmentRequirements.equipmentType', 'branches'])->orderBy('id')->get() as $service) {
                $finding = $evidence->classify($service);
                $row = ['id' => $service->id, 'name' => $service->name, ...$finding,
                    'image_state' => str_starts_with($service->image_url ?? '', 'data:') ? 'embedded_1x1'
                        : (str_contains($service->image_url ?? '', 'placehold.co') ? 'placeholder' : 'existing_cdn'),
                    'image_action' => 'preserved; reuse rights/visual suitability not verified',
                    'image_reference' => str_starts_with($service->image_url ?? '', 'data:') ? null : $service->image_url,
                    'mapping_action' => 'no_change'];
                if ($apply) {
                    $review = [...$finding, 'content_sha256' => hash('sha256', $service->name."\n".$service->description), 'method' => 'clinic-resources-reviewed-procedure-v2'];
                    $previousReview = $service->equipment_review;
                    $reviewOwned = $previousReview === null || (($previousReview['method'] ?? null) === 'clinic-resources-reviewed-procedure-v2'
                        && ($previousReview['content_sha256'] ?? null) === $review['content_sha256']);
                    if ($reviewOwned && $previousReview !== $review) {
                        $service->forceFill(['equipment_review' => $review])->save();
                    }
                }
                if ($service->slug === 'hasaki-clinic-87131') {
                    $row['supplemental_action'] = $this->addVerifiedOmega($service, $branches, $actor, $equipment, $apply, $report);
                }
                if ($finding['classification'] !== 'required') {
                    $report['services'][] = $row;

                    continue;
                }
                if ($service->admin_managed_at !== null || $service->equipmentRequirements->isNotEmpty()) {
                    $row['mapping_action'] = 'preserved_manual_or_existing';
                    $report['skipped_manual']++;
                    $report['services'][] = $row;

                    continue;
                }
                // Never change the assumptions of an already held future appointment.
                if ($service->appointments()->whereIn('status', ['pending', 'confirmed', 'in_progress'])->where('ends_at', '>', now())->exists()) {
                    $row['mapping_action'] = 'blocked_future_commitments';
                    $report['services'][] = $row;

                    continue;
                }
                $key = $finding['equipment'];
                [$name, $english, $principle] = $evidence->definitions()[$key];
                if (! isset($types[$key])) {
                    $type = EquipmentType::query()->where('name', $name)->first();
                    if ($type === null && $apply) {
                        $type = $equipment->saveType($actor, null, [
                            'name' => $name, 'english_name' => $english, 'is_active' => true,
                            'operating_principle' => $principle,
                            'overview' => $principle.' Dùng làm tài nguyên chung cho các dịch vụ đã xác minh cùng công nghệ. Thiết bị vật lý ghi DEMO phục vụ kiểm thử; các thông số model phải đối chiếu hướng dẫn chính thức.',
                            'operating_guidance' => 'Chỉ vận hành sau khi được đào tạo theo hướng dẫn chính xác của model và quy trình được phê duyệt tại cơ sở.',
                            'safety_precautions' => 'Kiểm tra hướng dẫn nhà sản xuất, chống chỉ định, bảo hộ và tình trạng thiết bị trước khi sử dụng. Không lấy thông số từ thiết bị khác.',
                            'maintenance_guidance' => 'Theo lịch và hướng dẫn của nhà sản xuất cho model thực tế. Chưa xác minh chu kỳ bảo trì.',
                            'reference_sources' => [$finding['source']],
                        ]);
                        $report['created_types']++;
                    }
                    $types[$key] = $type;
                }
                $row['mapping_action'] = $apply ? 'applied' : 'planned';
                if ($apply) {
                    $service->equipmentRequirements()->firstOrCreate(['equipment_type_id' => $types[$key]->id], ['quantity' => 1]);
                    $report['created_mappings']++;
                    foreach ($service->branches as $branch) {
                        if (! $branches->has($branch->id) || ! $branch->pivot->is_available) {
                            continue;
                        }
                        $pool = BranchEquipmentCapacity::query()->where('branch_id', $branch->id)
                            ->where('equipment_type_id', $types[$key]->id)->lockForUpdate()->first();
                        if (($pool?->quantity ?? 0) > 0) {
                            $report['skipped_legacy']++;

                            continue;
                        }
                        // Existing assets always win; never add demo capacity to an operational pool.
                        if (EquipmentUnit::query()->where('branch_id', $branch->id)->where('equipment_type_id', $types[$key]->id)->exists()) {
                            continue;
                        }
                        $request = Request::create('/', 'POST', [
                            'branch_id' => $branch->id, 'equipment_type_id' => $types[$key]->id,
                            'name' => $name,
                            'notes' => 'clinic-resources-v2-enrichment:2026-12 — Máy demo phục vụ QA phát triển; chưa xác minh danh tính/tài sản thật. Không có serial, ngày mua hoặc lịch sử giả.',
                        ]);
                        $request->setUserResolver(fn () => $actor);
                        app(EquipmentUnitController::class)->store($request);
                        $report['created_units']++;
                    }
                    foreach ($service->branches as $branch) {
                        if ($branches->has($branch->id) && $branch->pivot->is_available
                            && ! app(ClinicBookingCapacityService::class)->branchEquipmentReady($branch->id, $service->id)) {
                            throw new \LogicException('Enrichment aborted: configured requirement has no eligible capacity at branch '.$branch->id);
                        }
                    }
                }
                $report['services'][] = $row;
            }
        };
        if ($apply) {
            DB::transaction($work, 3);
        } else {
            $work();
        }
        $report['counts'] = array_count_values(array_column($report['services'], 'classification'));
        $report['distinct_mapped_services'] = DB::table('service_equipment_requirements')->distinct()->count('service_id');
        $report['mapping_records'] = DB::table('service_equipment_requirements')->count();
        $report['equipment_definitions'] = EquipmentType::count();
        $report['units_per_branch'] = EquipmentUnit::query()->selectRaw('branch_id, COUNT(*) AS total')->groupBy('branch_id')->get()->toArray();
        $json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if ($this->option('report')) {
            file_put_contents($this->option('report'), $json);
        }
        $this->line($json);

        return self::SUCCESS;
    }

    /** Only the exact source-linked Mesoderm/Jean D'Arcel combo identifies Omega Slim Light. */
    private function addVerifiedOmega(Service $service, $branches, ?User $actor, EquipmentManagementService $equipment, bool $apply, array &$report): string
    {
        $sourceHash = '90d2d1dad5ce77b76ee7302e4faa212bfb30557e4be112d1fc9a3294890591c2';
        if (hash('sha256', $service->name."\n".$service->description) !== $sourceHash || $service->admin_managed_at !== null
            || $service->equipmentRequirements->count() < 1
            || ! $service->equipmentRequirements->contains(fn ($requirement) => $requirement->equipmentType?->name === 'Máy điện di Aqua Mesoderm')) {
            return 'skipped_changed_or_unverified_source';
        }
        $name = 'Đèn ánh sáng sinh học Omega Slim Light';
        $type = EquipmentType::query()->where('name', $name)->first();
        if ($type && $service->equipmentRequirements->contains('equipment_type_id', $type->id)) {
            return 'already_mapped';
        }
        if ($service->appointments()->whereIn('status', ['pending', 'confirmed', 'in_progress'])->where('ends_at', '>', now())->exists()) {
            return 'blocked_future_commitments';
        }
        if (! $apply) {
            return 'planned_verified_supplement';
        }
        if ($type === null) {
            $type = $equipment->saveType($actor, null, [
                'name' => $name, 'english_name' => 'Omega Slim Light phototherapy system', 'is_active' => true,
                'operating_principle' => 'Đèn quang trị liệu LED; bài giới thiệu đúng combo của Hasaki nêu Omega Slim Light. Không suy đoán thông số hoặc số lượng máy thật tại cơ sở.',
                'overview' => 'Thiết bị ánh sáng sinh học được nêu cho Combo Meso mụn + Lấy mụn với mặt nạ Jean D’Arcel. Máy vật lý DEMO phục vụ QA phát triển, không phải tài sản được kiểm kê.',
                'operating_guidance' => 'Chỉ vận hành sau đào tạo theo quy trình được duyệt và hướng dẫn chính xác của thiết bị thực tế.',
                'safety_precautions' => 'Đối chiếu hướng dẫn nhà sản xuất và chỉ định tại cơ sở trước khi sử dụng.',
                'maintenance_guidance' => 'Theo hướng dẫn của thiết bị thực tế; chưa xác minh chu kỳ bảo trì.',
                'reference_sources' => [
                    'https://hasaki.vn/cam-nang/top-3-combo-lay-mun-nhat-dinh-phai-thu-tai-hasaki-clinic-2549.html',
                    'https://o2toderm.co.kr/product/omega-slim-light/191/',
                ],
            ]);
            $report['created_types']++;
        }
        $service->equipmentRequirements()->firstOrCreate(['equipment_type_id' => $type->id], ['quantity' => 1]);
        $report['created_mappings']++;
        foreach ($service->branches as $branch) {
            if (! $branches->has($branch->id) || ! $branch->pivot->is_available) {
                continue;
            }
            $pool = BranchEquipmentCapacity::query()->where('branch_id', $branch->id)->where('equipment_type_id', $type->id)->lockForUpdate()->first();
            if (($pool?->quantity ?? 0) > 0 || EquipmentUnit::query()->where('branch_id', $branch->id)->where('equipment_type_id', $type->id)->exists()) {
                continue;
            }
            $request = Request::create('/', 'POST', [
                'branch_id' => $branch->id, 'equipment_type_id' => $type->id, 'name' => $name,
                'notes' => 'clinic-resources-v2-enrichment:2026-12 — Máy demo QA; chưa xác minh tài sản hoặc serial thực tế.',
            ]);
            $request->setUserResolver(fn () => $actor);
            app(EquipmentUnitController::class)->store($request);
            $report['created_units']++;
        }
        foreach ($service->branches as $branch) {
            if ($branches->has($branch->id) && $branch->pivot->is_available
                && ! app(ClinicBookingCapacityService::class)->branchEquipmentReady($branch->id, $service->id)) {
                throw new \LogicException('Omega enrichment lacks eligible capacity at branch '.$branch->id);
            }
        }

        return 'applied_verified_supplement';
    }
}
