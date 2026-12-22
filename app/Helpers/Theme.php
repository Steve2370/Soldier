<?php

namespace App\Helpers;

/**
 * Thème du site, choisi dans le navigateur (resources/js/ui/theme.ts) et gardé dans un cookie
 * en clair. Lu directement : les pages d'erreur s'affichent sans session ni middleware.
 */
final class Theme
{
    public static function isLight(): bool
    {
        return request()->cookie('soldier-theme') === 'clair';
    }

    public static function name(): string
    {
        return self::isLight() ? 'clair' : 'sombre';
    }

    /** Couleur de la barre du navigateur : le fond (--bg-base) de chaque thème. */
    public static function background(): string
    {
        return self::isLight() ? '#f3f7fa' : '#02050a';
    }
}
