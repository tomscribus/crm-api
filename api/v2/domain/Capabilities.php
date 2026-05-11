<?php
/**
 * Capabilities génériques exposées au domaine et à la SPA.
 *
 * → C'est cette liste que les `controllers/` et la SPA utilisent.
 * → La traduction depuis le modèle de rôles legacy (CrmUser::is*, id_profil,
 *   id_vendor, etc.) est faite UNIQUEMENT dans `legacy/LegacyRoles.php`.
 * → Cette liste est stable : c'est le contrat consommé par la SPA et qui
 *   sera porté tel quel en TypeScript.
 *
 * Convention de nommage : `<entity>.<verb>[.<scope>]`
 *   ex.  projects.list.team / projects.bulk.delete / settings.manage
 */

final class Caps
{
    /** Listing & lecture. */
    public const PROJECTS_LIST_ALL    = 'projects.list.all';     // voit tous les projets
    public const PROJECTS_LIST_TEAM   = 'projects.list.team';    // voit les projets de son équipe
    public const PROJECTS_LIST_OWN    = 'projects.list.own';     // voit uniquement les siens
    public const PROJECTS_EXPORT      = 'projects.export';       // export CSV/XLSX

    /** Édition individuelle. */
    public const PROJECTS_EDIT        = 'projects.edit';         // PATCH status, recall, note...
    public const PROJECTS_CREATE      = 'projects.create';       // nouveau prospect

    /** Bulk. */
    public const PROJECTS_BULK_STATUS  = 'projects.bulk.status';   // statuts com / conf / métier
    public const PROJECTS_BULK_ASSIGN  = 'projects.bulk.assign';   // assigner com/assist/dpm
    public const PROJECTS_BULK_CAMPAIN = 'projects.bulk.campain';
    public const PROJECTS_BULK_VENDOR  = 'projects.bulk.vendor';
    public const PROJECTS_BULK_TYPE    = 'projects.bulk.type';
    public const PROJECTS_BULK_FILTER  = 'projects.bulk.filter';   // filtres libres
    public const PROJECTS_BULK_EMAIL   = 'projects.bulk.email';
    public const PROJECTS_BULK_SMS     = 'projects.bulk.sms';
    public const PROJECTS_BULK_DELETE  = 'projects.bulk.delete';   // supprimer / recycler / dupliquer
    public const PROJECTS_IMPORT       = 'projects.import';

    /** Vues sauvegardées. */
    public const VIEWS_MANAGE = 'views.manage';   // créer/éditer/partager ses propres vues

    /** Settings (référentiels métier, branding, etc.). */
    public const SETTINGS_MANAGE = 'settings.manage';

    /** Leads (iso_injections_track). */
    public const LEADS_LIST   = 'leads.list';     // lecture des leads injectés
    public const LEADS_INJECT = 'leads.inject';   // POST /leads/inject (intégrations)

    /** Sales (commerciaux : liste + perfs). */
    public const SALES_READ     = 'sales.read';     // perf de son périmètre
    public const SALES_READ_ALL = 'sales.read.all'; // perf de tous les commerciaux

    /** Reporting (funnel, conversions, treasury). */
    public const REPORTING_READ = 'reporting.read';

    /** Intégrations externes (Pennylane invoices/payments). */
    public const INTEGRATIONS_PENNYLANE = 'integrations.pennylane.read';

    /** Webhooks personnels (souscriptions évènementielles). */
    public const WEBHOOKS_MANAGE = 'webhooks.manage';

    /** Liste exhaustive des capabilities valides (pour validation). */
    public static function all(): array
    {
        return [
            self::PROJECTS_LIST_ALL, self::PROJECTS_LIST_TEAM, self::PROJECTS_LIST_OWN,
            self::PROJECTS_EXPORT,
            self::PROJECTS_EDIT, self::PROJECTS_CREATE,
            self::PROJECTS_BULK_STATUS, self::PROJECTS_BULK_ASSIGN, self::PROJECTS_BULK_CAMPAIN,
            self::PROJECTS_BULK_VENDOR, self::PROJECTS_BULK_TYPE, self::PROJECTS_BULK_FILTER,
            self::PROJECTS_BULK_EMAIL, self::PROJECTS_BULK_SMS,
            self::PROJECTS_BULK_DELETE, self::PROJECTS_IMPORT,
            self::VIEWS_MANAGE,
            self::SETTINGS_MANAGE,
            self::LEADS_LIST, self::LEADS_INJECT,
            self::SALES_READ, self::SALES_READ_ALL,
            self::REPORTING_READ,
            self::INTEGRATIONS_PENNYLANE,
            self::WEBHOOKS_MANAGE,
        ];
    }

    /** Helper : `Caps::can($caps, Caps::PROJECTS_EXPORT)`. */
    public static function can(array $caps, string $cap): bool
    {
        return in_array($cap, $caps, true);
    }

    /** Helper : 403 si la capability requise est absente. */
    public static function require(array $caps, string $cap): void
    {
        if (!self::can($caps, $cap)) {
            Response::error(403, 'FORBIDDEN', 'Missing required capability', [
                'capability' => $cap,
            ]);
        }
    }
}
