<?php

use App\Http\Controllers\Api\SubscriptionController;
use App\Http\Controllers\Web\AdminController;
use App\Http\Controllers\Web\AuthController;
use App\Http\Controllers\Web\BrandController;
use App\Http\Controllers\Web\CategoryController;
use App\Http\Controllers\Web\IngredientController;
use App\Http\Controllers\Web\PremiumController;
use App\Http\Controllers\Web\ProductController;
use App\Http\Controllers\Web\BrandProgramController;
use App\Http\Controllers\Web\MetricsController;
use App\Http\Controllers\Web\ReportController;
use App\Http\Controllers\Web\SubmissionController;
use App\Http\Controllers\Web\UserController;
use App\Http\Middleware\EnsureIsAdmin;
use Illuminate\Support\Facades\Route;


/** AUTHENTICATION */
Route::view('/login/', 'login')
    ->name('login.show');
Route::post('/login/', [AuthController::class, 'login'])
    ->name('login.post');
Route::post('/logout/', [AuthController::class, 'logout'])
    ->name('logout.post');


/** DASHBOARD */
Route::prefix('/')
    ->middleware(['auth', EnsureIsAdmin::class])
    ->group(function() {
         Route::get('/', [AdminController::class, 'index'])
            ->name('admin.index');

        Route::get('/stats/users-per-month', [AdminController::class, 'usersPerMonth'])
            ->name('admin.stats.users');


        /** PRODUCTS */
        Route::get('/products', [ProductController::class, 'index'])
            ->name('admin.products');
        Route::get('/products/create', [ProductController::class, 'create'])
            ->name('admin.products.create');
        Route::post('/products/create', [ProductController::class, 'store'])
            ->name('admin.products.store');
        Route::get('/products/{id}/edit', [ProductController::class, 'edit'])
            ->name('admin.products.edit');
        Route::patch('/products/{id}/edit', [ProductController::class, 'update'])
            ->name('admin.products.update');
        Route::delete('/products/', [ProductController::class, 'destroy'])
            ->name('admin.products.destroy');


        /** BRANDS */
        Route::get('/brands', [BrandController::class, 'index'])
            ->name('admin.brands');
        Route::post('/brands', [BrandController::class, 'store'])
            ->name('admin.brands.store');
        Route::put('/brands/', [BrandController::class, 'update'])
            ->name('admin.brands.update');
        Route::delete('/brands/', [BrandController::class, 'destroy'])
            ->name('admin.brands.destroy');


        /** CATEGORIES */
        Route::get('/categories', [CategoryController::class, 'index'])
            ->name('admin.categories');
        Route::post('/categories', [CategoryController::class, 'store'])
            ->name('admin.categories.store');
        Route::put('/categories/', [CategoryController::class, 'update'])
            ->name('admin.categories.update');
        Route::delete('/categories/', [CategoryController::class, 'destroy'])
            ->name('admin.categories.destroy');


        /** INGREDIENTS */
        Route::get('/ingredients', [IngredientController::class, 'index'])
            ->name('admin.ingredients');
        Route::get('/ingredients/create', [IngredientController::class, 'create'])
            ->name('admin.ingredients.create');
        Route::post('/ingredients/create', [IngredientController::class, 'store'])
            ->name('admin.ingredients.store');
        Route::get('/ingredients/{id}/edit', [IngredientController::class, 'edit'])
            ->name('admin.ingredients.edit');
        Route::patch('/ingredients/{id}/edit', [IngredientController::class, 'update'])
            ->name('admin.ingredients.update');
        Route::delete('/ingredients/', [IngredientController::class, 'destroy'])
            ->name('admin.ingredients.destroy');
        Route::post('/ingredients/create-ajax', [IngredientController::class, 'storeAjax'])
            ->name('admin.ingredients.store-ajax');


        /** PREMIUM */
        Route::get('/premium', [PremiumController::class, 'index'])
            ->name('admin.premium.index');
        Route::get('/premium/{user}/cancel', [PremiumController::class, 'cancel'])
            ->name('admin.premium.cancel');
        Route::get('/premium/upgrade', [PremiumController::class, 'give'])
            ->name('admin.premium.give');
        Route::post('/premium/upgrade', [PremiumController::class, 'upgrade'])
            ->name('admin.premium.upgrade');




        /** CARGAS DE USUARIOS Y REPORTES (apps) */
        Route::get('/submissions', [SubmissionController::class, 'index'])
            ->name('admin.submissions');
        Route::get('/submissions/{id}', [SubmissionController::class, 'show'])
            ->whereNumber('id')->name('admin.submissions.show');
        Route::get('/submissions/{id}/photo/{kind}', [SubmissionController::class, 'photo'])
            ->whereNumber('id')->whereIn('kind', ['ingredientes', 'frente'])->name('admin.submissions.photo');
        Route::post('/submissions/{id}/approve', [SubmissionController::class, 'approve'])
            ->whereNumber('id')->name('admin.submissions.approve');
        Route::post('/submissions/{id}/reject', [SubmissionController::class, 'reject'])
            ->whereNumber('id')->name('admin.submissions.reject');
        Route::get('/reports', [ReportController::class, 'index'])
            ->name('admin.reports');
        Route::post('/reports/{id}/resolve', [ReportController::class, 'resolve'])
            ->whereNumber('id')->name('admin.reports.resolve');

        /** MARCAS VERIFICADAS (apps) */
        Route::get('/brand-program', [BrandProgramController::class, 'index'])
            ->name('admin.brand-program');
        Route::get('/brand-program/{id}', [BrandProgramController::class, 'show'])
            ->whereNumber('id')->name('admin.brand-program.show');
        Route::post('/brand-program/{id}', [BrandProgramController::class, 'update'])
            ->whereNumber('id')->name('admin.brand-program.update');

        /** MÉTRICAS DE PREMIUM (apps) */
        Route::get('/metrics', [MetricsController::class, 'index'])
            ->name('admin.metrics');

        /** USERS */
        Route::get('/users', [UserController::class, 'index'])
            ->name('admin.users');
        Route::get('/users/{id}', [UserController::class, 'show'])
            ->name('admin.users.show');
        Route::get('/users/{id}/editar', [UserController::class, 'edit'])
            ->name('admin.users.edit');
        Route::post('/users/{id}/editar', [UserController::class, 'update'])
            ->name('admin.users.update');
    });

