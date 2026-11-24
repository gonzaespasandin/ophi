<?php

namespace App\Providers;

use App\Models\User;
use App\Services\GooglePlay\GooglePlayClient;
use App\Services\GooglePlay\HttpGooglePlayClient;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\URL;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(GooglePlayClient::class, fn () => new HttpGooglePlayClient(
            config('services.google_play.package_name'),
            config('services.google_play.service_account'),
        ));
        $this->app->singleton(\App\Services\Push\PushService::class, fn () => new \App\Services\Push\PushService(
            config('services.fcm.credentials'),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot()
    {
        Paginator::useBootstrapFive();

        ResetPassword::createUrlUsing(function (User $user, string $token) {
            return config('app.spa_url') . '/reset-password/' . $token . '/' . $user->email;
        });

        /*Forzar HTTPS en producción
        if ($this->app->environment('production')) {
            URL::forceScheme('https');
        }
        */
    }
}