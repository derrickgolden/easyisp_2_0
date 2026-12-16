<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\OrganizationController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\CustomerController;
use App\Http\Controllers\Api\HotspotCustomerController;
use App\Http\Controllers\Api\PackageController;
use App\Http\Controllers\Api\HotspotPackageController;
use App\Http\Controllers\Api\SiteController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\HotspotPaymentController;
use App\Http\Controllers\Api\HotspotTransactionController;
use App\Http\Controllers\Api\TransactionController;
use App\Http\Controllers\Api\TicketController;
use App\Http\Controllers\Api\ExpenseController;
use App\Http\Controllers\Api\ReportsController;
use App\Http\Controllers\Api\InvoiceController;
use App\Http\Controllers\Api\PermissionController;
use App\Http\Controllers\Api\RoleController;
use App\Http\Controllers\Api\RadiusController;
use App\Http\Controllers\Api\SmsController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\WhatsappController;
use App\Http\Controllers\Api\EmailController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\HotspotDashboardController;
use App\Http\Controllers\Api\LeadController;
use App\Http\Controllers\Api\MikrotikController;
use App\Http\Controllers\Api\OltController;
use App\Http\Controllers\Api\OnuController;
use App\Http\Controllers\Api\SmartOltWebhookController;
use App\Http\Controllers\Api\SmartOltWebhookEventController;
use App\Http\Controllers\Api\PortalContextController;
use App\Http\Controllers\Api\PosUserStatusController;
use App\Http\Controllers\Api\Payments\DarajaHotspotController;
use App\Http\Controllers\Api\Payments\DarajaPaymentController;
use App\Http\Controllers\Api\Payments\PayheroPaymentController;
use App\Http\Controllers\Api\Payments\PayheroHotspotController;
use App\Http\Controllers\Api\Payments\KopokopoTillController;
use App\Http\Controllers\Api\Payments\KopokopoTillHotspotController;
use App\Http\Controllers\Api\OrganizationPaymentGatewayController;
use App\Http\Controllers\Api\Payments\AllHotspotPaymentController;
use App\Events\RandomNumberBroadcasted;
use App\Services\CustomerRadiusService;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

// Health check route
Route::get('/health', function () {
    return response()->json(['status' => 'OK'], 200);
});

// Public auth routes
Route::post('/auth/register', [AuthController::class, 'register']);
Route::post('/auth/login', [AuthController::class, 'login']);
Route::post('/system/auth/login', [AuthController::class, 'loginSystemAdmin']);
Route::post('/auth/customer/login', [AuthController::class, 'loginCustomer']);

// Public RADIUS routes (for WiFi authentication)
Route::post('/radius/authenticate', [RadiusController::class, 'authenticate']);
Route::get('/radius/config/{username}', [RadiusController::class, 'getConfig']);
Route::post('/radius/verify/{username}', [RadiusController::class, 'verify']);

// Public hotspot package routes for Mikrotik login page
Route::get('/hotspot/packages', [HotspotPackageController::class, 'publicIndex']);
Route::get('/customer/resolve-portal', [PortalContextController::class, 'resolve']);
Route::get('/customer/packages', [PortalContextController::class, 'packages']);
Route::post('/customer/payments/initiate', [DarajaPaymentController::class, 'customerStkPush']);
Route::get('/customer/{id}', [PortalContextController::class, 'customer']);
Route::get('/portal/pppoe-payment', [SiteController::class, 'pppoePaymentPortal']);
Route::post('/payments/hotspot', [AllHotspotPaymentController::class, 'stkPush']);
Route::get('/payments/hotspot/check-status', [AllHotspotPaymentController::class, 'checkStatus']);
Route::post('/hotspot/claim-code', [AllHotspotPaymentController::class, 'claimCode']);
Route::post('/hotspot/sync-device', [HotspotCustomerController::class, 'syncDevice']);

// Public M-Pesa C2B routes
Route::post('/payments/c2b/{token}/validation', [PaymentController::class, 'c2bValidation']);
Route::post('/payments/c2b/{token}/confirmation', [PaymentController::class, 'c2bConfirmation']);

// HOTSPOT CALLBACK ROUTES
Route::post('/payments/daraja/hotspot/{token}/callback', [DarajaHotspotController::class, 'stkCallback']);
Route::post('/payments/kopokopo/hotspot/{token}/stk/callback', [KopokopoTillHotspotController::class, 'stkCallback']);
Route::post('/payments/payhero/hotspot/{token}/stk/callback', [PayheroHotspotController::class, 'stkCallback']);

