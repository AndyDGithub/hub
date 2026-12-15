<?php

// Réglages propres au hub. Seul endroit où ces variables d'environnement sont lues :
// ailleurs, toujours passer par config('hub.…') (env() renvoie null une fois la config mise en cache).

return [

    'jwt' => [
        // Secret de signature HS256. Par défaut APP_KEY, mais un secret dédié permet de le
        // changer (et d'invalider tous les tokens) sans toucher au chiffrement de Laravel.
        'secret' => env('JWT_SECRET', env('APP_KEY')),
        'ttl_minutes' => (int) env('JWT_TTL', 60),
        'refresh_ttl_minutes' => (int) env('JWT_REFRESH_TTL', 10080),
    ],

    'passwords' => [
        // Secret ajouté à chaque mot de passe avant hachage (HMAC). Stocké hors de la base :
        // une fuite de la base seule ne suffit pas pour attaquer les hashs.
        // Le changer invalide tous les mots de passe existants.
        'pepper' => env('PASSWORD_PEPPER'),

        // Durée de validité d'un mot de passe temporaire remis à une personne invitée.
        'temporary_ttl_hours' => (int) env('TEMP_PASSWORD_TTL_HOURS', 72),
    ],

    // Rôle => rôles qu'il a le droit d'attribuer en créant un compte.
    // Un maintainer ne peut pas créer d'admin ni de maintainer (sinon il pourrait étendre ses propres droits).
    'assignable_roles' => [
        'admin' => ['admin', 'maintainer', 'premium', 'user', 'reader', 'agent', 'public-agent'],
        // Créer un maintainer ou un admin = donner des droits de gestion : réservé à l'admin.
        'maintainer' => ['premium', 'user', 'reader'],
    ],

    'knowledge' => [
        // Fichiers jamais importés (noms exacts) : exports bruts qui parlent de tout et polluent la recherche.
        'import_exclude' => ['claude-config.md', 'claude-config-summary.md'],

        // Sources relues à la main dont les « secrets » détectés sont des exemples publiés dans le support
        // (clé AWS de démo, code vulnérable OWASP, identifiants de VM de TP). Ne jamais y ajouter
        // des notes personnelles : un mot de passe réel doit être retiré du fichier, pas autorisé ici.
        'secret_scan_allow' => [
            'hesso/CloudSys/docs/12 Cloud security 2.pdf',
            'hesso/CyberSec/docs/OWASP_Code_Review_Guide_v2.pdf',
            'hesso/CyberSec/docs/Report_Ruag-Espionage-Case.pdf',
            'hesso/TSM-AdvComArc/docs/Lesson 3_2026 Mobile cells WIFI security final-2.pdf',
            'hesso/TSM-AdvComArc/docs/Software_Defined_Networks_with_OpenFlow_Book.pdf',
            'hesso/TSM-SoftwEng/docs/Demeyer - Object-Oriented Reengineering Patterns.pdf',
            'hesso/TSM-SoftwEng/docs/Orchestration__2025_2026_v2.pdf',
        ],
    ],

];
