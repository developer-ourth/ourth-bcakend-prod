<?php

use App\Http\Controllers\Api\Admin\UploadController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\AppSettingController;
use App\Http\Controllers\Api\Consumer\AddressController;
use App\Http\Controllers\Api\Consumer\CartController;
use App\Http\Controllers\Api\Consumer\DeviceTokenController;
use App\Http\Controllers\Api\Consumer\MobileOrderController;
use App\Http\Controllers\Api\Consumer\NotificationController;
use App\Http\Controllers\Api\Consumer\PaymentMethodController;
use App\Http\Controllers\Api\Consumer\ProfileController;
use App\Http\Controllers\Api\Consumer\QrScanController;
use App\Http\Controllers\Api\Consumer\RatingController;
use App\Http\Controllers\Api\Consumer\RewardController;
use App\Http\Controllers\Api\Consumer\SubscriptionController;
use App\Http\Controllers\Api\Consumer\TaxProfileController;
use App\Http\Controllers\Api\Consumer\VendorDiscoveryController;
use App\Http\Controllers\Api\Consumer\WishlistController;
use App\Http\Controllers\Api\Dashboard\AdminDashboardController;
use App\Http\Controllers\Api\Dashboard\ConsumerDashboardController;
use App\Http\Controllers\Api\Dashboard\FinanceDashboardController;
use App\Http\Controllers\Api\Dashboard\FounderDashboardController;
use App\Http\Controllers\Api\Dashboard\MarketingDashboardController;
use App\Http\Controllers\Api\Dashboard\OperationsDashboardController;
use App\Http\Controllers\Api\Dashboard\VendorDashboardController;
use App\Http\Controllers\Api\Dashboard\WasteManagementDashboardController;
use App\Http\Controllers\Api\KYCApprovalController;
use App\Http\Controllers\Api\MediaController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\VendorController;
use App\Http\Controllers\Api\RazorpayWebhookController;
use App\Http\Controllers\Api\ShadowfaxWebhookController;
use Illuminate\Support\Facades\Route;

/**
 * API v1 Routes
 *
 * All routes are versioned to allow multiple API versions in future.
 * Phase 1: v1 endpoints for vendor onboarding
 * Phase 2: Can add /api/v2 routes for new services/features without breaking v1
 */
