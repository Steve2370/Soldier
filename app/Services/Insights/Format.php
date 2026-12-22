<?php

namespace App\Services\Insights;

use Carbon\CarbonImmutable;

/** Nombres et dates à la française, sans l'extension intl (absente du serveur). */
final class Format
{
    private const string NBSP = "\u{00A0}";

    public static function number(int|float|null $n, int $decimals = 0): string
    {
        return $n === null ? '–' : number_format($n, $decimals, ',', self::NBSP);
    }

    public static function percent(?float $ratio, int $decimals = 0): string
    {
        return $ratio === null ? '–' : self::number($ratio * 100, $decimals).self::NBSP.'%';
    }

    public static function money(?int $cents, ?string $currency = null): string
    {
        $currency = strtoupper($currency ?? (string) config('insights.family_currency'));

        return $cents === null ? '–' : self::number($cents / 100, 2).self::NBSP.($currency === 'CAD' ? '$' : $currency);
    }

    public static function duration(?int $seconds): string
    {
        return match (true) {
            $seconds === null => '–',
            $seconds < 60 => $seconds.self::NBSP.'s',
            $seconds < 3600 => intdiv($seconds, 60).self::NBSP.'min '.($seconds % 60).self::NBSP.'s',
            default => intdiv($seconds, 3600).self::NBSP.'h '.(intdiv($seconds, 60) % 60).self::NBSP.'min',
        };
    }

    /** Date de la base (UTC) à l'heure de l'administration. */
    public static function date(mixed $utc, string $format = 'D MMM YYYY, HH:mm'): string
    {
        return $utc ? self::local($utc)->locale('fr')->isoFormat($format) : '–';
    }

    public static function ago(mixed $utc): string
    {
        return $utc ? self::local($utc)->locale('fr')->diffForHumans() : 'Jamais vu';
    }

    /**
     * Variation avec la période précédente.
     *
     * @return array{text: string, direction: int}|null null si la comparaison n'a pas de sens
     */
    public static function change(int|float|null $now, int|float|null $before, bool $points = false): ?array
    {
        if ($now === null || $before === null) {
            return null;
        }
        $direction = $now <=> $before;
        $sign = $direction > 0 ? '+' : ($direction < 0 ? '−' : '');

        return ['direction' => $direction, 'text' => match (true) {
            $direction === 0 => 'stable',
            $points => $sign.self::number(abs($now - $before) * 100, 1).self::NBSP.'pt',
            $before == 0 => 'nouveau',
            default => $sign.self::number(abs($now - $before) / $before * 100, abs($now - $before) / $before < .1 ? 1 : 0).self::NBSP.'%',
        }];
    }

    private static function local(mixed $utc): CarbonImmutable
    {
        return CarbonImmutable::parse($utc, 'UTC')->tz(Sql::timezone());
    }
}
