<?php
/**
 * LegacyCrmUsersStore - listing scoping legacy des `iso_crmusers`.
 *
 * → Encapsule les règles "qui voit qui" pour la liste des utilisateurs
 *   sélectionnables comme commercial / assistant / DPM dans la SPA.
 * → Sera supprimé en phase 2 quand les utilisateurs seront entièrement gérés
 *   via l'IdP et les capabilities.
 */

require_once __DIR__ . '/LegacyVerlaineConst.php';

final class LegacyCrmUsersStore
{
    /**
     * Construit le WHERE SQL pour `iso_crmusers` selon le rôle demandé et le
     * profil de l'appelant.
     *
     * @param object $caller   `iso_crmusers` row courant.
     * @param string $role     'dpm' (déposeurs mairie) ou '' (commerciaux + assistants).
     * @return string SQL WHERE (sans le mot-clé "WHERE").
     */
    public static function listWhere(object $caller, string $role): string
    {
        // Toujours exclure les comptes INACTIFs du référentiel commerciaux (sinon
        // d'anciens commerciaux remontent dans la liste / la génération des relevés).
        $clauses = ['is_inactive = 0'];

        if ($role === 'dpm') {
            $clauses[] = 'id_profil = ' . LegacyVerlaineConst::ID_PROFIL_DPM_MAIRIE;
            return '(' . implode(') AND (', $clauses) . ')';
        }

        if (!CrmUser::isAdmin($caller) && !CrmUser::isConfirm($caller)) {
            $clauses[] = 'id_team = ' . (int)$caller->id_team;
        }
        if (CrmUser::isManager($caller)) {
            $clauses[] = 'id_profil = ' . LegacyVerlaineConst::ID_PROFIL_MANAGER
                . ' OR id_crmuser = ' . (int)$caller->id_crmuser;
        }

        return '(' . implode(') AND (', $clauses) . ')';
    }

    /**
     * Vrai si `caller` (manager) ne devrait PAS pouvoir réassigner l'assistant
     * du projet à `target` parce que ce dernier sort de son équipe et de ses
     * équipes additionnelles (ticket #16051).
     */
    public static function managerCannotReassignAssistant(object $caller, object $target, object $project): bool
    {
        if (!CrmUser::isManager($caller)) return false;
        if ((int)$project->id_crmuser_assist <= 0) return false;
        if ((int)$target->id_team === (int)$caller->id_team) return false;
        $extra = explode(',', (string)($caller->teams ?? ''));
        return !in_array((string)$target->id_team, $extra, true);
    }

    /**
     * Vrai si l'attribution de `role` par `caller` doit poser `date_dispatch`.
     * Convention historique : oui si commercial, oui si assistant assigné
     * par l'administration. (Le DPM est exclu.)
     */
    public static function shouldDispatchOnAssign(object $caller, string $role): bool
    {
        if ($role === 'com') return true;
        if ($role === 'assist' && CrmUser::isAdministratif($caller)) return true;
        return false;
    }
}
