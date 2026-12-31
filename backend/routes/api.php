<?php

declare(strict_types=1);

use App\Http\Controllers\Admin\ActionCenterController as AdminActionCenterController;
use App\Http\Controllers\Admin\AlertController as AdminAlertController;
use App\Http\Controllers\Admin\AuthController as AdminAuthController;
use App\Http\Controllers\Admin\GameCoreController as AdminGameCoreController;
use App\Http\Controllers\Admin\InventoryController as AdminInventoryController;
use App\Http\Controllers\Admin\OrderController as AdminOrderController;
use App\Http\Controllers\Admin\OrderRoutingController;
use App\Http\Controllers\Admin\PackageController as AdminPackageController;
use App\Http\Controllers\Admin\ReportController as AdminReportController;
use App\Http\Controllers\Admin\RobloxPinController as AdminRobloxPinController;
use App\Http\Controllers\Admin\RobuxRouteController as AdminRobuxRouteController;
use App\Http\Controllers\Admin\SupplierController as AdminSupplierController;
use App\Http\Controllers\Api\AnajakPayWebhookController;
use App\Http\Controllers\Api\CustomerAuthController;
use App\Http\Controllers\Api\CustomerOrderController;
use App\Http\Controllers\Api\FreeFireController;
use App\Http\Controllers\Api\GameController;
use App\Http\Controllers\Api\GameCoreWebhookController;
use App\Http\Controllers\Api\LimbloxWebhookController;
use App\Http\Controllers\Api\LiveStockController;
use App\Http\Controllers\Api\MlbbController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\PackageController;
use App\Http\Controllers\Api\PayWayWebhookController;
use App\Http\Controllers\Api\RobloxController;
use App\Http\Controllers\Api\TopixWebhookController;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

// Limits are per IP address. The third value gives a limit its own counter. Without it, all of them would share one.
Route::middleware('throttle:60,1')->group(function (): void {
    Route::get('/games', [GameController::class, 'index']);
    Route::get('/packages', [PackageController::class, 'index']);
});

// Every open shop page asks each 2 minutes, and customers of one mobile carrier share an IP address. The answer is cached.
Route::get('/stock/roblox', LiveStockController::class)->middleware('throttle:300,1,live-stock');

// These call other services or create data, so they allow less.
Route::post('/mlbb/lookup', [MlbbController::class, 'lookup'])->middleware('throttle:20,1,mlbb-lookup');
Route::post('/freefire/lookup', [FreeFireController::class, 'lookup'])->middleware('throttle:20,1,freefire-lookup');
Route::post('/roblox/lookup', [RobloxController::class, 'lookup'])->middleware('throttle:20,1,roblox-lookup');
Route::post('/roblox/groups', [RobloxController::class, 'groups'])->middleware('throttle:10,1,roblox-groups');

// Only these routes know the session cookie of a customer. Never use statefulApi(): it would open the admin routes to that
// cookie, without the 2FA code of the admin login.
Route::middleware(EnsureFrontendRequestsAreStateful::class)->group(function (): void {
    Route::post('/orders', [OrderController::class, 'store'])->middleware('throttle:10,1,create-order');

    Route::post('/auth/register', [CustomerAuthController::class, 'register'])->middleware('throttle:10,1,customer-register');
    // The controller also limits the attempts per email address.
    Route::post('/auth/login', [CustomerAuthController::class, 'login'])->middleware('throttle:20,1,customer-login');

    Route::middleware(['auth:sanctum', 'throttle:60,1,customer'])->group(function (): void {
        Route::get('/auth/me', [CustomerAuthController::class, 'me']);
        Route::post('/auth/logout', [CustomerAuthController::class, 'logout']);
        Route::get('/my/orders', [CustomerOrderController::class, 'index']);
    });
});

// The limit is per order, see AppServiceProvider.
Route::get('/orders/t/{publicToken}', [OrderController::class, 'showByToken'])->middleware('throttle:order-status');

// POST, because the token that opens a PIN must not be part of the address. Addresses end up in logs.
Route::post('/orders/{orderNumber}/pin', [OrderController::class, 'showPin'])->middleware('throttle:20,1,order-pin');

// Protected by their signatures. All requests come from the servers of the supplier companies, so the limit is higher than for a customer.
Route::post('/webhooks/topix', TopixWebhookController::class)->middleware('throttle:300,1,topix-webhook');
Route::post('/webhooks/limblox', LimbloxWebhookController::class)->middleware('throttle:300,1,limblox-webhook');
Route::post('/webhooks/gamecore', GameCoreWebhookController::class)->middleware('throttle:300,1,gamecore-webhook');
Route::post('/webhooks/anajakpay', AnajakPayWebhookController::class)->middleware('throttle:300,1,anajakpay-webhook');
// This one has no signature. It only makes us ask PayWay about an order.
Route::post('/webhooks/payway', PayWayWebhookController::class)->middleware('throttle:300,1,payway-webhook');

