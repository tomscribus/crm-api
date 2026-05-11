<?php
/**
 * LegacyAcl - construit les clauses WHERE SQL d'autorisation pour la liste
 *             des projets. Encapsule toute la logique multi-profils Verlaine.
 *
 * → Sera supprimé en phase 2 quand l'ACL sera réécrite contre des caps + un
 *   `scope` (own/team/all) plutôt qu'un branchement par profil.
 */

require_once __DIR__ . '/../domain/Capabilities.php';

final class LegacyAcl
{
    /**
     * Génère le WHERE SQL ACL pour iso_projects (alias `proj`, `c`, `u`, `u2`,
     * `r`, `inst`, `instsav`).
     *
     * Court-circuit caps-based : si l'utilisateur a `Caps::PROJECTS_LIST_ALL`,
     * on retourne directement TRUE sans consulter le mapping legacy. Sinon,
     * on retombe sur la logique CRM (par profil) tant que la phase 1 dure.
     *
     * @param object   $u    CrmUser courant.
     * @param string[] $caps Capabilities du user (depuis `$GLOBALS['currentCaps']`).
     */
    public static function projectsWhere(object $u, array $caps = []): string
    {
        if (in_array(Caps::PROJECTS_LIST_ALL, $caps, true) || CrmUser::isAdmin($u)) {
            return 'TRUE';
        }
        if (CrmUser::isAdminDOMTOM($u)) {
            return '(c.dept IN (97, 98) OR LEFT(c.post_code, 2) IN (97, 98))';
        }
        if (CrmUser::isTelepro($u)) {
            $id = (int)$u->id_crmuser;
            return "(proj.id_crmuser = {$id} OR proj.id_crmuser_assist = {$id})";
        }
        if (CrmUser::isConfirm($u)) {
            $depFilter = $u->depts != '' ? ' AND c.dept IN (' . self::safeIntCsv($u->depts) . ')' : '';
            return '(u.id_team = ' . (int)$u->id_team . ')' . $depFilter;
        }
        if (CrmUser::isConfPlus($u)) {
            return $u->depts != '' ? '(c.dept IN (' . self::safeIntCsv($u->depts) . '))' : 'TRUE';
        }
        if (CrmUser::isManager($u)) {
            $tid = (int)$u->id_team;
            $extra = $u->teams != '' ? ' OR u.id_team IN (' . self::safeIntCsv($u->teams) . ') OR u2.id_team IN (' . self::safeIntCsv($u->teams) . ')' : '';
            return "(u.id_team = {$tid} OR u2.id_team = {$tid}{$extra})";
        }
        if (CrmUser::isManagerInstallator($u)) {
            $iid = (int)$u->id_installator;
            $cid = (int)$u->id_crmuser;
            return "((r.id_installator = {$iid}) OR (proj.id_crmuser = {$cid}) OR (proj.id_crmuser_assist = {$cid}) OR (proj.id_installator = {$iid}) OR (inst.id_manager = {$iid}) OR (proj.id_installator_sav = {$iid}) OR (instsav.id_manager = {$iid}))";
        }
        if (CrmUser::isInstallator($u)) {
            $iid = (int)$u->id_installator;
            $cid = (int)$u->id_crmuser;
            return "((r.id_installator = {$iid}) OR (proj.id_crmuser = {$cid}) OR (proj.id_crmuser_assist = {$cid}) OR (proj.id_installator = {$iid}) OR (inst.id_manager = {$iid}))";
        }
        if (CrmUser::isDPMairie($u)) {
            return 'proj.id_crmuser_dpm = ' . (int)$u->id_crmuser;
        }
        if (CrmUser::isFournisseur($u)) {
            $vid = (int)$u->id_vendor > 0 ? (int)$u->id_vendor : -1;
            return "proj.id_vendor = {$vid}";
        }
        return 'FALSE';
    }

    /** Indique si la requête iso_projects doit joindre iso_rdv (installateurs). */
    public static function projectsNeedsRdvJoin(object $u): bool
    {
        return CrmUser::isManagerInstallator($u) || CrmUser::isInstallator($u);
    }

    /**
     * Vrai si l'utilisateur courant a accès au projet/contact donné.
     *
     * Wrappe `Project::checkRight()` (legacy global) pour que les
     * controllers ne dépendent plus directement de la fonction CRM. Le
     * comportement est identique à la fonction legacy : restrictions
     * par master, type de dossier, vue prospect/client, équipe, etc.
     *
     * @param object|array $contact   ligne `iso_contacts` (ou stdClass).
     * @param int          $idProject identifiant projet (0 si check au niveau contact).
     */
    public static function canAccessProject($contact, int $idProject = 0): bool
    {
        if (!$contact) return false;
        return (bool) Project::checkRight($contact, $idProject);
    }

    private static function safeIntCsv(string $csv): string
    {
        $parts = array_map('intval', array_filter(array_map('trim', explode(',', $csv)), 'strlen'));
        return $parts ? implode(',', $parts) : '0';
    }
}