// SmartOLT webhook route
Route::post('/smartolt/webhook/{token}', [SmartOltWebhookController::class, 'store']);

// PPPOE CALLBACK ROUTES
Route::post('/payments/daraja/{token}/stk/callback', [DarajaPaymentController::class, 'stkCallback']);
Route::post('/payments/daraja/{token}/transaction-status/callback', [PaymentController::class, 'darajaTransactionStatusCallback']);
Route::post('/payments/kopokopo/{token}/stk/callback', [KopokopoTillController::class, 'stkCallback']);
Route::post('/payments/payhero/{token}/stk/callback', [PayheroPaymentController::class, 'stkCallback']);


// system-admin-only routes
Route::middleware(['auth:sanctum', 'abilities:access-system', 'permissions.team'])
    ->prefix('system')->group(function () {
        Route::get('/organizations', [OrganizationController::class, 'listAll']);
        Route::post('/organizations', [OrganizationController::class, 'store']);
        Route::get('/organizations/{id}', [OrganizationController::class, 'show']);
        Route::get('/organizations/{id}/license-billing', [OrganizationController::class, 'licenseBillingById']);
        Route::patch('/organizations/{id}/license-billing/{snapshotId}/status', [OrganizationController::class, 'updateLicenseBillingStatusById']);
        Route::put('/organizations/{id}', [OrganizationController::class, 'updateById']);
        Route::delete('/organizations/{id}', [OrganizationController::class, 'destroy']);

        // Site management (system admin)
        Route::get('/sites', [SiteController::class, 'systemIndex']);
        Route::get('/sites/{id}', [SiteController::class, 'show']);
        Route::put('/sites/{id}', [SiteController::class, 'update']);
        Route::delete('/sites/{id}', [SiteController::class, 'destroy']);

        // User management
        Route::apiResource('/users', UserController::class);

        // POS users status management routes (separate laravel_pos database)
        Route::get('/pos-users', [PosUserStatusController::class, 'index']);
        Route::patch('/pos-users/{id}/toggle-status', [PosUserStatusController::class, 'toggleStatus']);
});

