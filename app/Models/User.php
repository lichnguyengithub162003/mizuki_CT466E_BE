<?php

namespace App\Models;

use App\Enums\StaffEmploymentStatus;
use App\Enums\UserRole;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['name', 'email', 'password', 'role', 'branch_id', 'phone', 'avatar', 'job_title', 'employment_status'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    public const DELETED_AT = 'staff_deleted_at';

    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes;

    protected static function booted(): void
    {
        static::saving(function (User $user): void {
            if ($user->role instanceof UserRole
                && $user->role !== UserRole::Customer
                && $user->employment_status === null) {
                $user->employment_status = StaffEmploymentStatus::Working;
            }
        });

        static::saved(function (User $user): void {
            if ($user->role instanceof UserRole
                && $user->role !== UserRole::Customer
                && $user->staff_code === null) {
                $user->forceFill([
                    'staff_code' => 'NV-'.str_pad((string) $user->id, 5, '0', STR_PAD_LEFT),
                ])->saveQuietly();
            }
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string|class-string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => UserRole::class,
            'employment_status' => StaffEmploymentStatus::class,
            'auth_generation' => 'integer',
            'technician_schedule_configured_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return HasMany<StaffAssignment, $this> */
    public function staffAssignments(): HasMany
    {
        return $this->hasMany(StaffAssignment::class, 'staff_id');
    }

    /** @return HasOne<StaffAssignment, $this> */
    public function currentAssignment(): HasOne
    {
        return $this->hasOne(StaffAssignment::class, 'staff_id')
            ->whereNull('effective_to')
            ->latestOfMany('effective_from');
    }

    /** @return HasMany<StaffLifecycleEvent, $this> */
    public function staffLifecycleEvents(): HasMany
    {
        return $this->hasMany(StaffLifecycleEvent::class, 'staff_id');
    }

    /**
     * @return HasMany<UserAddress, $this>
     */
    public function addresses(): HasMany
    {
        return $this->hasMany(UserAddress::class);
    }

    /**
     * @return HasOne<Wallet, $this>
     */
    public function wallet(): HasOne
    {
        return $this->hasOne(Wallet::class);
    }

    /**
     * @return HasOne<SkinProfile, $this>
     */
    public function skinProfile(): HasOne
    {
        return $this->hasOne(SkinProfile::class);
    }

    /**
     * @return HasMany<SocialAccount, $this>
     */
    public function socialAccounts(): HasMany
    {
        return $this->hasMany(SocialAccount::class);
    }

    /**
     * @return HasMany<PasswordRecoveryChallenge, $this>
     */
    public function passwordRecoveryChallenges(): HasMany
    {
        return $this->hasMany(PasswordRecoveryChallenge::class);
    }

    /**
     * @return HasOne<Cart, $this>
     */
    public function cart(): HasOne
    {
        return $this->hasOne(Cart::class);
    }

    /**
     * @return HasMany<Order, $this>
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /**
     * @return HasMany<Order, $this>
     */
    public function createdOrders(): HasMany
    {
        return $this->hasMany(Order::class, 'created_by_user_id');
    }

    /**
     * @return HasMany<WalletTransaction, $this>
     */
    public function walletTransactions(): HasMany
    {
        return $this->hasMany(WalletTransaction::class, 'created_by_user_id');
    }

    /**
     * @return HasMany<Payment, $this>
     */
    public function processedPayments(): HasMany
    {
        return $this->hasMany(Payment::class, 'processed_by_user_id');
    }

    /**
     * @return HasMany<PromotionUsage, $this>
     */
    public function promotionUsages(): HasMany
    {
        return $this->hasMany(PromotionUsage::class);
    }

    /**
     * @return HasMany<Appointment, $this>
     */
    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class);
    }

    /**
     * @return HasMany<Appointment, $this>
     */
    public function technicianAppointments(): HasMany
    {
        return $this->hasMany(Appointment::class, 'technician_id');
    }

    public function technicianScheduleExceptions(): HasMany
    {
        return $this->hasMany(TechnicianScheduleException::class, 'technician_id')->orderBy('date');
    }

    public function technicianWorkingHours(): HasMany
    {
        return $this->hasMany(TechnicianWorkingHour::class, 'technician_id')->orderBy('weekday')->orderBy('starts_at');
    }

    /**
     * @return HasMany<Refund, $this>
     */
    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class);
    }

    /**
     * @return HasMany<Refund, $this>
     */
    public function reviewedRefunds(): HasMany
    {
        return $this->hasMany(Refund::class, 'reviewed_by_user_id');
    }

    /**
     * @return HasMany<InventoryTransaction, $this>
     */
    public function inventoryTransactions(): HasMany
    {
        return $this->hasMany(InventoryTransaction::class, 'performed_by_user_id');
    }

    /**
     * @return HasMany<Review, $this>
     */
    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class);
    }

    /**
     * @return HasMany<Review, $this>
     */
    public function moderatedReviews(): HasMany
    {
        return $this->hasMany(Review::class, 'moderated_by_user_id');
    }

    /**
     * @return HasMany<ProductFavorite, $this>
     */
    public function productFavorites(): HasMany
    {
        return $this->hasMany(ProductFavorite::class);
    }

    /**
     * @return HasMany<BrandFollow, $this>
     */
    public function brandFollows(): HasMany
    {
        return $this->hasMany(BrandFollow::class);
    }
}
