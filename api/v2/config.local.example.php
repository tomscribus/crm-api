<?php
/**
 * api - configuration locale (NON committée).
 *
 * Copier en `config.local.php` et remplir les valeurs réelles.
 * Bootstrap charge `config.local.php` si présent et rend le tableau
 * accessible via `Config::get('CLE')`.
 */

return [
    // Token d'admin de id.groupeverlaine.com - permet à l'API d'appeler
    // l'API admin de l'IdP en service-to-service (lecture des rôles).
    // = `ADMIN_BOOTSTRAP_TOKEN` côté id.groupeverlaine.com.
    'IDP_ADMIN_TOKEN' => '',

    // Rôles IdP qui reçoivent automatiquement TOUTES les caps (bypass matrice).
    // Sert d'amorçage : tant qu'aucun rôle n'a `settings.manage` configuré,
    // un super-admin peut quand même accéder à l'admin et configurer la matrice.
    // Accepte tableau OU CSV : ['super_admin', 'admin'] ou 'super_admin,admin'.
    'ADMIN_BOOTSTRAP_ROLES' => ['super_admin'],

    // POST /leads/inject : forward vers l'endpoint legacy
    // d'injection. À supprimer en phase 2 (l'API gérera elle-même
    // l'insertion en `iso_injections_track`).
    'CRM_INJECTION_URL'        => 'https://crm.groupeverlaine.net/inject-lead-site.php',
    'CRM_INJECTION_KEY'        => '',
    'CRM_INJECTION_SOURCEPAGE' => 'inject-lead-provider',

    // GET /reporting/bootstrap renvoie cette URL (utile pour des liens
    // de retour vers le CRM côté consommateur).
    'CRM_BACKOFFICE_URL' => 'https://crm.groupeverlaine.net',
];
