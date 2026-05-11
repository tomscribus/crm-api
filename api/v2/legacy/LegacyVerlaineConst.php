<?php
/**
 * LegacyVerlaineConst - constantes "magiques" issues du modèle CRM Verlaine.
 *
 * → Toutes les références à des IDs métier "en dur" passent par cette classe.
 * → Sera supprimé en phase 2 (productisation : ces IDs seront en config DB).
 *
 * NB : on ne crée PAS d'enum PHP car certaines valeurs sont des arrays.
 */

final class LegacyVerlaineConst
{
    /** id_profil pour le rôle "Déposeur Mairie" (DPM). */
    public const ID_PROFIL_DPM_MAIRIE = 8;

    /** id_profil pour le rôle "Manager" (chef d'équipe). */
    public const ID_PROFIL_MANAGER = 2;

    /**
     * id_status_com pour la "Rétractation" (ticket #20345).
     * Déclenche `Project::processRetractation()` à l'application.
     */
    public const ID_STATUS_COM_RETRACTATION = 10;

    /**
     * id_status_pose qui marquent une pose comme "installation done" et
     * déclenchent automatiquement `Project::processInstallDone()`.
     */
    public const STATUS_POSE_INSTALL_DONE = [3, 9];

    /**
     * Filtre libre + commercial cibles pour l'attribution automatique
     * "Nicolas Capello" (ticket #22492). Lorsque `id_free_filter = 2` est
     * appliqué (col `id_free_filter`), le projet est réassigné au crmuser 241.
     */
    public const ID_FREE_FILTER_AUTO_CAPELLO = 2;
    public const ID_CRMUSER_AUTO_CAPELLO     = 241;
}
