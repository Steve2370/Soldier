<?php

namespace App\Services\Insights;

use Carbon\CarbonImmutable;
use DateTimeZone;

/**
 * Expressions SQL de SQLite pour regrouper par heure, jour ou mois. Les dates sont en
 * UTC dans la base ; SQLite ne connaît pas les fuseaux, donc le décalage (heure d'été ou
 * d'hiver) est choisi ligne par ligne selon la date.
 */
final class Sql
{
    public static function timezone(): string
    {
        $tz = (string) config('insights.timezone');

        return in_array($tz, timezone_identifiers_list(), true) ? $tz : 'America/Toronto';
    }

    /** La colonne (UTC) ramenée à l'heure locale de l'administration. $column est une constante du code. */
    public static function local(string $column): string
    {
        $transitions = (new DateTimeZone(self::timezone()))
            ->getTransitions(now()->subMonths(30)->getTimestamp(), now()->addDays(2)->getTimestamp()) ?: [];
        $first = (int) (array_shift($transitions)['offset'] ?? 0);
        if ($transitions === []) {
            return "datetime({$column}, '{$first} seconds')";
        }

        $cases = '';
        foreach (array_reverse($transitions) as $t) {
            $cases .= " WHEN {$column} >= '".CarbonImmutable::createFromTimestampUTC($t['ts'])->format('Y-m-d H:i:s')."' THEN '{$t['offset']} seconds'";
        }

        return "datetime({$column}, CASE{$cases} ELSE '{$first} seconds' END)";
    }

    /** Début de l'heure, du jour ou du mois, au format « AAAA-MM-JJ HH ». */
    public static function bucket(string $column, string $unit): string
    {
        $format = match ($unit) {
            'hour' => '%Y-%m-%d %H',
            'month' => '%Y-%m-01 00',
            default => '%Y-%m-%d 00',
        };

        return "strftime('{$format}', ".self::local($column).')';
    }

    /** Jour de la semaine local, 0 = lundi … 6 = dimanche. */
    public static function weekday(string $column): string
    {
        return "((CAST(strftime('%w', ".self::local($column).') AS INTEGER) + 6) % 7)';
    }

    /** Heure locale, 0 à 23. */
    public static function hour(string $column): string
    {
        return "CAST(strftime('%H', ".self::local($column).') AS INTEGER)';
    }

    /** Secondes écoulées entre deux horodatages. */
    public static function seconds(string $from, string $to): string
    {
        return "((julianday({$to}) - julianday({$from})) * 86400)";
    }

    /** Liste de constantes du code pour « IN (…) ». @param list<string> $values */
    public static function in(array $values): string
    {
        return "('".implode("', '", $values)."')";
    }
}
