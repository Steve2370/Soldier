<?php

return [
    // Schéma unique du contenu des éléments, partagé avec le navigateur
    // (resources/js/vault/payload.ts) : c'est désormais lui qui construit et
    // chiffre ce contenu. Les noms de champs restent stables pour que les
    // contenus déjà chiffrés restent lisibles.
    'payloads' => json_decode(
        file_get_contents(resource_path('js/vault/payload-schemas.json')),
        true,
        512,
        JSON_THROW_ON_ERROR,
    ),
];