Route::prefix('v1')->group(function () {

    // Razorpay Webhook (Public)
    Route::post('/webhook/razorpay', [RazorpayWebhookController::class, 'handle']);

    // Shadowfax Webhook (Public)
    Route::post('/webhooks/shadowfax', [ShadowfaxWebhookController::class, 'handleWebhook']);

    // Meta webhooks (Public, signed with META_APP_SECRET)
    Route::middleware('meta.signature')->group(function () {
        // WhatsApp Cloud API: CTWA ad attribution + new-contact leads, then forwarded to Chatwoot
        Route::get('/webhooks/whatsapp', [\App\Http\Controllers\Api\WhatsappWebhookController::class, 'verifyWebhook']);
        Route::post('/webhooks/whatsapp', [\App\Http\Controllers\Api\WhatsappWebhookController::class, 'handleWebhook']);

        // Meta Lead Ads form submissions
        Route::get('/webhooks/meta-lead-form', [\App\Http\Controllers\Api\MetaLeadAdsController::class, 'verifyWebhook']);
        Route::post('/webhooks/meta-lead-form', [\App\Http\Controllers\Api\MetaLeadAdsController::class, 'handleWebhook']);

        // Instagram DMs and comments
        Route::get('/webhooks/instagram', [\App\Http\Controllers\Api\InstagramWebhookController::class, 'verifyWebhook']);
        Route::post('/webhooks/instagram', [\App\Http\Controllers\Api\InstagramWebhookController::class, 'handleWebhook']);
    });

    // Tracked WhatsApp links (Instagram bio / stories / influencers), public
    Route::post('/marketing/links/{code}/click', [\App\Http\Controllers\Api\MarketingLinkController::class, 'click'])
        ->middleware('throttle:60,1');
    // Tracked links inside WhatsApp messages (<shop>/r/<token>), public
    Route::post('/marketing/r/{token}', [\App\Http\Controllers\Api\MarketingLinkController::class, 'track'])
        ->where('token', '[A-Za-z0-9]{6,16}')
        ->middleware('throttle:120,1');

    // WhatsApp & Instagram marketing: inbox, leads, campaigns, automation
    Route::prefix('admin/marketing')->middleware(['auth:sanctum', 'role:admin,marketing'])->group(function () {
        $inbox = \App\Http\Controllers\Api\Admin\Marketing\InboxController::class;
        $campaigns = \App\Http\Controllers\Api\Admin\Marketing\CampaignController::class;
        $automation = \App\Http\Controllers\Api\Admin\Marketing\AutomationController::class;

        Route::get('/summary', [$inbox, 'summary']);
        Route::get('/conversations', [$inbox, 'conversations']);
        Route::get('/conversations/{contact}', [$inbox, 'show']);
        Route::post('/conversations/{contact}/send', [$inbox, 'send'])->middleware('throttle:60,1');
        Route::get('/contacts', [$inbox, 'contacts']);
        Route::patch('/contacts/{contact}', [$inbox, 'update']);
        Route::get('/team', [$inbox, 'team']);
        Route::get('/products', [$inbox, 'products']);

        Route::get('/campaigns', [$campaigns, 'index']);
        Route::post('/campaigns', [$campaigns, 'store'])->middleware('throttle:20,1');
        Route::get('/campaigns/{campaign}', [$campaigns, 'show']);
        Route::post('/campaigns/{campaign}/cancel', [$campaigns, 'cancel']);
        Route::post('/audience/preview', [$campaigns, 'preview']);
        Route::post('/campaigns-test', [$campaigns, 'test'])->middleware('throttle:10,1');
        Route::get('/templates', [$campaigns, 'templates']);
        Route::post('/templates/sync', [$campaigns, 'syncTemplates'])->middleware('throttle:10,1');

        Route::get('/sequences', [$automation, 'sequences']);
        Route::post('/sequences', [$automation, 'saveSequence']);
        Route::put('/sequences/{sequence}', [$automation, 'saveSequence']);
        Route::delete('/sequences/{sequence}', [$automation, 'deleteSequence']);
        Route::get('/links', [$automation, 'links']);
        Route::post('/links', [$automation, 'saveLink']);
        Route::put('/links/{link}', [$automation, 'saveLink']);
        Route::delete('/links/{link}', [$automation, 'deleteLink']);
        Route::get('/auto-replies', [$automation, 'autoReplies']);
        Route::post('/auto-replies', [$automation, 'saveAutoReply']);
        Route::put('/auto-replies/{rule}', [$automation, 'saveAutoReply']);
        Route::delete('/auto-replies/{rule}', [$automation, 'deleteAutoReply']);
        Route::get('/automations', [$automation, 'automations']);
        Route::put('/automations/{event}', [$automation, 'saveAutomation']);
        Route::get('/settings', [$automation, 'settings']);
        Route::put('/settings', [$automation, 'saveSettings']);
    });

    // CRM: Marketing Attribution, WhatsApp Broadcast & Sales Lead Pipeline
    Route::prefix('admin')->middleware(['auth:sanctum', 'role:admin,marketing'])->group(function () {
        Route::get('/marketing-attribution', [\App\Http\Controllers\Api\Admin\MarketingAttributionController::class, 'index']);
        Route::post('/whatsapp-broadcast', [\App\Http\Controllers\Api\Admin\MarketingAttributionController::class, 'sendBroadcast'])
            ->middleware('throttle:10,1');

        Route::get('/sales-leads', [\App\Http\Controllers\Api\Admin\MarketingAttributionController::class, 'salesLeads']);
        Route::put('/sales-leads/{id}', [\App\Http\Controllers\Api\Admin\MarketingAttributionController::class, 'updateLeadStatus']);
        Route::post('/discover-leads', [\App\Http\Controllers\Api\Admin\GooglePlacesLeadController::class, 'discover'])
            ->middleware('throttle:10,1');
        Route::post('/import-csv-leads', [\App\Http\Controllers\Api\Admin\CsvLeadImportController::class, 'import']);
    });

    // Zoho Inventory integration: status, manual stock sync, order retry
    Route::prefix('admin/zoho')->middleware(['auth:sanctum', 'role:admin,operations,finance'])->group(function () {
        Route::get('/status', [\App\Http\Controllers\Api\Admin\ZohoInventoryController::class, 'status']);
        Route::post('/sync-stock', [\App\Http\Controllers\Api\Admin\ZohoInventoryController::class, 'syncStock'])->middleware('throttle:6,1');
        Route::post('/orders/{order}/retry', [\App\Http\Controllers\Api\Admin\ZohoInventoryController::class, 'retryOrder'])->middleware('throttle:30,1');
    });

    Route::get('/media/{path}', [MediaController::class, 'show'])
        ->where('path', '.*')
        ->name('media.show');

    // App Settings (Public)
    Route::get('/app-settings', [AppSettingController::class, 'index']);
    Route::get('/website-settings', [AppSettingController::class, 'index']);

    // Active Coupons (Public)
    Route::get('/coupons/active', [\App\Http\Controllers\Admin\AdminCouponController::class, 'activeCoupons']);

    // NOTE: Public migration runner was removed — it was a security vulnerability.
    // Run migrations via: php artisan migrate --force (on the server directly, or via CI/CD pipeline).


    // Authentication Routes (no auth required)
    // Throttle: 60 attempts per minute per IP to prevent brute-force attacks but allow normal usage
    Route::prefix('auth')->middleware('throttle:60,1')->group(function () {
        Route::post('/login', [AuthController::class, 'login']);
        Route::post('/login-vendor', [AuthController::class, 'loginWithVendorId']);
        Route::post('/register', [AuthController::class, 'register']);
        Route::post('/google', [AuthController::class, 'google']);
        Route::post('/otp/send-email', [AuthController::class, 'sendEmailOtp']);
        Route::post('/otp/send-phone', [AuthController::class, 'sendPhoneOtp']);
        Route::post('/otp/send-sms', [AuthController::class, 'sendPhoneOtp']);
        Route::post('/otp/send', [AuthController::class, 'sendEmailOtp']);
        Route::post('/otp/verify', [AuthController::class, 'verifyOtp']);
        Route::post('/forgot-password', [AuthController::class, 'forgotPassword']);
        Route::post('/reset-password', [AuthController::class, 'resetPassword']);
        Route::post('/reset-password-otp', [AuthController::class, 'resetPasswordWithOtp']);
        Route::post('/logout', [AuthController::class, 'logout'])->middleware('auth:sanctum');
        Route::get('/user', [AuthController::class, 'user'])->middleware('auth:sanctum');
        Route::get('/vendor-status', [AuthController::class, 'vendorStatus'])->middleware('auth:sanctum');
    });

    // Phase 1: Vendor Onboarding & KYC
    Route::prefix('vendors')->group(function () {
        // Public endpoints (no auth required for registration)
        Route::post('/register', [VendorController::class, 'register']);
        Route::post('/kyc/upload', [VendorController::class, 'uploadKyc']);
        Route::post('/kyc/upload-file', [VendorController::class, 'uploadKycDocumentFile']);
        Route::get('/{vendor}/approval-status', [VendorController::class, 'approvalStatus']);
        Route::get('/{vendor}/qr', [VendorController::class, 'getQrCode']);

        // Protected endpoints (auth required)
        Route::middleware('auth:sanctum')->group(function () {
            Route::post('/resend-vendor-id-email', [VendorController::class, 'resendVendorIdEmail']); // Resend vendor ID email
        });

        // Admin endpoints
        Route::middleware(['auth:sanctum', 'admin'])->group(function () {
            Route::post('/{vendor}/approve', [VendorController::class, 'approve']);
            Route::post('/{vendor}/reject', [VendorController::class, 'reject']);
        });
    });

    // KYC Approval Management (Admin only)
    Route::prefix('kyc-approvals')->middleware(['auth:sanctum', 'admin'])->group(function () {
        Route::get('/', [KYCApprovalController::class, 'index']); // List pending KYC approvals
        Route::get('/{vendor}', [KYCApprovalController::class, 'show']); // Get KYC details
        Route::post('/{vendor}/approve', [KYCApprovalController::class, 'approve']); // Approve KYC
        Route::post('/{vendor}/reject', [KYCApprovalController::class, 'reject']); // Reject KYC
    });

    // Order Management (Admin + Operations)
    Route::prefix('orders')->middleware(['auth:sanctum', 'role:admin,operations,founder'])->group(function () {
        Route::get('/', [OrderController::class, 'index']); // List all orders
        Route::get('/stats', [OrderController::class, 'stats']); // Get order statistics
        Route::post('/', [OrderController::class, 'store']); // Create order
        Route::get('/{order}', [OrderController::class, 'show']); // Get order details
        Route::post('/{order}/confirm', [OrderController::class, 'confirm']); // Confirm order (pending → confirmed)
        Route::post('/{order}/process', [OrderController::class, 'process']); // Ready Box (confirmed → processing)
        Route::post('/{order}/dispatch', [OrderController::class, 'dispatch']); // Dispatch (processing → out_for_delivery)
        Route::post('/{order}/deliver', [OrderController::class, 'deliver']); // Mark order as delivered
        Route::post('/{order}/cancel', [OrderController::class, 'cancel']); // Cancel order
        Route::post('/{order}/tracking/location', [MobileOrderController::class, 'updateLocation']); // Update rider GPS
    });

    // User Management (Admin only)
    Route::prefix('users')->middleware(['auth:sanctum', 'admin'])->group(function () {
        Route::get('/', [UserController::class, 'index']); // List all users
        Route::get('/stats', [UserController::class, 'stats']); // Get user statistics
        Route::post('/bulk-delete', [UserController::class, 'bulkDelete']); // Bulk delete users
        Route::get('/{user}', [UserController::class, 'show']); // Get user details
        Route::patch('/{user}/role', [UserController::class, 'updateRole']); // Update user role
        Route::delete('/{user}', [UserController::class, 'destroy']); // Delete user
    });

    // ── Marketplace: Products & Categories ────────────────────────────────────

    // Public product & category listing (no auth required)
    Route::get('/categories', [CategoryController::class, 'index']);
    Route::get('/products/{product}', [ProductController::class, 'show']);
    Route::get('/products/{product}/ratings', [ProductController::class, 'ratings']);

    // Admin product & category management
    Route::prefix('admin')->middleware(['auth:sanctum', 'admin'])->group(function () {
        Route::post('/upload-image', [UploadController::class, 'image']);

        Route::get('/products', [ProductController::class, 'index']);
        Route::post('/products', [ProductController::class, 'store']);
        Route::put('/products/{product}', [ProductController::class, 'update']);
        Route::delete('/products/{product}', [ProductController::class, 'destroy']);

        Route::post('/app-settings', [AppSettingController::class, 'store']);
        Route::post('/website-settings', [AppSettingController::class, 'store']);
        Route::get('/settings/secrets-status', [AppSettingController::class, 'secretsStatus']);

        Route::post('/categories', [CategoryController::class, 'store']);
        Route::put('/categories/{category}', [CategoryController::class, 'update']);
        Route::delete('/categories/{category}', [CategoryController::class, 'destroy']);

        Route::apiResource('coupons', \App\Http\Controllers\Admin\AdminCouponController::class);
    });

    // =========================================================================
    // Dashboard Routes (Phase 2)
    // =========================================================================
    Route::prefix('dashboard')->middleware('auth:sanctum')->group(function () {

        // 1. Founder / CXO Dashboard
        Route::middleware('role:founder,admin')->group(function () {
            Route::get('/founder', [FounderDashboardController::class, 'index']);
            Route::get('/founder/kpis', [FounderDashboardController::class, 'kpis']);
            Route::get('/founder/products', [FounderDashboardController::class, 'products']);
        });

        // 2. Vendor / Hawker Dashboard
        Route::middleware('role:vendor,admin')->prefix('vendor')->group(function () {
            Route::get('/{vendor}', [VendorDashboardController::class, 'index']);
            Route::get('/{vendor}/earnings', [VendorDashboardController::class, 'earnings']);
            Route::get('/{vendor}/catalog', [VendorDashboardController::class, 'catalog']);
        });

        // 3. Consumer Dashboard
        Route::middleware('role:consumer,admin')->prefix('consumer')->group(function () {
            Route::get('/{user}', [ConsumerDashboardController::class, 'index']);
            Route::get('/{user}/nearby-vendors', [ConsumerDashboardController::class, 'nearbyVendors']);
            Route::get('/{user}/rewards', [ConsumerDashboardController::class, 'rewardsSummary']);
        });

        // 4. Operations & Logistics Dashboard
        Route::middleware('role:operations,admin')->group(function () {
            Route::get('/operations', [OperationsDashboardController::class, 'index']);
            Route::get('/operations/routes', [OperationsDashboardController::class, 'routes']);
            Route::get('/operations/inventory', [OperationsDashboardController::class, 'inventory']);
        });

        // 5. Waste Management Dashboard
        Route::middleware('role:waste_management,admin')->group(function () {
            Route::get('/waste-management', [WasteManagementDashboardController::class, 'index']);
            Route::get('/waste-management/dustbins', [WasteManagementDashboardController::class, 'dustbins']);
            Route::get('/waste-management/collections', [WasteManagementDashboardController::class, 'collections']);
        });

        // 6. Finance & Investor Dashboard
        Route::middleware('role:finance,founder,admin')->group(function () {
            Route::get('/finance', [FinanceDashboardController::class, 'index']);
            Route::get('/finance/snapshots', [FinanceDashboardController::class, 'snapshots']);
        });

        // 7. Admin / Control Panel Dashboard
        Route::middleware('role:admin')->group(function () {
            Route::get('/admin', [AdminDashboardController::class, 'index']);
            Route::get('/admin/users', [AdminDashboardController::class, 'users']);
            Route::get('/admin/cities', [AdminDashboardController::class, 'cities']);
            Route::get('/admin/campaigns', [AdminDashboardController::class, 'campaigns']);
            Route::get('/admin/alerts', [AdminDashboardController::class, 'alerts']);
        });

        // 8. Marketing & Growth Dashboard
        Route::middleware('role:marketing,admin')->group(function () {
            Route::get('/marketing', [MarketingDashboardController::class, 'index']);
            Route::get('/marketing/campaigns/{campaign}', [MarketingDashboardController::class, 'campaignDetail']);
        });
    });

    // =========================================================================
    // Mobile App — Consumer API (Phase 1)
    // =========================================================================

    // Public discovery: no auth required
    Route::prefix('vendors')->group(function () {
        Route::get('/', [VendorDiscoveryController::class, 'index']);
        Route::get('/{vendor}', [VendorDiscoveryController::class, 'show']);
    });
    Route::get('/products', [VendorDiscoveryController::class, 'products']);

    // Authenticated consumer endpoints
    Route::prefix('me')->middleware('auth:sanctum')->group(function () {

        // Profile & Account Deletion
        Route::get('/profile', [ProfileController::class, 'show']);
        Route::patch('/profile', [ProfileController::class, 'update']);
        Route::put('/password', [ProfileController::class, 'updatePassword'])->middleware('throttle:6,1');
        Route::delete('/profile', [ProfileController::class, 'destroy']);
        Route::delete('/account', [ProfileController::class, 'destroy']);

        // Green Points / Rewards Wallet
        Route::get('/green-points', [\App\Http\Controllers\Api\Consumer\RewardController::class, 'getGreenPoints']);
        Route::get('/rewards', [\App\Http\Controllers\Api\Consumer\RewardController::class, 'index']);

        // Addresses
        Route::get('/addresses', [AddressController::class, 'index']);
        Route::post('/addresses', [AddressController::class, 'store']);
        Route::patch('/addresses/{address}', [AddressController::class, 'update']);
        Route::delete('/addresses/{address}', [AddressController::class, 'destroy']);

        // Cart
        Route::middleware('role:consumer,vendor,admin')->group(function () {
            Route::get('/cart', [CartController::class, 'show']);
            Route::post('/cart/items', [CartController::class, 'addItem']);
            Route::patch('/cart/items/{item}', [CartController::class, 'updateItem']);
            Route::delete('/cart/items/{item}', [CartController::class, 'removeItem']);
            Route::delete('/cart', [CartController::class, 'clear']);
            Route::post('/cart/coupon', [CartController::class, 'applyCoupon']);
            Route::delete('/cart/coupon', [CartController::class, 'removeCoupon']);
            Route::post('/cart/agent-code', [CartController::class, 'setAgentCode']);
            Route::delete('/cart/agent-code', [CartController::class, 'removeAgentCode']);
        });

        // Orders
        Route::middleware('role:consumer,vendor,admin')->group(function () {
            Route::get('/orders', [MobileOrderController::class, 'index']);
            Route::post('/orders', [MobileOrderController::class, 'store']);
            Route::get('/orders/{order}', [MobileOrderController::class, 'show']);
            Route::post('/orders/{order}/cancel', [MobileOrderController::class, 'cancel']);
            Route::get('/orders/{order}/invoice', [MobileOrderController::class, 'invoice']);
            Route::get('/orders/{order}/tracking', [MobileOrderController::class, 'tracking']);
            Route::post('/orders/{order}/payments/razorpay/initiate', [MobileOrderController::class, 'initiateRazorpayPayment']);
            Route::post('/orders/{order}/payments/razorpay/verify', [MobileOrderController::class, 'verifyRazorpayPayment']);
            Route::post('/orders/{order}/switch-cod', [MobileOrderController::class, 'switchToCod']);
        });

        // Device push tokens
        Route::post('/device-token', [DeviceTokenController::class, 'store']);
        Route::delete('/device-token', [DeviceTokenController::class, 'destroy']);

        // Subscriptions
        Route::get('/subscriptions', [SubscriptionController::class, 'index']);
        Route::post('/subscriptions', [SubscriptionController::class, 'store']);
        Route::get('/subscriptions/{subscription}', [SubscriptionController::class, 'show']);
        Route::patch('/subscriptions/{subscription}', [SubscriptionController::class, 'update']);

        // Rewards
        Route::get('/rewards', [RewardController::class, 'index']);
        Route::get('/rewards/catalog', [RewardController::class, 'catalog']);
        Route::post('/rewards/redeem', [RewardController::class, 'redeem']);

        // QR Scan
        Route::post('/qr/scan', [QrScanController::class, 'scan']);

        // Notifications
        Route::get('/notifications', [NotificationController::class, 'index']);
        Route::patch('/notifications/{notification}/read', [NotificationController::class, 'markRead']);
        Route::post('/notifications/mark-all-read', [NotificationController::class, 'markAllRead']);

        // Ratings
        Route::post('/ratings', [RatingController::class, 'store']);

        // Payment Methods
        Route::get('/payment-methods', [PaymentMethodController::class, 'index']);
        Route::post('/payment-methods', [PaymentMethodController::class, 'store']);
        Route::patch('/payment-methods/{paymentMethod}', [PaymentMethodController::class, 'update']);
        Route::delete('/payment-methods/{paymentMethod}', [PaymentMethodController::class, 'destroy']);

        // Tax / GST Profile
        Route::get('/tax-profile', [TaxProfileController::class, 'show']);
        Route::put('/tax-profile', [TaxProfileController::class, 'upsert']);

        // Wishlist / Collections
        Route::get('/wishlist', [WishlistController::class, 'index']);
        Route::post('/wishlist', [WishlistController::class, 'store']);
        Route::delete('/wishlist/{product}', [WishlistController::class, 'destroy']);
    });
});