// Invitación de referidos: la app la abre en el registro con el código; si no está instalada, la
// tienda le pasa el código a la app al instalarla (Install Referrer).
Route::get('/invitar/{code}', function (string $code) {
    $referrals = app(\App\Services\ReferralService::class);
    $referrer = $referrals->referrerFor($code);
    $available = $referrer && $referrals->remaining($referrer) > 0;
    $normalized = $available ? $referrer->referral_code : null;

    return view('referral-invite', [
        'name' => $referrer?->name,
        'code' => $normalized ? \App\Services\ReferralService::display($normalized) : null,
        'available' => $available,
        'days' => \App\Services\ReferralService::REWARD_DAYS,
        'storeUrl' => 'https://play.google.com/store/apps/details?id='.config('services.google_play.package_name')
            .($normalized ? '&referrer='.rawurlencode('ophi_ref='.$normalized) : ''),
    ]);
})->where('code', '[A-Za-z0-9\-]{16,24}')->middleware('throttle:60,1');

// Invitación a la familia: la app la abre si está instalada; si no, esta página explica cómo seguir.
Route::get('/vincular/{code}', function (string $code) {
    $inviter = app(\App\Services\LinkCodeService::class)->userFor($code);

    return view('family-invite', [
        'name' => $inviter?->name,
        'code' => $inviter ? \App\Services\LinkCodeService::display($inviter->link_code) : strtoupper($code),
        'package' => config('services.google_play.package_name'),
    ]);
})->where('code', '[A-Za-z0-9 \-]{6,14}')->middleware('throttle:60,1');
