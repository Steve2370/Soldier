<?php

namespace App\Services\Logs;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Accès refusés (403) et limites atteintes (429) : les traces d'une attaque en cours. */
final class RefusedRequestLog
{
    /** Au-delà, une attaque remplirait la base au lieu de laisser une trace. */
    private const int MAX_PER_MINUTE = 10;

    public static function record(HttpException $exception, Request $request): void
    {
        $action = match ($exception->getStatusCode()) {
            403 => 'acces_refuse',
            429 => 'limite_atteinte',
            default => null,
        };
        // Le nom de la route, jamais l'adresse complète : elle peut contenir un jeton d'invitation.
        if ($action !== null) {
            RateLimiter::attempt('journal-refus:'.$request->ip(), self::MAX_PER_MINUTE, fn () => ActivityLogService::log(
                $action, $request->method().' '.($request->route()?->getName() ?? $request->route()?->uri() ?? 'route inconnue'),
            ));
        }
    }
}
