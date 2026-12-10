<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Scribe (require-dev) also registers GET /docs and renders scribe.index,
        // which this app never generates. Swagger at /docs is the docs page.
        // Set before Scribe boots so its config merge keeps add_routes off.
        config(['scribe.laravel.add_routes' => false]);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Model::preventLazyLoading(! $this->app->isProduction());
        Model::preventSilentlyDiscardingAttributes(! $this->app->isProduction());

        JsonApiResource::maxRelationshipDepth(3);

        Password::defaults(fn (): Password => Password::min(8)->letters()->numbers());

        ResetPassword::createUrlUsing(fn (object $user, string $token): string => rtrim(config($user instanceof User && ! $user->isPlatformUser() ? 'kalemon.portal_frontend_url' : 'kalemon.frontend_url'), '/')
            .'/reset-password?token='.$token.'&email='.urlencode($user->email));

        RateLimiter::for('api', fn (Request $request): Limit => Limit::perMinute((int) config('kalemon.api_rate_limit_per_minute'))
            ->by($request->user()?->getKey() ?: $request->ip()));

        RateLimiter::for('auth', fn (Request $request): Limit => Limit::perMinute(5)
            ->by(mb_strtolower((string) $request->input('email')).'|'.$request->ip()));

        // Report files are built while the request waits: keep them few per person.
        RateLimiter::for('exports', fn (Request $request): Limit => Limit::perMinute(10)
            ->by($request->user()?->getKey() ?: $request->ip()));
    }
}
