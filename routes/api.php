<?php

use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\AnmatController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BrandController as ApiBrandController;
use App\Http\Controllers\Api\CatalogController;
use App\Http\Controllers\Api\FavoriteController;
use App\Http\Controllers\Api\CategoryController as ApiCategoryController;
use App\Http\Controllers\Api\HistoryController;
use App\Http\Controllers\Api\IngredientController;
use App\Http\Controllers\Api\NewsletterSubscriberController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\OfflineCatalogController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\ProductReportController;
use App\Http\Controllers\Api\ProductSubmissionController;
use App\Http\Controllers\Api\ProfileAvatarController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\ProfileSharingController;
use App\Http\Controllers\Api\DeviceController;
use App\Http\Controllers\Api\ScannerController;
use App\Http\Controllers\Api\SubscriptionController;
use App\Http\Controllers\Api\GooglePlaySubscriptionController;
use App\Http\Controllers\Api\Admin\AdminCatalogController;
use App\Http\Controllers\Web\CategoryController;
use App\Http\Controllers\Api\BrandPageController;
use App\Http\Controllers\Api\FamilyLinkController;
use App\Http\Controllers\Api\MetricEventController;
use App\Http\Controllers\Api\PlanController;
use App\Http\Controllers\Api\ReferralController;
use App\Http\Controllers\Api\SafeProductsController;
use App\Http\Controllers\Api\ShoppingListController;
use App\Http\Middleware\EnsureIsAdmin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

/** PLANES (público: las apps muestran los precios de la web cuando no hay tienda) */
Route::get('/plans', [PlanController::class, 'index']);

/** AUTHENTICATION */



Route::post('/login', [AuthController::class, 'login']);
Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:10,60');
Route::get('/referrals/codes/{code}', [ReferralController::class, 'lookup'])->middleware('throttle:20,1');
Route::post('/logout', [AuthController::class, 'logout']);
Route::post('/forgot-password', [AuthController::class, 'forgot_password']);
Route::post('/reset-password', [AuthController::class, 'reset_password']);



/** PROFILES */
Route::get('/user-profiles', [ProfileController::class, 'get_auth_user_profiles'])->middleware('auth:sanctum');
Route::post('/profiles', [ProfileController::class, 'store'])->middleware('auth:sanctum');
Route::put('/profiles/{id}', [ProfileController::class, 'update'])->middleware('auth:sanctum');
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/groups', [\App\Http\Controllers\Api\GroupController::class, 'index']);
    Route::post('/groups', [\App\Http\Controllers\Api\GroupController::class, 'store'])->middleware('throttle:30,1');
    Route::put('/groups/active', [\App\Http\Controllers\Api\GroupController::class, 'active']);
    Route::put('/groups/{group}', [\App\Http\Controllers\Api\GroupController::class, 'update'])->whereNumber('group');
    Route::delete('/groups/{group}', [\App\Http\Controllers\Api\GroupController::class, 'destroy'])->whereNumber('group');
    Route::get('/household', [\App\Http\Controllers\Api\HouseholdPlanController::class, 'show']);
    Route::put('/household/seats', [\App\Http\Controllers\Api\HouseholdPlanController::class, 'seats']);
    Route::post('/household/at-store', [\App\Http\Controllers\Api\LookShareController::class, 'atStore'])->middleware('throttle:6,1');
    Route::post('/looks', [\App\Http\Controllers\Api\LookShareController::class, 'share'])->middleware('throttle:30,1');
    Route::post('/looks/{notification}/reaction', [\App\Http\Controllers\Api\LookShareController::class, 'react'])->whereNumber('notification')->middleware('throttle:30,1');
});
Route::put('/profiles/{id}/hidden', [ProfileController::class, 'hide'])->whereNumber('id')->middleware('auth:sanctum');
Route::delete('/profiles/{id}', [ProfileController::class, 'destroy'])->middleware('auth:sanctum');
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/profiles/{id}/avatar', [ProfileAvatarController::class, 'show'])->whereNumber('id');
    Route::post('/profiles/{id}/avatar', [ProfileAvatarController::class, 'store'])->whereNumber('id')->middleware('throttle:20,1');
    Route::delete('/profiles/{id}/avatar', [ProfileAvatarController::class, 'destroy'])->whereNumber('id');
    Route::get('/profiles/{id}/share', [ProfileSharingController::class, 'show'])->whereNumber('id');
    Route::post('/profiles/{id}/share', [ProfileSharingController::class, 'invite'])->whereNumber('id')->middleware('throttle:20,1');
    Route::delete('/profiles/{id}/share', [ProfileSharingController::class, 'revoke'])->whereNumber('id');
    Route::delete('/profiles/{id}/members/{userId}', [ProfileSharingController::class, 'removeMember'])->whereNumber(['id', 'userId']);
    Route::delete('/profiles/{id}/membership', [ProfileSharingController::class, 'leave'])->whereNumber('id');
    Route::post('/profiles/join', [ProfileSharingController::class, 'join'])->middleware('throttle:10,1');
});



