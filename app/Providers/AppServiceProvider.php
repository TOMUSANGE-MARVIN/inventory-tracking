<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\Setting;
use App\Observers\SettingsObserver;
use App\Services\ExistingSystem\ExistingSystemClient;
use App\Services\ExistingSystem\FakeExistingSystemClient;
use App\Services\ExistingSystem\HttpExistingSystemClient;
use App\Support\Activity;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Override;

class AppServiceProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {
        // The existing system's API: the real one, or sample data shaped like it.
        $this->app->singleton(ExistingSystemClient::class, fn () => config('existing_system.driver') === 'http'
            ? new HttpExistingSystemClient(config('existing_system'))
            : new FakeExistingSystemClient);
    }

    public function boot(): void
    {
        if (config('app.force_https_scheme') || app()->environment('production')) {
            URL::forceScheme('https');
        }

        Setting::observe(SettingsObserver::class);

        // The activity log: signing in and out.
        Event::listen(Login::class, fn ($e) => Activity::record('auth.login', __('Signed in'), $e->user, userId: (string) $e->user->getAuthIdentifier()));
        Event::listen(Logout::class, fn ($e) => $e->user && Activity::record('auth.logout', __('Signed out'), $e->user, userId: (string) $e->user->getAuthIdentifier()));
    }
}