// Admin routes
Route::middleware(['auth:sanctum', 'ability:access-admin', 'permissions.team'])->group(function () {
    // Auth routes
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::patch('/notifications/read-all', [NotificationController::class, 'markAllAsRead']);
    Route::patch('/notifications/{id}/read', [NotificationController::class, 'markAsRead']);
    
    // Dashboard routes
    Route::get('/dashboard/stats', [DashboardController::class, 'getStats']);
    Route::get('/dashboard/revenue-chart', [DashboardController::class, 'getRevenueChart']);
    Route::get('/reports/financial-summary', [ReportsController::class, 'financialSummary']);

    // Hotspot dashboard aliases used by the frontend dashboard client.
    Route::get('/hotspot-dashboard/stats', [HotspotDashboardController::class, 'getStats']);
    Route::get('/hotspot-dashboard/revenue-chart', [HotspotDashboardController::class, 'getRevenueChart']);

    // Reverb test routes
    Route::post('/reverb/test/random-number', function (Request $request) {
        if (! filter_var(env('REVERB_RANDOM_TEST_ENABLED', false), FILTER_VALIDATE_BOOL)) {
            return response()->json([
                'message' => 'Random number broadcasting is disabled.',
            ], 503);
        }

        $data = $request->validate([
            'min' => ['nullable', 'integer'],
            'max' => ['nullable', 'integer'],
        ]);

        $min = $data['min'] ?? 1;
        $max = $data['max'] ?? 9999;

        if ($min >= $max) {
            return response()->json([
                'message' => 'The min value must be less than max.',
            ], 422);
        }

        $number = random_int($min, $max);

        event(new RandomNumberBroadcasted($number));

        return response()->json([
            'message' => 'Random number broadcasted successfully.',
            'channel' => 'test.random-numbers',
            'event' => 'test.random-number',
            'data' => [
                'number' => $number,
                'generatedAt' => now()->toIso8601String(),
            ],
        ]);
    })->middleware('throttle:30,1');
    
    Route::get('/mikrotik/user-traffic', [MikrotikController::class, 'getUserTraffic']);
    
    // Organization routes
    Route::get('/olts', [OltController::class, 'index'])->middleware(['permission:view-olt', 'throttle:30,1']);
    Route::post('/olts/refresh', [OltController::class, 'refresh'])->middleware(['permission:view-olt', 'throttle:30,1']);
    Route::get('/smartolt/webhook-events', [SmartOltWebhookEventController::class, 'index'])->middleware(['permission:view-olt', 'throttle:30,1']);
    Route::get('/onus', [OnuController::class, 'index'])->middleware(['permission:view-onu', 'throttle:30,1']);
    Route::get('/onus/unconfigured', [OnuController::class, 'unconfigured'])->middleware(['permission:view-onu', 'throttle:30,1']);
    Route::post('/onus/refresh', [OnuController::class, 'refresh'])->middleware(['permission:view-onu', 'throttle:30,1']);
    Route::get('/organization/payment-gateways', [OrganizationPaymentGatewayController::class, 'index']);
    Route::post('/organization/payment-gateways', [OrganizationPaymentGatewayController::class, 'store']);
    Route::get('/organization/license-billing', [OrganizationController::class, 'licenseBilling']);
    Route::post('/organization/upload-logo', [OrganizationController::class, 'uploadLogo']);
    Route::get('/organization/{id}', [OrganizationController::class, 'show']);
    Route::get('/organization', [OrganizationController::class, 'index']);
    Route::put('/organization', [OrganizationController::class, 'update']);
    
    // User management
    Route::apiResource('/users', UserController::class);

    // permission management
    Route::get('/permissions', [PermissionController::class, 'index']);
    
    // Role management
    Route::apiResource('/roles', RoleController::class);
    
    // Lead management
    Route::apiResource('/leads', LeadController::class);
    Route::get('/leads-stats', [LeadController::class, 'stats']);
  
    
    // Customer management
    // hotspot
    Route::get('/hotspot-customers/{id}/with-relations', [HotspotCustomerController::class, 'showWithRelations']);
    Route::get('/hotspot-customers/{id}/technical-specs', [HotspotCustomerController::class, 'technicalSpecs']);
    Route::get('/hotspot-customers/{id}/devices', [HotspotCustomerController::class, 'devices']);
    Route::post('/hotspot-customers/{customer}/pause-subscription', [HotspotCustomerController::class, 'pauseSubscription']);
    Route::post('/hotspot-customers/{customer}/resume-subscription', [HotspotCustomerController::class, 'resumeSubscription']);
    Route::post('/hotspot-customers/{customer}/refresh-session', [HotspotCustomerController::class, 'refreshSession']);
    Route::post('/hotspot-customers/{customer}/revoke-session', [HotspotCustomerController::class, 'revokeSession']);
    Route::apiResource('/hotspot-customers', HotspotCustomerController::class);
    // pppoe
    Route::get('/customers/organization', [CustomerController::class, 'getByOrganization']);
    Route::get('/customers/{id}/with-relations', [CustomerController::class, 'showWithRelations']);
    Route::post('/customers/bulk-expiry', [CustomerController::class, 'bulkUpdateExpiry']);
    Route::post('/customers/{customer}/pause-subscription', [CustomerController::class, 'pauseSubscription']);
    Route::post('/customers/{customer}/resume-subscription', [CustomerController::class, 'resumeSubscription']);
    Route::apiResource('/customers', CustomerController::class);
    

    // Customer RADIUS sync routes
    Route::get('/customers/{id}/technical-specs', [CustomerController::class, 'technicalSpecs']);
    Route::post('/customers/{id}/sync-radius', [CustomerController::class, 'syncToRadius']);
    Route::post('/customers/sync-all-radius', [CustomerController::class, 'syncAllToRadius']);
    Route::get('/customers/{id}/radius-status', [CustomerController::class, 'getRadiusStatus']);
    Route::post('/customers/{id}/reset-mac-binding', [CustomerController::class, 'resetMacBinding']);

  
    
    // Customer pause/resume subscription routes
    

    // Package management
    Route::apiResource('/packages', PackageController::class);
    Route::apiResource('/hotspot-packages', HotspotPackageController::class);
    
    // Site management
    Route::apiResource('/sites', SiteController::class);
    Route::get('/sites/{id}/ipam', [SiteController::class, 'getIpamData']);
    Route::get('/sites/{id}/hotspot-template', [SiteController::class, 'downloadHotspotTemplate']);
    Route::post('/sites/{id}/reboot', [MikrotikController::class, 'rebootSite']);
    
    // Payment management
    Route::post('/payments/payhero/stkpush', [PayheroPaymentController::class, 'stkPush']);
    Route::post('/payments/daraja/stkpush', [DarajaPaymentController::class, 'adminStkPush']);
    Route::post('/payments/daraja/transaction-status', [PaymentController::class, 'checkDarajaTransactionStatus']);
    Route::get('/payments/daraja/transaction-status/{conversationId}', [PaymentController::class, 'getDarajaTransactionStatusResult'])
        ->where('conversationId', '[A-Za-z0-9._-]+');
    Route::post('/payments/kopokopo/stkpush', [KopokopoTillController::class, 'adminStkPush']);
    Route::get('/payments/payhero/check-status', [PaymentController::class, 'checkPaymentStatus']);
    Route::get('/payments/pending', [PaymentController::class, 'pending']);
    Route::get('/payments/customer/{customerId}', [PaymentController::class, 'getByCustomer']);
    Route::post('/payments/{paymentId}/resolve', [PaymentController::class, 'resolvePending']);
    Route::post('/payments/c2b/register-urls', [PaymentController::class, 'registerC2BUrls']);
    Route::apiResource('/payments', PaymentController::class);

    Route::get('/hotspot-payments/pending', [HotspotPaymentController::class, 'pending']);
    Route::post('/hotspot-payments/{paymentId}/resolve', [HotspotPaymentController::class, 'resolvePending']);
    Route::get('/hotspot-payments/export', [HotspotPaymentController::class, 'exportCsv']);
    Route::apiResource('/hotspot-payments', HotspotPaymentController::class);
    Route::get('/hotspot-payments/customer/{customerId}', [HotspotPaymentController::class, 'getByCustomer']);
    
    // Transaction management
    Route::apiResource('/transactions', TransactionController::class);
    Route::get('/transactions/customer/{customerId}', [TransactionController::class, 'getByCustomer']);

    Route::apiResource('/hotspot-transactions', HotspotTransactionController::class);
    Route::get('/hotspot-transactions/customer/{customerId}', [HotspotTransactionController::class, 'getByCustomer']);
    
    // Ticket management
    Route::apiResource('/tickets', TicketController::class);
    Route::get('/tickets/customer/{customerId}', [TicketController::class, 'getByCustomer']);
    
    // Expense management
    Route::get('/expenses/stats', [ExpenseController::class, 'stats']);
    Route::apiResource('/expenses', ExpenseController::class);

    // Invoice management
    Route::apiResource('/invoices', InvoiceController::class);
    
    // RADIUS management routes
    Route::get('/radius/wifi-access/{username}', [RadiusController::class, 'getWifiAccess']);
    Route::post('/radius/create-user', [RadiusController::class, 'createUser']);
    Route::put('/radius/update-password/{username}', [RadiusController::class, 'updatePassword']);
    Route::get('/radius/users', [RadiusController::class, 'listUsers']);
    Route::get('/radius/groups', [RadiusController::class, 'listGroups']);
    Route::delete('/radius/user/{username}', [RadiusController::class, 'deleteUser']);
    
    // Customer RADIUS sync routes
    Route::post('/radius/sync-customer/{customerId}', [RadiusController::class, 'syncCustomer']);
    Route::post('/radius/sync-all-customers', [RadiusController::class, 'syncAllCustomers']);
    Route::get('/radius/customer-status/{customerId}', [RadiusController::class, 'getCustomerRadiusStatus']);
    
    // SMS sending routes
    Route::post('/sms/send', [SmsController::class, 'send']);
    Route::post('/sms/send-bulk', [SmsController::class, 'sendBulk']);
    Route::get('/sms/logs', [SmsController::class, 'getLogs']);

    // WhatsApp sending routes
    Route::post('/whatsapp/send', [WhatsappController::class, 'send']);

    // Email sending route
    Route::post('/email/send', [EmailController::class, 'send']);

});

// Customer routes
Route::middleware(['auth:sanctum', 'ability:access-portal', 'permissions.team'])->group(function () {
    Route::get('/my-balance', [CustomerController::class, 'balance']);
});