<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

/**
 * Registers the API's route-model bindings. Kept out of the route files on purpose:
 * cached routes (`php artisan optimize`) skip the route files, but providers always boot.
 */
class RouteBindingServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        require base_path('routes/api/v1/bindings.php');
    }
}
