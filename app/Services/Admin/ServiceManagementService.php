<?php

namespace App\Services\Admin;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Service;
use App\Models\User;
use App\Services\ClinicBookingCapacityService;
use App\Services\Media\MediaKeyGenerator;
use App\Services\Media\MediaUrlResolver;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class ServiceManagementService
{
    public function __construct(
        private readonly AdminMediaService $media,
        private readonly MediaKeyGenerator $keys,
        private readonly MediaUrlResolver $urls,
        private readonly EquipmentManagementService $equipment,
        private readonly ClinicBookingCapacityService $bookingCapacity,
    ) {}

    public function archive(User $actor, int $id): void
    {
        abort_unless($actor->role === UserRole::SuperAdmin, 403);
        DB::transaction(function () use ($id): void {
            $service = Service::query()->lockForUpdate()->findOrFail($id);
            Branch::query()->whereIn('id', $service->branches()->pluck('branches.id'))->orderBy('id')->lockForUpdate()->get();
            abort_if($service->appointments()->whereIn('status', ['pending', 'confirmed', 'in_progress'])->where('ends_at', '>', now())->exists(),
                409, 'Dịch vụ còn lịch hẹn chưa kết thúc. Hãy xử lý các lịch liên quan trước khi lưu trữ.');
            $service->forceFill(['is_active' => false, 'admin_managed_at' => now()])->save();
            $service->delete();
        }, 3);
    }

    public function restore(User $actor, int $id): Service
    {
        abort_unless($actor->role === UserRole::SuperAdmin, 403);

        return DB::transaction(function () use ($id): Service {
            $service = Service::onlyTrashed()->lockForUpdate()->findOrFail($id);
            // Restore identity without automatically making new bookings possible.
            $service->forceFill(['is_active' => false, 'admin_managed_at' => now()]);
            $service->restore();

            return $service->refresh()->load(['branches', 'equipmentRequirements.equipmentType']);
        }, 3);
    }

    public function save(User $actor, ?int $id, array $data): Service
    {
        abort_unless($actor->role === UserRole::SuperAdmin, 403);
        $promotions = [];
        $oldReferences = [];
        try {
            $result = DB::transaction(function () use ($actor, $id, $data, &$promotions, &$oldReferences): Service {
                // Same row lock as ClinicServiceImportRepository, including ownership marker.
                $service = $id === null ? new Service : Service::query()->lockForUpdate()->findOrFail($id);
                $branches = $data['branches'] ?? null;
                // Service -> destination branches -> equipment types. Acquire branch locks before
                // type locks so pivot FK checks cannot invert capacity's Branch -> Type order.
                if ($branches !== null) {
                    $branchIds = array_column($branches, 'id');
                    $destinations = Branch::query()->whereIn('id', $branchIds)
                        ->whereIn('branch_type', ['clinic', 'hybrid'])->orderBy('id')->lockForUpdate()->get();
                    if ($destinations->count() !== count($branchIds)) {
                        throw ValidationException::withMessages(['branches' => ['Chi nhánh Clinic không hợp lệ hoặc bị trùng.']]);
                    }
                }
                $requirements = $data['equipment_requirements'] ?? null;
                if ($requirements !== null) {
                    $this->equipment->lockRequirements($requirements);
                }
                if ($branches !== null && $service->exists) {
                    $pivots = $service->branchServices()->orderBy('branch_id')->lockForUpdate()->get()->keyBy('branch_id');
                    foreach ($branches as $branch) {
                        if (isset($pivots[$branch['id']]) && $branch['capacity'] < $pivots[$branch['id']]->capacity) {
                            $occupancy = $this->bookingCapacity->occupancy($branch['id'], now(), null, true)->where('service_id', $service->id);
                            if ($this->bookingCapacity->peak($occupancy, now()) > $branch['capacity']) {
                                throw ValidationException::withMessages(['branches' => ['Capacity dịch vụ không được thấp hơn số lịch đang được giữ chỗ.']]);
                            }
                        }
                    }
                }
                $token = $data['image_upload_token'] ?? null;
                $remove = (bool) ($data['remove_image'] ?? false);
                if ((int) array_key_exists('image_url', $data) + (int) ($token !== null) + (int) $remove > 1) {
                    throw ValidationException::withMessages(['image_url' => ['Chỉ được chọn một thao tác ảnh trong mỗi yêu cầu.']]);
                }
                unset($data['branches'], $data['image_upload_token'], $data['remove_image'], $data['equipment_requirements']);
                $oldImage = $service->image_url;
                if ($remove) {
                    $data['image_url'] = null;
                }
                if (array_key_exists('image_url', $data)) {
                    // A round trip of this Service's resolved URL must keep its canonical reference.
                    if ($oldImage !== null && $data['image_url'] !== null && $data['image_url'] === $this->urls->resolvePublic($oldImage)) {
                        $data['image_url'] = $oldImage;
                    } else {
                        $this->media->assertLegacyReference($data['image_url'], 'image_url');
                        if ($data['image_url'] !== null && (strlen($data['image_url']) > 255
                            || filter_var($data['image_url'], FILTER_VALIDATE_URL) === false
                            || ! in_array(strtolower((string) parse_url($data['image_url'], PHP_URL_SCHEME)), ['http', 'https'], true))) {
                            throw ValidationException::withMessages(['image_url' => ['Ảnh phải là URL HTTP/HTTPS hợp lệ hoặc upload token thuộc sở hữu của bạn.']]);
                        }
                    }
                }
                if ($token !== null || $remove || (array_key_exists('image_url', $data) && $data['image_url'] !== $oldImage)) {
                    $data['image_provenance'] = null;
                }
                if ((array_key_exists('name', $data) && $data['name'] !== $service->name)
                    || (array_key_exists('description', $data) && $data['description'] !== $service->description)) {
                    $data['equipment_review'] = null;
                }
                $service->fill($data);
                $service->admin_managed_at = now();
                $service->save();
                if ($token !== null) {
                    $service->image_url = $this->media->promoteOwned(
                        $actor,
                        $token,
                        fn ($upload): string => $this->keys->service($service->id, $upload->extension),
                        $promotions,
                    );
                    $service->save();
                }
                if ($oldImage !== $service->image_url) {
                    $oldReferences[] = $oldImage;
                }
                // Supplying branches replaces membership. Omitting it leaves all pivots untouched.
                if ($branches !== null) {
                    $service->branches()->sync(collect($branches)->mapWithKeys(fn (array $branch) => [
                        $branch['id'] => ['is_available' => $branch['is_available'], 'capacity' => $branch['capacity']],
                    ])->all());
                }
                if ($requirements !== null) {
                    $service->equipmentRequirements()->delete();
                    $service->equipmentRequirements()->createMany($requirements);
                }

                return $service->refresh()->load(['branches' => fn ($query) => $query->orderBy('branches.id'), 'equipmentRequirements.equipmentType']);
            }, 1); // External promotions must not be replayed by an automatic transaction retry.
        } catch (Throwable $exception) {
            $this->media->compensateFailedPromotions($promotions);
            // Unique index is authoritative if an import/create wins after request validation.
            if ($exception instanceof QueryException && in_array((string) ($exception->errorInfo[0] ?? ''), ['23000', '23505'], true)
                && str_contains(strtolower($exception->getMessage()), 'slug')) {
                throw ValidationException::withMessages(['slug' => ['Slug dịch vụ đã tồn tại.']]);
            }
            throw $exception;
        }

        $this->media->cleanupPromotedStaging($promotions);
        $this->media->cleanupReplaced($oldReferences);

        return $result;
    }
}
