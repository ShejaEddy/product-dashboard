<?php

namespace App\Providers;

use App\Services\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->app->scoped('product-desk.reporter-names', fn () => Workspace::reporterNames());
        Date::use(CarbonImmutable::class);
    }
}
