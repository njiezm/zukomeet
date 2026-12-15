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

        // Envois de fichiers : 20 par minute et par participant, 60 par adresse IP (plusieurs onglets).
        RateLimiter::for('meet-files', fn (Request $request) => [
            Limit::perMinute(20)->by('p:'.($request->header('X-Participant') ?: $request->ip())),
            Limit::perMinute(60)->by('ip:'.$request->ip()),
        ]);

        // Note de fin de réunion : quelques essais par participant, 30 par adresse IP.
        RateLimiter::for('meet-feedback', fn (Request $request) => [
            Limit::perMinute(10)->by('p:'.($request->header('X-Participant') ?: $request->ip())),
            Limit::perMinute(30)->by('ip:'.$request->ip()),
        ]);

        // Liens proposés par ZUKO pendant une réunion : 20 par minute et par salle.
        RateLimiter::for('zuko-actions', fn (Request $request) => Limit::perMinute(20)
            ->by('ref:'.$request->route('ref')));
    }
}
