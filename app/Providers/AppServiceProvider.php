<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Un navigateur interroge la salle environ chaque seconde pendant la mise en relation,
        // toutes les deux secondes ensuite : 240 par minute et par participant suffisent largement.
        RateLimiter::for('meet-sync', fn (Request $request) => Limit::perMinute(240)
            ->by((string) ($request->header('X-Participant') ?: $request->ip())));

        // Sondage, fichiers, sous-titres : gestes ponctuels, compté à part des échanges réguliers.
        RateLimiter::for('meet-actions', fn (Request $request) => Limit::perMinute(60)
            ->by((string) ($request->header('X-Participant') ?: $request->ip())));
    }
}
