<?php

/** Tableau de bord d'administration (app/Services/Insights). */
return [

    // Les dates sont enregistrées en UTC ; l'administration les lit à cette heure.
    'timezone' => env('ADMIN_TIMEZONE', 'America/Toronto'),

    // Base « IP to Country Lite » de DB-IP, installée par soldier:mettre-a-jour-pays.
    'geoip_path' => env('GEOIP_PATH'),

    // Prix mensuel du forfait Famille affiché sur /pricing, pour le revenu récurrent estimé.
    'family_price_cents' => (int) env('FAMILY_PRICE_CENTS', 399),
    'family_currency' => env('FAMILY_CURRENCY', 'cad'),

];
