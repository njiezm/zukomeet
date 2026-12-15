<?php

/*
| ZUKO Meet : visio et appels audio de meet.zuko.fr, en direct entre navigateurs (WebRTC).
| Le serveur ne voit passer ni l'image ni le son : il met les participants en relation
| (signalisation par requêtes courtes, sans WebSocket, pour l'hébergement mutualisé).
*/

return [
    // Personnes au plus dans une salle : chaque participant envoie son image à chacun des autres (maillage).
    'max_participants' => (int) env('ZUKOMEET_MAX_PARTICIPANTS', 6),

    // Un participant qui ne s'est pas manifesté depuis ce délai a quitté la salle (onglet fermé, réseau coupé).
    'presence_seconds' => (int) env('ZUKOMEET_PRESENCE_SECONDS', 15),

    // Messages de mise en relation gardés au plus ce délai (chacun lit à partir du dernier vu).
    'signal_ttl_seconds' => 300,

    // Une salle sans personne depuis ce délai peut être nettoyée (zukomeet:nettoyer).
    'room_idle_days' => (int) env('ZUKOMEET_ROOM_IDLE_DAYS', 30),

    // Serveurs qui aident deux navigateurs à se trouver (STUN) et relais pour les réseaux qui bloquent (TURN).
    // TURN facultatif : Metered (ZUKOMEET_TURN_METERED_*), sinon ZUKOMEET_TURN_URLS (séparées par des virgules),
    // ZUKOMEET_TURN_USERNAME, ZUKOMEET_TURN_CREDENTIAL ; sans relais, STUN seul. Voir App\Services\IceServers.
    'ice' => [
        'stun' => array_values(array_filter(array_map('trim', explode(',', (string) env('ZUKOMEET_STUN_URLS', 'stun:stun.l.google.com:19302,stun:stun1.l.google.com:19302'))))),
        'turn' => array_values(array_filter(array_map('trim', explode(',', (string) env('ZUKOMEET_TURN_URLS', ''))))),
        'turn_username' => env('ZUKOMEET_TURN_USERNAME'),
        'turn_credential' => env('ZUKOMEET_TURN_CREDENTIAL'),
        // Relais Metered (Open Relay, offre gratuite) : prioritaire sur les réglages ci-dessus quand il répond.
        // Domaine de l'application (« monapp.metered.live ») et clé d'API de l'identifiant TURN (tableau de bord Metered).
        'metered_domain' => env('ZUKOMEET_TURN_METERED_DOMAIN'),
        'metered_api_key' => env('ZUKOMEET_TURN_METERED_API_KEY'),
        // Serveurs reçus de Metered gardés ce nombre d'heures (un appel à Metered au plus par période).
        'metered_cache_hours' => (int) env('ZUKOMEET_TURN_METERED_CACHE_HOURS', 4),
    ],

    // Fichiers envoyés pendant la réunion (disque « meet-files », storage/app/private/meet-files) : réservés
    // aux participants entrés, effacés à la fin de la réunion et au plus tard après keep_hours (zukomeet:fichiers).
    // Hébergement mutualisé : volume total plafonné, et refus si le disque a moins de min_free_mb libres.
    'files' => [
        'enabled' => (bool) env('ZUKOMEET_FILES_ENABLED', true),
        'max_mb' => (int) env('ZUKOMEET_FILES_MAX_MB', 20),
        'room_max_mb' => (int) env('ZUKOMEET_FILES_ROOM_MAX_MB', 100),
        'total_max_mb' => (int) env('ZUKOMEET_FILES_TOTAL_MAX_MB', 1024),
        'keep_hours' => (int) env('ZUKOMEET_FILES_KEEP_HOURS', 24),
        'min_free_mb' => (int) env('ZUKOMEET_FILES_MIN_FREE_MB', 500),
    ],

    // Version affichée par la santé (/api/v1/health) ; vide : commit git court.
    'version' => env('ZUKOMEET_VERSION'),

    // Liaison avec ZUKO : jeton de l'API interne (ZUKO crée les salles des rendez-vous « Visio »)
    // et clé des liens signés de connexion unique, différente d'APP_KEY.
    'zuko' => [
        'url' => rtrim((string) env('ZUKO_URL', 'https://zuko.fr'), '/'),
        'api_token' => env('ZUKOMEET_API_TOKEN'),
        'shared_key' => env('ZUKOMEET_SHARED_KEY'),
    ],

    // Sauvegarde quotidienne de la base (zukomeet:sauvegarder) : pg_dump → gzip → chiffré avec APP_KEY.
    // Relecture : zukomeet:restaurer. Garder une copie d'APP_KEY hors du serveur : sans elle, rien ne se relit.
    'backup' => [
        // Dossier hors du web. Production conseillée : /home/<compte>/backups/zukomeet (« ~/ » accepté).
        'path' => env('ZUKOMEET_BACKUP_PATH') ?: storage_path('app/backups'),
        'name' => 'zukomeet',
        'time' => env('ZUKOMEET_BACKUP_TIME', '03:15'),
        'timezone' => env('ZUKOMEET_BACKUP_TIMEZONE', 'Europe/Paris'),
        'keep_days' => (int) env('ZUKOMEET_BACKUP_KEEP_DAYS', 14),
        // Connexion à sauvegarder (vide : celle par défaut).
        'connection' => env('ZUKOMEET_BACKUP_DB_CONNECTION'),
        // Chemin de pg_dump si besoin (o2switch : /usr/bin/pg_dump) et durée maximale, en secondes.
        'pg_dump' => env('ZUKOMEET_BACKUP_PG_DUMP', 'pg_dump'),
        'timeout' => (int) env('ZUKOMEET_BACKUP_TIMEOUT', 900),
        'min_dump_bytes' => 1024,
    ],
];
