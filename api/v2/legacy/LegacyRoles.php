<?php
/**
 * LegacyRoles - mapping initial "role IdP → caps sales".
 *
 * → N'EST PLUS appelée au runtime (depuis Lot 1). Seul `RoleResolver` (qui lit
 *   la table `sales_role_capabilities`) calcule les caps en temps réel.
 * → Sert UNIQUEMENT au seed initial de la matrice : on lit la liste des rôles
 *   IdP et, pour chacun, on retourne les caps "raisonnables" historiquement
 *   appliquées par l'ancien CRM. L'admin sales peut ensuite tout reconfigurer.
 * → Sera supprimée en phase 2 (productisation : pas de mapping Verlaine).
 *
 * Convention `role_id` IdP : on s'aligne sur le slug renvoyé par
 * `id.groupeverlaine.com/api/admin/roles` (typiquement `name_profil`
 * normalisé : "admin", "manager", "telepro", "confirmateur", "confirm",
 * "administratif", "installator", "manager_installator", "dpm_mairie",
 * "fournisseur", "affiliate", "admin_dom_tom", "conf_plus").
 */

require_once __DIR__ . '/../domain/Capabilities.php';

final class LegacyRoles
{
    /**
     * Caps par défaut pour un rôle IdP donné (seed initial).
     * @return string[]
     */
    public static function defaultCapsForRole(string $roleId): array
    {
        $r = strtolower(trim($roleId));

        // Every authenticated role can manage their own saved views and webhook
        // subscriptions (the latter is per-user data, no risk of leakage).
        $base = [Caps::VIEWS_MANAGE, Caps::WEBHOOKS_MANAGE];

        switch ($r) {
            case 'admin':
            case 'super_admin':
                return array_values(array_unique(array_merge($base, Caps::all())));

            case 'administratif':
                return array_values(array_unique(array_merge($base, [
                    Caps::PROJECTS_LIST_TEAM, Caps::PROJECTS_EDIT, Caps::PROJECTS_EXPORT,
                    Caps::PROJECTS_BULK_STATUS, Caps::PROJECTS_BULK_ASSIGN, Caps::PROJECTS_BULK_CAMPAIN,
                    Caps::PROJECTS_BULK_VENDOR, Caps::PROJECTS_BULK_TYPE, Caps::PROJECTS_BULK_FILTER,
                    Caps::PROJECTS_BULK_EMAIL, Caps::PROJECTS_BULK_SMS,
                    Caps::PROJECTS_BULK_DELETE, Caps::PROJECTS_IMPORT,
                    Caps::LEADS_LIST,
                    Caps::SALES_READ, Caps::SALES_READ_ALL,
                    Caps::REPORTING_READ,
                ])));

            case 'manager':
                return array_values(array_unique(array_merge($base, [
                    Caps::PROJECTS_LIST_TEAM, Caps::PROJECTS_EDIT, Caps::PROJECTS_CREATE,
                    Caps::PROJECTS_BULK_STATUS, Caps::PROJECTS_BULK_ASSIGN, Caps::PROJECTS_BULK_CAMPAIN,
                    Caps::PROJECTS_BULK_VENDOR, Caps::PROJECTS_BULK_TYPE, Caps::PROJECTS_BULK_FILTER,
                    Caps::PROJECTS_BULK_EMAIL, Caps::PROJECTS_BULK_SMS,
                    Caps::LEADS_LIST,
                    Caps::SALES_READ, Caps::SALES_READ_ALL,
                    Caps::REPORTING_READ,
                ])));

            case 'confirmateur':
            case 'confirm':
                return array_values(array_unique(array_merge($base, [
                    Caps::PROJECTS_LIST_TEAM, Caps::PROJECTS_EDIT, Caps::PROJECTS_CREATE,
                    Caps::PROJECTS_BULK_STATUS, Caps::PROJECTS_BULK_ASSIGN,
                    Caps::PROJECTS_BULK_EMAIL, Caps::PROJECTS_BULK_SMS,
                    Caps::LEADS_LIST,
                    Caps::SALES_READ,
                ])));

            case 'conf_plus':
            case 'admin_dom_tom':
                return array_values(array_unique(array_merge($base, [
                    Caps::PROJECTS_LIST_TEAM, Caps::PROJECTS_EDIT,
                    Caps::SALES_READ,
                ])));

            case 'telepro':
                return array_values(array_unique(array_merge($base, [
                    Caps::PROJECTS_LIST_OWN, Caps::PROJECTS_EDIT, Caps::PROJECTS_CREATE,
                    Caps::SALES_READ,
                ])));

            case 'manager_installator':
            case 'installator':
                return array_values(array_unique(array_merge($base, [
                    Caps::PROJECTS_LIST_TEAM,
                ])));

            case 'dpm_mairie':
                return array_values(array_unique(array_merge($base, [
                    Caps::PROJECTS_LIST_OWN,
                ])));

            case 'fournisseur':
            case 'affiliate':
                return array_values(array_unique(array_merge($base, [
                    Caps::PROJECTS_LIST_OWN,
                ])));

            default:
                // Rôle inconnu : aucun droit projet, juste gérer ses propres vues.
                return $base;
        }
    }

    /**
     * Construit une matrice {roleId: caps[]} pour la liste de rôles IdP donnée.
     * @param array<int, array{id:string}> $idpRoles
     * @return array<string, string[]>
     */
    public static function defaultMatrixFor(array $idpRoles): array
    {
        $out = [];
        foreach ($idpRoles as $r) {
            $rid = (string)($r['id'] ?? '');
            if ($rid === '') continue;
            $out[$rid] = self::defaultCapsForRole($rid);
        }
        return $out;
    }
}