/** ACCOUNT */
Route::middleware(['auth:sanctum'])
    ->prefix('account')
    ->group(function () {
        Route::get('/', [AccountController::class, 'show']);
        Route::put('/email', [AccountController::class, 'updateEmail'])->middleware('throttle:6,1');
        Route::put('/newsletter', [AccountController::class, 'updateNewsletter']);
    });

Route::post('/account/email/confirm', [AccountController::class, 'confirmEmail'])
    ->middleware('throttle:10,1');



/** INGREDIENTS */
Route::get('/ingredients', [IngredientController::class, 'all']);
Route::get('/intolerances', [IngredientController::class, 'intolerances']);
Route::get('/allergies', [IngredientController::class, 'allergies']);
Route::get('/special-diets', [IngredientController::class, 'special_diets']);



/** PRODUCTS */
Route::middleware(['auth:sanctum'])
    ->group(function () {
        Route::get('/products', [ProductController::class, 'all']);
        Route::get('/products/{id}/', [ProductController::class, 'find'])->whereNumber('id');
        Route::get('/products/barcode/{barcode}', [ProductController::class, 'find_by_barcode']);

        Route::get('/products/search', [ProductController::class, 'search']);
        Route::get('/products/nameandbrand/{name}/{brand}', [ProductController::class, 'find_by_name_and_brand']);
        Route::get('/products/matchedname/{name}', [ProductController::class, 'find_match_by_name']);
        Route::post('/products/recomended', [ProductController::class, 'getRecomendedProducts']);
        Route::get('/products/safe', [ProductController::class, 'getSafeProducts']);
        Route::post('/products/{id}/reports', [ProductReportController::class, 'store'])->whereNumber('id')->middleware('throttle:10,1');
        Route::post('/product-submissions', [ProductSubmissionController::class, 'store'])->middleware('throttle:10,60');
    });

/** ANMAT Y AVISOS (apps) */
Route::middleware(['auth:sanctum'])
    ->group(function () {
        Route::get('/anmat/gluten-free', [AnmatController::class, 'glutenFree'])->middleware('throttle:60,1');
        Route::get('/offline/catalog', [OfflineCatalogController::class, 'show'])->middleware('throttle:10,60');
        Route::post('/metrics/events', [MetricEventController::class, 'store'])->middleware('throttle:60,1');
        Route::get('/products/{id}/alternatives', [SafeProductsController::class, 'alternatives'])->whereNumber('id');
        Route::get('/categories/browse', [SafeProductsController::class, 'categories']);
        Route::get('/categories/{id}/safe-products', [SafeProductsController::class, 'inCategory'])->whereNumber('id');
        Route::get('/shopping-lists', [ShoppingListController::class, 'index']);
        Route::post('/shopping-lists', [ShoppingListController::class, 'create'])->middleware('throttle:30,1');
        Route::patch('/shopping-lists/{id}', [ShoppingListController::class, 'rename'])->whereNumber('id');
        Route::delete('/shopping-lists/{id}', [ShoppingListController::class, 'delete'])->whereNumber('id');
        Route::post('/shopping-lists/{id}/reset', [ShoppingListController::class, 'reset'])->whereNumber('id');
        Route::post('/shopping-lists/{id}/items', [ShoppingListController::class, 'store'])->whereNumber('id')->middleware('throttle:60,1');
        Route::delete('/shopping-lists/{id}/checked', [ShoppingListController::class, 'clearChecked'])->whereNumber('id');
        Route::delete('/shopping-lists/products/{productId}', [ShoppingListController::class, 'removeProduct'])->whereNumber('productId');
        Route::patch('/shopping-list-items/{id}', [ShoppingListController::class, 'update'])->whereNumber('id');
        Route::delete('/shopping-list-items/{id}', [ShoppingListController::class, 'destroy'])->whereNumber('id');
        Route::get('/referrals', [ReferralController::class, 'show']);
        Route::get('/brands/{id}/page', [BrandPageController::class, 'show'])->whereNumber('id');
        Route::get('/family/code', [FamilyLinkController::class, 'code']);
        Route::post('/family/link-requests', [FamilyLinkController::class, 'request'])->middleware('throttle:20,60');
        Route::get('/family/link-requests/sent', [FamilyLinkController::class, 'sent']);
        Route::post('/family/link-requests/{id}/resend', [FamilyLinkController::class, 'resend'])->whereNumber('id');
        Route::delete('/family/link-requests/{id}', [FamilyLinkController::class, 'cancel'])->whereNumber('id');
        Route::post('/family/link-requests/{id}/accept', [FamilyLinkController::class, 'accept'])->whereNumber('id');
        Route::post('/family/link-requests/{id}/reject', [FamilyLinkController::class, 'reject'])->whereNumber('id');
        Route::get('/family/invitations/{code}', [FamilyLinkController::class, 'invitation'])->middleware('throttle:30,1');
        Route::post('/family/invitations/{code}/accept', [FamilyLinkController::class, 'acceptInvitation'])->middleware('throttle:20,60');
        Route::get('/favorites', [FavoriteController::class, 'index']);
        Route::post('/favorites/{productId}', [FavoriteController::class, 'store'])->whereNumber('productId');
        Route::delete('/favorites/{productId}', [FavoriteController::class, 'destroy'])->whereNumber('productId');
        Route::get('/notifications', [NotificationController::class, 'index']);
        Route::get('/notifications/unread', [NotificationController::class, 'unread']);
        Route::post('/notifications/read-all', [NotificationController::class, 'readAll']);
        Route::post('/devices', [DeviceController::class, 'store'])->middleware('throttle:30,60');
        Route::delete('/devices', [DeviceController::class, 'destroy']);
        Route::post('/notifications/{id}/dismiss', [NotificationController::class, 'dismiss'])->whereNumber('id');
    });



