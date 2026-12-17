<?php

use App\Http\Controllers\Api\V1\Admin\AppointmentController as AdminAppointmentController;
use App\Http\Controllers\Api\V1\Admin\BranchController as AdminBranchController;
use App\Http\Controllers\Api\V1\Admin\BrandController as AdminBrandController;
use App\Http\Controllers\Api\V1\Admin\CategoryController as AdminCategoryController;
use App\Http\Controllers\Api\V1\Admin\CustomerController as AdminCustomerController;
use App\Http\Controllers\Api\V1\Admin\DashboardController as AdminDashboardController;
use App\Http\Controllers\Api\V1\Admin\InventoryController as AdminInventoryController;
use App\Http\Controllers\Api\V1\Admin\MediaController as AdminMediaController;
use App\Http\Controllers\Api\V1\Admin\OrderController as AdminOrderController;
use App\Http\Controllers\Api\V1\Admin\ProductController as AdminProductController;
use App\Http\Controllers\Api\V1\Admin\PromotionController as AdminPromotionController;
use App\Http\Controllers\Api\V1\Admin\RefundController as AdminRefundController;
use App\Http\Controllers\Api\V1\Admin\RefundEvidenceController as AdminRefundEvidenceController;
use App\Http\Controllers\Api\V1\Admin\ReviewController as AdminReviewController;
use App\Http\Controllers\Api\V1\Admin\SkinProfileController as AdminSkinProfileController;
use App\Http\Controllers\Api\V1\Admin\StaffController as AdminStaffController;
use App\Http\Controllers\Api\V1\Auth\CustomerAuthController;
use App\Http\Controllers\Api\V1\Auth\SelfServiceProfileController;
use App\Http\Controllers\Api\V1\BranchController;
use App\Http\Controllers\Api\V1\Cashier\PosController;
use App\Http\Controllers\Api\V1\Catalog\BrandController;
use App\Http\Controllers\Api\V1\Catalog\CategoryController;
use App\Http\Controllers\Api\V1\Catalog\ProductController;
use App\Http\Controllers\Api\V1\ClinicController;
use App\Http\Controllers\Api\V1\Customer\AppointmentController;
use App\Http\Controllers\Api\V1\Customer\BrandController as CustomerBrandController;
use App\Http\Controllers\Api\V1\Customer\CartController;
use App\Http\Controllers\Api\V1\Customer\CartPromotionController;
use App\Http\Controllers\Api\V1\Customer\FavoriteController;
use App\Http\Controllers\Api\V1\Customer\OrderController;
use App\Http\Controllers\Api\V1\Customer\OrderPaymentController;
use App\Http\Controllers\Api\V1\Customer\ProfileController;
use App\Http\Controllers\Api\V1\Customer\RefundEvidenceController as CustomerRefundEvidenceController;
use App\Http\Controllers\Api\V1\Customer\ReviewController;
use App\Http\Controllers\Api\V1\Customer\ServiceReviewController as CustomerServiceReviewController;
use App\Http\Controllers\Api\V1\Customer\ShippingController;
use App\Http\Controllers\Api\V1\Customer\SkinProfileController as CustomerSkinProfileController;
use App\Http\Controllers\Api\V1\Customer\WalletController;
use App\Http\Controllers\Api\V1\LocationController;
use App\Http\Controllers\Api\V1\Payment\VnPayController;
use App\Http\Controllers\Api\V1\ServiceReviewController;
use App\Http\Controllers\Api\V1\Technician\AppointmentController as TechnicianAppointmentController;
use App\Http\Controllers\Api\V1\Technician\SkinProfileController as TechnicianSkinProfileController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->name('api.v1.')->group(function (): void {

    // Auth routes
    Route::prefix('auth')->name('auth.')->group(function (): void {
        Route::post('register', [CustomerAuthController::class, 'register'])
            ->middleware('throttle:auth.register')
            ->name('register');
        Route::post('login', [CustomerAuthController::class, 'login'])
            ->middleware('throttle:auth.login')
            ->name('login');
        Route::post('staff-login', [CustomerAuthController::class, 'staffLogin'])
            ->middleware('throttle:auth.login')
            ->name('staff-login');
        Route::get('me', [CustomerAuthController::class, 'me'])
            ->middleware(['auth:sanctum', 'staff-session-generation'])
            ->block(10, 10)
            ->name('me');
        Route::post('logout', [CustomerAuthController::class, 'logout'])
            ->middleware(['auth:sanctum', 'staff-session-generation'])
            ->block(10, 10)
            ->name('logout');
        Route::middleware(['auth:sanctum', 'staff-session-generation'])->prefix('profile')->name('profile.')->group(function (): void {
            Route::get('/', [SelfServiceProfileController::class, 'show'])->name('show');
            Route::patch('/', [SelfServiceProfileController::class, 'update'])->name('update');
            Route::post('avatar/uploads', [SelfServiceProfileController::class, 'stageAvatar'])->name('avatar.uploads.store');
            Route::get('avatar/uploads/{uploadToken}/preview', [SelfServiceProfileController::class, 'previewAvatar'])
                ->middleware('signed')->name('avatar.uploads.preview');
            Route::patch('avatar', [SelfServiceProfileController::class, 'updateAvatar'])->name('avatar.update');
            Route::patch('password', [SelfServiceProfileController::class, 'changePassword'])->name('password.update');
        });
        Route::post('forgot-password', [CustomerAuthController::class, 'forgotPassword'])
            ->middleware('throttle:password.recovery.request')
            ->name('forgot-password');
        Route::post('forgot-password/verify', [CustomerAuthController::class, 'verifyPasswordRecoveryOtp'])
            ->middleware('throttle:password.recovery.verify')
            ->name('forgot-password.verify');
        Route::post('reset-password', [CustomerAuthController::class, 'resetPassword'])
            ->middleware('throttle:password.recovery.reset')
            ->name('reset-password');

    });

    // Customer routes
    Route::prefix('customer')->name('customer.')->middleware(['auth:sanctum', 'staff-session-generation'])->group(function (): void {
        // Profile
        Route::get('profile', [ProfileController::class, 'show'])->name('profile.show');
        Route::patch('profile', [ProfileController::class, 'update'])->name('profile.update');
        Route::post('profile/avatar', [ProfileController::class, 'uploadAvatar'])->name('profile.avatar');
        Route::patch('profile/change-password', [ProfileController::class, 'changePassword'])->name('profile.change-password');

        // Wallet
        Route::prefix('wallet')->name('wallet.')->middleware('role:customer')->group(function (): void {
            Route::get('/', [WalletController::class, 'show'])->name('show');
            Route::get('transactions', [WalletController::class, 'transactions'])->name('transactions');
        });

        Route::middleware('role:customer')->group(function (): void {
            Route::get('skin-profile', [CustomerSkinProfileController::class, 'show'])->name('skin-profile.show');
            Route::put('skin-profile', [CustomerSkinProfileController::class, 'update'])->name('skin-profile.update');
            Route::post('brands/{brand}/follow', [CustomerBrandController::class, 'follow'])->name('brands.follow');
            Route::delete('brands/{brand}/follow', [CustomerBrandController::class, 'unfollow'])->name('brands.unfollow');
            Route::post('reviews', [ReviewController::class, 'store'])->name('reviews.store');
            Route::patch('reviews/{review}', [ReviewController::class, 'update'])->name('reviews.update');
            Route::post('service-reviews', [CustomerServiceReviewController::class, 'store'])
                ->name('service-reviews.store');
            Route::patch('service-reviews/{review}', [CustomerServiceReviewController::class, 'update'])
                ->name('service-reviews.update');
        });

        // Appointments
        Route::prefix('appointments')->name('appointments.')->middleware('role:customer')->group(function (): void {
            Route::get('equipment-notifications', [\App\Http\Controllers\Api\V1\Customer\ClinicNotificationController::class, 'index'])
                ->name('equipment-notifications.index');
            Route::post('equipment-notifications/{id}/read', [\App\Http\Controllers\Api\V1\Customer\ClinicNotificationController::class, 'acknowledge'])
                ->whereUuid('id')->name('equipment-notifications.read');
            Route::get('/', [AppointmentController::class, 'index'])->name('index');
            Route::post('/', [AppointmentController::class, 'store'])
                ->middleware('throttle:appointments.create')
                ->name('store');
            Route::post('{id}/cancel', [AppointmentController::class, 'cancel'])->name('cancel');
            Route::get('{id}', [AppointmentController::class, 'show'])->name('show');
        });

        // Addresses
        Route::get('addresses', [ProfileController::class, 'indexAddress'])->name('addresses.index');
        Route::post('addresses', [ProfileController::class, 'storeAddress'])->name('addresses.store');
        Route::patch('addresses/{id}', [ProfileController::class, 'updateAddress'])->name('addresses.update');
        Route::delete('addresses/{id}', [ProfileController::class, 'destroyAddress'])->name('addresses.destroy');
        Route::patch('addresses/{id}/default', [ProfileController::class, 'setDefaultAddress'])->name('addresses.set-default');

        // Product favorites
        Route::prefix('favorites')->name('favorites.')->middleware('role:customer')->group(function (): void {
            Route::get('/', [FavoriteController::class, 'index'])->name('index');
            Route::post('/', [FavoriteController::class, 'store'])->name('store');
            Route::delete('{product_id}', [FavoriteController::class, 'destroy'])->name('destroy');
        });

        // Shopping cart
        Route::prefix('cart')->name('cart.')->middleware('role:customer')->group(function (): void {
            Route::get('/', [CartController::class, 'index'])->name('index');
            Route::post('items', [CartController::class, 'store'])->name('items.store');
            Route::patch('items/{id}', [CartController::class, 'update'])->name('items.update');
            Route::delete('items/{id}', [CartController::class, 'destroy'])->name('items.destroy');
            Route::patch('branch', [CartController::class, 'selectBranch'])->name('branch.update');
            Route::get('promotions', [CartPromotionController::class, 'index'])->name('promotions.index');
            Route::post('promotion', [CartPromotionController::class, 'store'])->name('promotion.store');
            Route::delete('promotion', [CartPromotionController::class, 'destroy'])->name('promotion.destroy');
        });

        // Shipping quote
        Route::post('shipping/quote', [ShippingController::class, 'quote'])
            ->middleware('role:customer')
            ->name('shipping.quote');
        // Orders
        Route::prefix('orders')->name('orders.')->middleware('role:customer')->group(function (): void {
            Route::get('/', [OrderController::class, 'index'])->name('index');
            Route::post('preview', [OrderController::class, 'preview'])->name('preview');
            Route::post('/', [OrderController::class, 'store'])->name('store');
            Route::post('{id}/cancel', [OrderController::class, 'cancel'])->name('cancel');
            Route::post('{id}/refund', [OrderController::class, 'requestRefund'])->name('refund');
            Route::get('{id}/payment', [OrderPaymentController::class, 'show'])->name('payment.show');
            Route::post('{id}/payment/vnpay', [VnPayController::class, 'create'])
                ->middleware('throttle:10,1')
                ->name('payment.vnpay.create');
            Route::get('{id}', [OrderController::class, 'show'])->name('show');
        });
        Route::prefix('refunds')->name('refunds.')->middleware('role:customer')->group(function (): void {
            Route::get('{refund}/evidence', [CustomerRefundEvidenceController::class, 'index'])
                ->whereNumber('refund')->name('evidence.index');
            Route::get('{refund}/evidence/{evidence}', [CustomerRefundEvidenceController::class, 'download'])
                ->whereNumber(['refund', 'evidence'])->name('evidence.download');
        });
    });

    // VNPay callbacks are public and authenticated by the gateway signature.
    Route::prefix('payments/vnpay')->name('payments.vnpay.')->group(function (): void {
        Route::get('return', [VnPayController::class, 'handleReturn'])
            ->middleware('throttle:60,1')
            ->name('return');
        Route::get('ipn', [VnPayController::class, 'ipn'])->name('ipn');
    });

    Route::post('shipping/ghn/webhook', [ShippingController::class, 'webhook'])
        ->name('shipping.ghn.webhook');

    // Admin routes
    Route::prefix('admin')->name('admin.')->middleware(['auth:sanctum', 'staff-session-generation'])->group(function (): void {
        Route::get('staff/{id}/working-hours', [\App\Http\Controllers\Api\V1\Admin\TechnicianWorkingHoursController::class, 'show'])
            ->whereNumber('id')->middleware('role:branch_manager,super_admin')->name('staff.working-hours.show');
        Route::post('staff/{id}/working-hours/impact-preview', [\App\Http\Controllers\Api\V1\Admin\TechnicianWorkingHoursController::class, 'preview'])
            ->whereNumber('id')->middleware('role:branch_manager,super_admin')->name('staff.working-hours.preview');
        Route::put('staff/{id}/working-hours', [\App\Http\Controllers\Api\V1\Admin\TechnicianWorkingHoursController::class, 'update'])
            ->whereNumber('id')->middleware('role:branch_manager,super_admin')->name('staff.working-hours.update');
        Route::prefix('equipment-units')->name('equipment-units.')->middleware('role:branch_manager,super_admin')->group(function (): void {
            $controller = \App\Http\Controllers\Api\V1\Admin\EquipmentUnitController::class;
            Route::get('/', [$controller, 'index'])->name('index');
            Route::post('/', [$controller, 'store'])->name('store');
            Route::get('{id}/reservations', [$controller, 'reservations'])->whereNumber('id')->name('reservations');
            Route::get('{id}', [$controller, 'show'])->whereNumber('id')->name('show');
            Route::patch('{id}', [$controller, 'update'])->whereNumber('id')->name('update');
            Route::post('{id}/impact-preview', [$controller, 'preview'])->whereNumber('id')->name('impact-preview');
            Route::post('{id}/transfer', [$controller, 'transfer'])->whereNumber('id')->name('transfer');
            Route::post('{id}/status', [$controller, 'status'])->whereNumber('id')->name('status');
            Route::post('{id}/maintenance', [$controller, 'schedule'])->whereNumber('id')->name('maintenance.store');
            Route::post('{id}/maintenance/{eventId}/complete', [$controller, 'complete'])
                ->whereNumber(['id', 'eventId'])->name('maintenance.complete');
        });
        Route::get('equipment-types', [\App\Http\Controllers\Api\V1\Admin\EquipmentController::class, 'index'])
            ->middleware('role:branch_manager,super_admin')->name('equipment-types.index');
        Route::get('equipment-types/trash', [\App\Http\Controllers\Api\V1\Admin\EquipmentController::class, 'trash'])->middleware('role:super_admin')->name('equipment-types.trash');
        Route::delete('equipment-types/{id}', [\App\Http\Controllers\Api\V1\Admin\EquipmentController::class, 'archive'])->whereNumber('id')->middleware('role:super_admin')->name('equipment-types.archive');
        Route::post('equipment-types/{id}/restore', [\App\Http\Controllers\Api\V1\Admin\EquipmentController::class, 'restore'])->whereNumber('id')->middleware('role:super_admin')->name('equipment-types.restore');
        Route::get('equipment-types/{id}', [\App\Http\Controllers\Api\V1\Admin\EquipmentController::class, 'show'])
            ->whereNumber('id')->middleware('role:branch_manager,super_admin')->name('equipment-types.show');
        Route::post('equipment-types', [\App\Http\Controllers\Api\V1\Admin\EquipmentController::class, 'store'])
            ->middleware('role:super_admin')->name('equipment-types.store');
        Route::patch('equipment-types/{id}', [\App\Http\Controllers\Api\V1\Admin\EquipmentController::class, 'update'])
            ->whereNumber('id')->middleware('role:super_admin')->name('equipment-types.update');
        Route::get('branches/{id}/equipment-capacities', [\App\Http\Controllers\Api\V1\Admin\EquipmentController::class, 'capacities'])
            ->whereNumber('id')->middleware('role:branch_manager,super_admin')->name('branches.equipment-capacities.index');
        Route::put('branches/{id}/equipment-capacities', [\App\Http\Controllers\Api\V1\Admin\EquipmentController::class, 'updateCapacities'])
            ->whereNumber('id')->middleware('role:branch_manager,super_admin')->name('branches.equipment-capacities.update');
        Route::get('services', [\App\Http\Controllers\Api\V1\Admin\ServiceController::class, 'index'])
            ->middleware('role:branch_manager,super_admin')->name('services.index');
        Route::get('services/trash', [\App\Http\Controllers\Api\V1\Admin\ServiceController::class, 'trash'])
            ->middleware('role:super_admin')->name('services.trash');
        Route::delete('services/{id}', [\App\Http\Controllers\Api\V1\Admin\ServiceController::class, 'destroy'])
            ->whereNumber('id')->middleware('role:super_admin')->name('services.destroy');
        Route::post('services/{id}/restore', [\App\Http\Controllers\Api\V1\Admin\ServiceController::class, 'restore'])
            ->whereNumber('id')->middleware('role:super_admin')->name('services.restore');
        Route::get('services/{id}', [\App\Http\Controllers\Api\V1\Admin\ServiceController::class, 'show'])
            ->whereNumber('id')->middleware('role:branch_manager,super_admin')->name('services.show');
        Route::post('services', [\App\Http\Controllers\Api\V1\Admin\ServiceController::class, 'store'])
            ->middleware('role:super_admin')->name('services.store');
        Route::patch('services/{id}', [\App\Http\Controllers\Api\V1\Admin\ServiceController::class, 'update'])
            ->whereNumber('id')->middleware('role:super_admin')->name('services.update');
        Route::post('media/images', [AdminMediaController::class, 'storeImage'])
            ->middleware('role:branch_manager,super_admin')
            ->name('media.images.store');
        Route::get('media/uploads/{uploadToken}/preview', [AdminMediaController::class, 'preview'])
            ->middleware(['role:branch_manager,super_admin', 'signed'])
            ->name('media.uploads.preview');
        Route::delete('media/uploads/{uploadToken}', [AdminMediaController::class, 'destroy'])
            ->middleware('role:branch_manager,super_admin')
            ->name('media.uploads.destroy');
        Route::get('categories/trash', [AdminCategoryController::class, 'trash'])
            ->middleware('role:super_admin')->name('categories.trash');
        Route::post('categories/{id}/restore', [AdminCategoryController::class, 'restore'])
            ->whereNumber('id')->middleware('role:super_admin')->name('categories.restore');
        Route::apiResource('categories', AdminCategoryController::class)
            ->only(['index', 'show'])
            ->middleware('role:cashier,sales_staff,technician,branch_manager,super_admin');
        Route::apiResource('categories', AdminCategoryController::class)
            ->only(['store', 'update', 'destroy'])
            ->middleware('role:super_admin');
        Route::get('brands/trash', [AdminBrandController::class, 'trash'])
            ->middleware('role:super_admin')->name('brands.trash');
        Route::get('brands/origin-countries', [AdminBrandController::class, 'originCountries'])
            ->middleware('role:branch_manager,super_admin')->name('brands.origin-countries');
        Route::get('brands/promotion-options', [AdminBrandController::class, 'promotionOptions'])
            ->middleware('role:super_admin')->name('brands.promotion-options');
        Route::get('brands/{brand}/delete-preview', [AdminBrandController::class, 'deletePreview'])
            ->whereNumber('brand')->middleware('role:super_admin')->name('brands.delete-preview');
        Route::post('brands/{brand}/restore', [AdminBrandController::class, 'restore'])
            ->whereNumber('brand')->middleware('role:super_admin')->name('brands.restore');
        Route::get('brands/{brand}/events', [AdminBrandController::class, 'events'])
            ->whereNumber('brand')->middleware('role:super_admin')->name('brands.events');
        Route::patch('brands/{brand}/featured-products/{product}', [AdminBrandController::class, 'featuredProduct'])
            ->whereNumber(['brand', 'product'])->middleware('role:super_admin')->name('brands.featured-products.update');
        Route::get('brands/{brand}/storefront', [AdminBrandController::class, 'storefront'])
            ->whereNumber('brand')->middleware('role:super_admin')->name('brands.storefront.show');
        Route::put('brands/{brand}/storefront/draft', [AdminBrandController::class, 'saveStorefrontDraft'])
            ->whereNumber('brand')->middleware('role:super_admin')->name('brands.storefront.draft');
        Route::post('brands/{brand}/storefront/publish', [AdminBrandController::class, 'publishStorefront'])
            ->whereNumber('brand')->middleware('role:super_admin')->name('brands.storefront.publish');
        Route::delete('brands/{brand}/storefront/draft', [AdminBrandController::class, 'discardStorefrontDraft'])
            ->whereNumber('brand')->middleware('role:super_admin')->name('brands.storefront.discard');
        Route::get('brands/{brand}/promotions', [AdminBrandController::class, 'promotions'])
            ->whereNumber('brand')->middleware('role:super_admin')->name('brands.promotions.index');
        Route::put('brands/{brand}/promotions/{promotion}', [AdminBrandController::class, 'associatePromotion'])
            ->whereNumber(['brand', 'promotion'])->middleware('role:super_admin')->name('brands.promotions.attach');
        Route::delete('brands/{brand}/promotions/{promotion}', [AdminBrandController::class, 'dissociatePromotion'])
            ->whereNumber(['brand', 'promotion'])->middleware('role:super_admin')->name('brands.promotions.detach');
        Route::apiResource('brands', AdminBrandController::class)->only(['index', 'show'])
            ->middleware('role:branch_manager,super_admin');
        Route::apiResource('brands', AdminBrandController::class)->only(['store', 'update', 'destroy'])
            ->middleware('role:super_admin');
        Route::middleware('role:branch_manager,super_admin')->group(function (): void {
            Route::get('dashboard', AdminDashboardController::class)->name('dashboard');

            Route::get('customers', [AdminCustomerController::class, 'index'])->name('customers.index');
            Route::get('customers/{customer}', [AdminCustomerController::class, 'show'])
                ->whereNumber('customer')->name('customers.show');

            Route::post('products/{product}/regroup/preview', [AdminProductController::class, 'regroupPreview'])->whereNumber('product')->name('products.regroup.preview');
            Route::post('products/{product}/regroup', [AdminProductController::class, 'regroup'])->whereNumber('product')->name('products.regroup.execute');
            Route::post('products/{product}/content-images', [AdminProductController::class, 'contentImage'])->whereNumber('product')->name('products.content-images');
            Route::match(['get','post'],'products/{product}/campaigns',[AdminProductController::class,'campaigns'])->whereNumber('product')->name('products.campaigns');
            Route::get('products/campaign-options',[AdminProductController::class,'campaignOptions'])->name('products.campaign-options');
            Route::patch('product-campaigns/{campaign}',[AdminProductController::class,'updateCampaign'])->whereNumber('campaign')->name('products.campaign-update');
            Route::get('products/{product}/events',[AdminProductController::class,'events'])->whereNumber('product')->name('products.events');
            Route::post('products/{product}/duplicate',[AdminProductController::class,'duplicate'])->whereNumber('product')->name('products.duplicate');
            Route::post('products/bulk', [AdminProductController::class, 'bulk'])->name('products.bulk');
            Route::post('products/{product}/lifecycle', [AdminProductController::class, 'lifecycle'])->whereNumber('product')->name('products.lifecycle');
            Route::apiResource('products', AdminProductController::class)->except('destroy');

            Route::get('inventory', [AdminInventoryController::class, 'index'])->name('inventory.index');
            Route::get('inventory/{inventory}/transactions', [AdminInventoryController::class, 'transactions'])
                ->whereNumber('inventory')->name('inventory.transactions');
            Route::post('inventory/{inventory}/adjust', [AdminInventoryController::class, 'adjust'])
                ->whereNumber('inventory')->name('inventory.adjust');

            Route::get('branches', [AdminBranchController::class, 'index'])->name('branches.index');
            Route::get('branches/{branch}', [AdminBranchController::class, 'show'])
                ->whereNumber('branch')->name('branches.show');
            Route::patch('branches/{branch}', [AdminBranchController::class, 'update'])
                ->whereNumber('branch')->name('branches.update');

            Route::post('staff/{staff}/assignment/preflight', [AdminStaffController::class, 'assignmentPreflight'])
                ->whereNumber('staff')->name('staff.assignment.preflight');
            Route::post('staff/{staff}/assignment', [AdminStaffController::class, 'changeAssignment'])
                ->whereNumber('staff')->name('staff.assignment.change');
            Route::patch('staff/{staff}/employment-status', [AdminStaffController::class, 'changeEmploymentStatus'])
                ->whereNumber('staff')->name('staff.employment-status');
            Route::post('staff/{staff}/restore', [AdminStaffController::class, 'restore'])
                ->whereNumber('staff')->name('staff.restore');
            Route::apiResource('staff', AdminStaffController::class);

            Route::get('reviews', [AdminReviewController::class, 'index'])->name('reviews.index');
            Route::get('reviews/{review}', [AdminReviewController::class, 'show'])
                ->whereNumber('review')->name('reviews.show');
            Route::patch('reviews/{review}', [AdminReviewController::class, 'update'])
                ->whereNumber('review')->name('reviews.update');
        });

        Route::prefix('promotions')
            ->name('promotions.')
            ->middleware('role:branch_manager,super_admin')
            ->group(function (): void {
                Route::get('/', [AdminPromotionController::class, 'index'])->name('index');
                Route::post('/', [AdminPromotionController::class, 'store'])->name('store');
                Route::patch('{id}', [AdminPromotionController::class, 'update'])->name('update');
                Route::delete('{id}', [AdminPromotionController::class, 'destroy'])->name('destroy');
                Route::get('{id}/usage-stats', [AdminPromotionController::class, 'usageStats'])->name('usage-stats');
            });

        Route::prefix('orders')
            ->name('orders.')
            ->middleware('role:branch_manager,super_admin')
            ->group(function (): void {
                Route::get('/', [AdminOrderController::class, 'index'])->name('index');
                Route::get('counts', [AdminOrderController::class, 'counts'])->name('counts');
                Route::post('{id}/confirm', [AdminOrderController::class, 'confirm'])->name('confirm');
                Route::post('{id}/process', [AdminOrderController::class, 'process'])->name('process');
                Route::post('{id}/complete', [AdminOrderController::class, 'complete'])->name('complete');
                Route::post('{id}/shipment', [AdminOrderController::class, 'createShipment'])->name('shipment.create');
                Route::post('{id}/shipment/cancel', [AdminOrderController::class, 'cancelShipment'])
                    ->name('shipment.cancel');
                Route::post('{id}/shipment/label', [AdminOrderController::class, 'shipmentLabel'])
                    ->name('shipment.label');
                Route::post('{id}/shipment/simulate/{transition}', [AdminOrderController::class, 'manualShipmentTransition'])
                    ->whereIn('transition', ['picked', 'delivering', 'delivered', 'delivery-fail', 'waiting-to-return', 'returned'])
                    ->name('shipment.simulate');
                Route::post('{id}/payment/cod/confirm', [AdminOrderController::class, 'confirmCodPayment'])
                    ->name('payment.cod.confirm');
                Route::get('{id}', [AdminOrderController::class, 'show'])->name('show');
            });

        Route::prefix('refunds')
            ->name('refunds.')
            ->middleware('role:branch_manager,super_admin')
            ->group(function (): void {
                Route::get('/', [AdminRefundController::class, 'index'])->name('index');
                Route::get('counts', [AdminRefundController::class, 'counts'])->name('counts');
                Route::get('{refund}/evidence', [AdminRefundEvidenceController::class, 'index'])
                    ->whereNumber('refund')->name('evidence.index');
                Route::get('{refund}/evidence/{evidence}', [AdminRefundEvidenceController::class, 'download'])
                    ->whereNumber(['refund', 'evidence'])->name('evidence.download');
                Route::post('{id}/approve', [AdminRefundController::class, 'approve'])->name('approve');
                Route::post('{id}/reject', [AdminRefundController::class, 'reject'])->name('reject');
                Route::post('{id}/wallet-payout', [AdminRefundController::class, 'walletPayout'])->name('wallet-payout');
                Route::post('{id}/manual-settlement', [AdminRefundController::class, 'manualSettlement'])->name('manual-settlement');
                Route::post('{id}/return/receive', [AdminRefundController::class, 'receiveReturn'])->name('return.receive');
                Route::post('{id}/return/restock', [AdminRefundController::class, 'restock'])->name('return.restock');
                Route::post('{id}/return/not-restockable', [AdminRefundController::class, 'markNotRestockable'])->name('return.not-restockable');
                Route::post('{id}/return/reject-inspection', [AdminRefundController::class, 'rejectReturnInspection'])->name('return.reject-inspection');
                Route::get('{id}', [AdminRefundController::class, 'show'])->name('show');
            });

        Route::prefix('appointments')
            ->name('appointments.')
            ->middleware('role:branch_manager,super_admin')
            ->group(function (): void {
                Route::get('/', [AdminAppointmentController::class, 'index'])->name('index');
                Route::get('calendar', [AdminAppointmentController::class, 'calendar'])->name('calendar');
                Route::get('attention-count', [\App\Http\Controllers\Api\V1\Admin\ClinicIncidentController::class, 'attention'])->name('attention-count');
                Route::get('pending-count', [AdminAppointmentController::class, 'pendingCount'])->name('pending-count');
                Route::get('{id}/events', [AdminAppointmentController::class, 'events'])->whereNumber('id')->name('events');
                Route::get('{id}/available-technicians', [AdminAppointmentController::class, 'availableTechnicians'])->whereNumber('id')->name('available-technicians');
                Route::post('walk-in', [AdminAppointmentController::class, 'walkIn'])->name('walk-in');
                Route::post('{id}/incidents/{incidentId}/resolve', [\App\Http\Controllers\Api\V1\Admin\ClinicIncidentController::class, 'resolve'])->whereNumber(['id', 'incidentId'])->name('incidents.resolve');
                Route::post('{id}/confirm', [AdminAppointmentController::class, 'confirm'])->name('confirm');
                Route::post('{id}/assign-technician', [AdminAppointmentController::class, 'assignTechnician'])->name('assign-technician');
                Route::post('{id}/start', [AdminAppointmentController::class, 'start'])->name('start');
                Route::post('{id}/complete', [AdminAppointmentController::class, 'complete'])->name('complete');
                Route::post('{id}/cancel', [AdminAppointmentController::class, 'cancel'])->name('cancel');
                Route::get('{id}', [AdminAppointmentController::class, 'show'])->name('show');
            });

        Route::get('customers/{customer}/skin-profile', [AdminSkinProfileController::class, 'show'])
            ->middleware('role:branch_manager,super_admin')
            ->name('customers.skin-profile.show');
    });

    Route::prefix('technician/appointments')
        ->name('technician.appointments.')
        ->middleware(['auth:sanctum', 'staff-session-generation', 'role:technician'])
        ->group(function (): void {
            Route::get('/', [TechnicianAppointmentController::class, 'index'])->name('index');
            Route::post('{id}/start', [TechnicianAppointmentController::class, 'start'])->name('start');
            Route::post('{id}/complete', [TechnicianAppointmentController::class, 'complete'])->name('complete');
            Route::get('{id}', [TechnicianAppointmentController::class, 'show'])->name('show');
        });

    // Cashier POS routes

    Route::get('technician/customers/{customer}/skin-profile', [TechnicianSkinProfileController::class, 'show'])
        ->middleware(['auth:sanctum', 'staff-session-generation', 'role:technician'])
        ->name('technician.customers.skin-profile.show');
    Route::prefix('cashier/pos')
        ->name('cashier.pos.')
        ->middleware(['auth:sanctum', 'staff-session-generation', 'role:cashier'])
        ->group(function (): void {
            Route::get('products', [PosController::class, 'products'])->name('products.index');
            Route::get('products/barcode/{barcode}', [PosController::class, 'barcode'])->name('products.barcode');
            Route::post('sessions', [PosController::class, 'storeSession'])->name('sessions.store');
            Route::get('sessions/{code}', [PosController::class, 'showSession'])->name('sessions.show');
            Route::post('sessions/{code}/items', [PosController::class, 'storeItem'])->name('sessions.items.store');
            Route::patch('sessions/{code}/items/{variantId}', [PosController::class, 'updateItem'])
                ->name('sessions.items.update');
            Route::delete('sessions/{code}/items/{variantId}', [PosController::class, 'destroyItem'])
                ->name('sessions.items.destroy');
            Route::patch('sessions/{code}/customer', [PosController::class, 'updateCustomer'])
                ->name('sessions.customer.update');
            Route::patch('sessions/{code}/payment-method', [PosController::class, 'updatePaymentMethod'])
                ->name('sessions.payment-method.update');
            Route::post('sessions/{code}/confirm', [PosController::class, 'confirm'])
                ->name('sessions.confirm');
        });

    Route::get('pos/display/{code}', [PosController::class, 'display'])->name('pos.display');

    // Location routes
    Route::prefix('locations')->name('locations.')->group(function (): void {
        Route::get('provinces', [LocationController::class, 'provinces'])->name('provinces');
        Route::get('provinces/{provinceId}/districts', [LocationController::class, 'districts'])->name('districts');
        Route::get('districts/{districtId}/wards', [LocationController::class, 'wards'])->name('wards');
    });

    // Public branch routes

    Route::get('branches', [BranchController::class, 'index'])->name('branches.index');

    // Public clinic routes
    Route::prefix('clinics')->name('clinics.')->group(function (): void {
        Route::get('/', [ClinicController::class, 'index'])->name('index');
        Route::get('{branchId}/services', [ClinicController::class, 'services'])->name('services.index');
        Route::get('{branchId}/services/{serviceId}/slots', [ClinicController::class, 'slots'])->name('services.slots');
    });

    Route::get('services/{service}/reviews', [ServiceReviewController::class, 'index'])
        ->name('services.reviews');

    // Public catalog routes
    Route::get('categories', [CategoryController::class, 'index'])->name('categories.index');
    Route::get('brands', [BrandController::class, 'index'])->name('brands.index');
    Route::get('brands/{slug}', [BrandController::class, 'show'])->name('brands.show');
    Route::get('products', [ProductController::class, 'index'])->name('products.index');
    Route::get('products/search', [ProductController::class, 'search'])->name('products.search');
    Route::get('products/{slug}/reviews', [ProductController::class, 'reviews'])->name('products.reviews');
    Route::get('products/{slug}', [ProductController::class, 'show'])->name('products.show');
});