Route::prefix('admin')->group(function (): void {
    // Only for the cookie of a trusted device. The other admin routes read no cookie.
    Route::middleware(EncryptCookies::class)->group(function (): void {
        Route::get('/login', [AdminAuthController::class, 'loginOptions'])->middleware('throttle:60,1,admin-login-options');
        Route::post('/login', [AdminAuthController::class, 'login'])->middleware('throttle:10,1,admin-login');
    });

    Route::middleware(['auth:sanctum', 'role:admin', 'throttle:120,1,admin'])->whereNumber('id')->group(function (): void {
        Route::post('/logout', [AdminAuthController::class, 'logout']);
        Route::get('/orders', [AdminOrderController::class, 'index']);
        Route::get('/orders/{id}', [AdminOrderController::class, 'show']);
        Route::patch('/orders/{id}/status', [AdminOrderController::class, 'updateStatus']);
        Route::patch('/orders/{id}/payment-mismatch', [AdminOrderController::class, 'resolvePaymentMismatch']);
        Route::get('/orders/{id}/routing-candidates', [OrderRoutingController::class, 'candidates'])
            ->middleware(['owner.routing', 'throttle:30,1,routing-candidates']);
        Route::post('/orders/{id}/routing-decisions', [OrderRoutingController::class, 'store'])
            ->middleware(['owner.routing', 'throttle:10,1,routing-decisions']);
        Route::get('/packages', [AdminPackageController::class, 'index']);
        Route::post('/packages', [AdminPackageController::class, 'store']);
        Route::patch('/packages/{id}', [AdminPackageController::class, 'update']);
        Route::patch('/roblox/robux', [AdminPackageController::class, 'pauseRobux']);
        Route::get('/roblox/routes', [AdminRobuxRouteController::class, 'index']);
        Route::patch('/roblox/routes/{route}', [AdminRobuxRouteController::class, 'update']);
        // Up to one question to Limblox for each package.
        Route::post('/roblox/routes/{route}/prices', [AdminRobuxRouteController::class, 'setPrices'])->middleware('throttle:3,1,route-prices');
        Route::get('/roblox/gamecore', [AdminGameCoreController::class, 'index']);
        // One question to GameCore.
        Route::post('/roblox/gamecore/sync', [AdminGameCoreController::class, 'sync'])->middleware('throttle:6,1,gamecore-sync');
        Route::post('/roblox/gamecore/prices', [AdminGameCoreController::class, 'setPrices']);
        Route::post('/roblox/gamecore/products/{id}/link', [AdminGameCoreController::class, 'link']);
        Route::patch('/roblox/gamecore/products/{id}', [AdminGameCoreController::class, 'update']);
        Route::get('/roblox/pins', [AdminRobloxPinController::class, 'index']);
        Route::post('/roblox/pins', [AdminRobloxPinController::class, 'store']);
        Route::get('/reports/daily', [AdminReportController::class, 'daily']);
        Route::get('/alerts', [AdminAlertController::class, 'index']);
        Route::get('/alerts/summary', [AdminAlertController::class, 'summary']);
        Route::get('/alerts/{id}', [AdminAlertController::class, 'show']);
        Route::patch('/alerts/{id}/acknowledge', [AdminAlertController::class, 'acknowledge']);
        Route::patch('/alerts/{id}/resolve', [AdminAlertController::class, 'resolve']);
        Route::get('/action-center/summary', [AdminActionCenterController::class, 'summary']);
        Route::get('/action-center/issues', [AdminActionCenterController::class, 'index']);
        Route::get('/action-center/issues/{issue}', [AdminActionCenterController::class, 'show']);
        Route::post('/action-center/issues/{issue}/notes', [AdminActionCenterController::class, 'storeNote']);
        Route::patch('/action-center/issues/{issue}/acknowledge', [AdminActionCenterController::class, 'acknowledge']);
        Route::patch('/action-center/issues/{issue}/resolve', [AdminActionCenterController::class, 'resolve']);
        Route::get('/suppliers', [AdminSupplierController::class, 'index']);
        Route::patch('/suppliers/{code}', [AdminSupplierController::class, 'update']);
        Route::get('/inventory/mappings', [AdminSupplierController::class, 'mappings']);
        Route::patch('/inventory/mappings/{id}', [AdminSupplierController::class, 'updateMapping']);
        Route::get('/inventory/summary', [AdminInventoryController::class, 'summary']);
        Route::get('/inventory/items', [AdminInventoryController::class, 'items']);
        Route::get('/inventory/history', [AdminInventoryController::class, 'history']);
        Route::get('/inventory/trends', [AdminInventoryController::class, 'trends']);
        Route::get('/suppliers/{code}/runs', [AdminInventoryController::class, 'runs']);
        // The limit is per supplier, see AppServiceProvider.
        Route::post('/suppliers/{code}/refresh', [AdminInventoryController::class, 'refresh'])->middleware('throttle:inventory-refresh');
    });
});