/** ESCANNER */
Route::middleware(['auth:sanctum'])
    ->group(function () {
        Route::post('/scanner/process', [ScannerController::class, 'process']);
        Route::get('/scanner/can-suggest', [ScannerController::class, 'canSuggest']);
        Route::post('/scanner/suggest', [ScannerController::class, 'suggest']);
        Route::get('/scanner/pending-barcode', [ScannerController::class, 'getPendingBarcode']);
        Route::delete('/scanner/clear-pending-barcode', [ScannerController::class, 'clearPendingBarcode']);
    });

/** HISTORY */
Route::middleware(['auth:sanctum'])
    ->group(function () {
        Route::get('/history', [HistoryController::class, 'index']);
        Route::post('/history', [HistoryController::class, 'store']);
        Route::get('/history/latest', [HistoryController::class, 'getLatestScans']);
        Route::get('/history/count', [HistoryController::class, 'countScans']);
        Route::get('/history/name/{name}', [HistoryController::class, 'searchByName']);
    });


/** SUBSCRIPTION */
Route::middleware(['auth:sanctum'])
    ->group(function () {
        Route::get('/subscription', [SubscriptionController::class, 'getSubscription']);
        Route::get('/givePremium', [SubscriptionController::class, 'givePremium']);
        Route::get('/giveFree', [SubscriptionController::class, 'giveFree']);
        // App Android: la compra de Google Play se verifica con Google antes de activar premium.
        Route::post('/subscription/google-play', [GooglePlaySubscriptionController::class, 'store'])->middleware('throttle:10,1');

    });


/** FILTERS */
Route::middleware(['auth:sanctum'])
    ->group(function () {
        Route::get('/brands', [ApiBrandController::class, 'getBrands']);
        Route::get('/brands/{name}', [ApiBrandController::class, 'getBrandsByName']);
        Route::get('/origins', [ProductController::class, 'getOrigins']);
        Route::get('/categories', [ApiCategoryController::class, 'getCategories']);
    });

/** SUBSCRIPTION (LANDING PAGE) */
Route::post('/subscribe-email', [NewsletterSubscriberController::class, 'subscribe']);



/** PRODUCTOS OPHI POR EAN/BARCODE */
Route::middleware(['auth:sanctum'])
    ->group(function () {
        Route::get('/catalog/{ean}', [CatalogController::class, 'findByEan'])
            ->where('ean', '[0-9]+');
    });



/** ADMIN - OCR de ingredientes sobre productos Ophi */
Route::middleware(['auth:sanctum', EnsureIsAdmin::class])
    ->prefix('admin')
    ->group(function () {
        Route::get('/catalog/{ean}', [AdminCatalogController::class, 'lookup'])
            ->where('ean', '[0-9]+');
        Route::post('/catalog/{ean}', [AdminCatalogController::class, 'create'])
            ->where('ean', '[0-9]+');
        Route::get('/catalog/{ean}/similar', [AdminCatalogController::class, 'similar'])
            ->where('ean', '[0-9]+');
        Route::post('/catalog/{ean}/extract-ingredients', [AdminCatalogController::class, 'extractIngredients'])
            ->where('ean', '[0-9]+');
        Route::put('/catalog/{ean}/ingredients', [AdminCatalogController::class, 'saveIngredients'])
            ->where('ean', '[0-9]+');
    });
