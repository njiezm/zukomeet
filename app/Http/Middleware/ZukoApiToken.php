<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Jeton de l'API interne, partagé avec ZUKO (ZUKOMEET_API_TOKEN, 32 caractères au moins). */
class ZukoApiToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('zukomeet.zuko.api_token');
        $given = (string) $request->bearerToken();

        if (strlen($expected) < 32 || ! hash_equals($expected, $given)) {
            return response()->json(['message' => 'Jeton absent ou invalide.'], 401);
        }

        return $next($request);
    }
}
