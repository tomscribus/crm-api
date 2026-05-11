<?php
/**
 * POST /api/v2/projects/bulk/status-com  - changer le statut commercial en masse
 * POST /api/v2/projects/bulk/assign      - assigner commercial / assistant / DPM en masse
 *
 * Toutes les routes sont gardées par une capability `Caps::PROJECTS_BULK_*`.
 */

require_once __DIR__ . '/../domain/Capabilities.php';
require_once __DIR__ . '/../legacy/LegacyVerlaineConst.php';
require_once __DIR__ . '/../legacy/LegacyCrmUsersStore.php';
require_once __DIR__ . '/../legacy/LegacyAcl.php';
require_once __DIR__ . '/../domain/Webhooks.php';
require_once __DIR__ . '/../Logger.php';

class ProjectsBulkApiController
{
    public static function statusCom(): void
    {
        self::requireCap(Caps::PROJECTS_BULK_STATUS);
        /** @var object $currentUser */
        $currentUser = $GLOBALS['currentUser'];

        $body = Request::json();
        Request::require($body, ['ids', 'id_status_com']);

        $ids = self::cleanIds($body['ids']);
        if (!$ids) {
            Response::invalidField('ids', 'No project selected');
        }

        $idStatusCom = (int)$body['id_status_com'];
        $statusCom = Setting::getStatusCom(['id_status_com' => $idStatusCom]);
        if (!$statusCom) {
            Response::invalidField('id_status_com', 'Unknown commercial status');
        }

        if ($statusCom->display_profils != ''
            && !in_array($currentUser->id_profil, explode(',', $statusCom->display_profils))) {
            Response::forbidden('This status is not allowed for your profile');
        }

        $idMasterCom = $statusCom->corresp_master_com;
        $masterHist = [
            'from_status' => 'Commercial',
            'id_status'   => $idStatusCom,
            'name_status' => $statusCom->name_status_com,
        ];

        $ok = 0;
        $skipped = [];

        foreach ($ids as $idProject) {
            $project = Project::findOne(['id_project' => $idProject]);
            if (!$project) {
                $skipped[] = ['id' => $idProject, 'reason' => 'introuvable'];
                continue;
            }
            $contact = Contact::findOne(['c.id_contact' => (int)$project->id_contact]);
            if (!$contact || !LegacyAcl::canAccessProject($contact, $idProject)) {
                $skipped[] = ['id' => $idProject, 'reason' => 'droits insuffisants'];
                continue;
            }

            // Ticket 20345 - rétractation
            $retract = LegacyVerlaineConst::ID_STATUS_COM_RETRACTATION;
            if ($idStatusCom === $retract && (int)$project->id_status_com !== $retract) {
                Project::processRetractation($idProject);
            }

            Project::update(
                [
                    'id_status_com' => $idStatusCom,
                    'date_update'   => date('Y-m-d H:i:s'),
                ],
                ['id_project' => $idProject]
            );
            Master::updateMasters($idProject, $idMasterCom, '', '', '', '', '', $masterHist);
            Project::processNotifStatus($idProject, 'id_status_com');

            CrmAction::create([
                'id_crmuser'     => (int)$currentUser->id_crmuser,
                'table_action'   => 'Contacts',
                'id_entity'      => (int)$project->id_contact,
                'id_sub_entity'  => $idProject,
                'type_action'    => 'MODIFICATION STATUT COMMERCIAL (BULK)',
                'date_action'    => date('Y-m-d H:i:s'),
                'details_action' => $statusCom->name_status_com,
            ]);

            self::emitProjectEvent('project.status_com_changed', $idProject, [
                'id_status_com' => $idStatusCom,
                'name_status'   => $statusCom->name_status_com,
            ]);

            $ok++;
        }

        Response::ok([
            'updated'  => $ok,
            'skipped'  => $skipped,
            'status_com' => [
                'id'    => (int)$statusCom->id_status_com,
                'name'  => $statusCom->name_status_com,
                'color' => $statusCom->color_status_com ?? '',
            ],
        ]);
    }

    private static function emitProjectEvent(string $event, int $idProject, array $extra = []): void
    {
        try {
            Webhooks::fromGlobals()->emit($event, array_merge([
                'project_id' => $idProject,
            ], $extra));
        } catch (\Throwable $e) {
            Logger::error('webhooks.emit_project_failed', [
                'error' => $e->getMessage(),
                'event' => $event,
                'project_id' => $idProject,
            ]);
        }
    }

    public static function assign(): void
    {
        self::requireCap(Caps::PROJECTS_BULK_ASSIGN);
        /** @var object $currentUser */
        $currentUser = $GLOBALS['currentUser'];

        $body = Request::json();
        Request::require($body, ['ids', 'id_crmuser', 'role']);

        $ids = self::cleanIds($body['ids']);
        if (!$ids) {
            Response::invalidField('ids', 'No project selected');
        }

        $role = (string)$body['role'];
        if (!in_array($role, ['com', 'assist', 'dpm'], true)) {
            Response::invalidField('role', 'Invalid role (allowed: com, assist, dpm)');
        }

        $cuser = CrmUser::findOne(['u.id_crmuser' => (int)$body['id_crmuser']]);
        if (!$cuser) {
            Response::invalidField('id_crmuser', 'Unknown target user');
        }

        if ($role === 'dpm' && (int)$cuser->id_profil !== LegacyVerlaineConst::ID_PROFIL_DPM_MAIRIE) {
            Response::invalidField('id_crmuser', 'Target user is not a town-hall deposer');
        }

        $field = match ($role) {
            'com'    => 'id_crmuser',
            'assist' => 'id_crmuser_assist',
            'dpm'    => 'id_crmuser_dpm',
        };

        $typeAction = match ($role) {
            'com'    => 'PROJET ASSIGNATION COMMERCIAL (BULK)',
            'assist' => 'PROJET ASSIGNATION ASSISTANT (BULK)',
            'dpm'    => 'PROJET ASSIGNATION DPM (BULK)',
        };

        $ok = 0;
        $skipped = [];

        foreach ($ids as $idProject) {
            $project = Project::findOne(['id_project' => $idProject]);
            if (!$project) {
                $skipped[] = ['id' => $idProject, 'reason' => 'introuvable'];
                continue;
            }
            $contact = Contact::findOne(['c.id_contact' => (int)$project->id_contact]);
            if (!$contact || !LegacyAcl::canAccessProject($contact, $idProject)) {
                $skipped[] = ['id' => $idProject, 'reason' => 'droits insuffisants'];
                continue;
            }

            // Ticket 16051 - chef d'équipe ne peut pas réassigner un assistant hors de sa team
            if ($role === 'assist'
                && LegacyCrmUsersStore::managerCannotReassignAssistant($currentUser, $cuser, $project)
            ) {
                $skipped[] = ['id' => $idProject, 'reason' => 'team mismatch'];
                continue;
            }

            $arrupd = [
                $field        => (int)$cuser->id_crmuser,
                'date_update' => date('Y-m-d H:i:s'),
            ];

            if (LegacyCrmUsersStore::shouldDispatchOnAssign($currentUser, $role)) {
                $arrupd['date_dispatch'] = date('Y-m-d H:i:s');
            }

            Project::update($arrupd, ['id_project' => $idProject]);

            if ($role === 'dpm') {
                Contact::update(['date_update' => date('Y-m-d H:i:s')], ['id_contact' => (int)$project->id_contact]);
            }

            CrmAction::create([
                'id_crmuser'     => (int)$currentUser->id_crmuser,
                'table_action'   => 'Contacts',
                'id_entity'      => (int)$project->id_contact,
                'id_sub_entity'  => $idProject,
                'type_action'    => $typeAction,
                'date_action'    => date('Y-m-d H:i:s'),
                'details_action' => $cuser->user_name,
            ]);

            self::emitProjectEvent('project.assigned', $idProject, [
                'role'         => $role,
                'crm_user_id'  => (int) $cuser->id_crmuser,
                'user_name'    => (string) $cuser->user_name,
            ]);

            $ok++;
        }

        Response::ok([
            'updated' => $ok,
            'skipped' => $skipped,
            'assignee' => [
                'id'        => (int)$cuser->id_crmuser,
                'user_name' => $cuser->user_name,
            ],
        ]);
    }

    /**
     * Mapping famille de statut métier → setting / colonnes / sémantique métier.
     * Utilisé par statusMetier().
     */
    private const METIER_MAP = [
        'cee' => [
            'getter' => ['Setting', 'getStatusCEE'],
            'idCol'  => 'id_status_cee',
            'updCol' => 'status_cee',
            'idType' => 2,
            'master' => 'admin',
            'notif'  => 'status_cee',
            'label'  => 'CEE',
        ],
        'mpr' => [
            'getter' => ['Setting', 'getStatusMPR'],
            'idCol'  => 'id_status_mpr',
            'updCol' => 'status_mpr',
            'idType' => 3,
            'master' => 'admin',
            'notif'  => 'status_mpr',
            'label'  => 'MPR',
        ],
        'pose' => [
            'getter' => ['Setting', 'getStatusPose'],
            'idCol'  => 'id_status_pose',
            'updCol' => 'status_pose',
            'idType' => 8,
            'master' => 'chantier',
            'notif'  => 'status_pose',
            'label'  => 'Pose',
        ],
        'mairie' => [
            'getter' => ['Setting', 'getStatusMairie'],
            'idCol'  => 'id_status_mairie',
            'updCol' => 'status_dpm',
            'idType' => 6,
            'master' => 'admin',
            'notif'  => 'status_mairie',
            'label'  => 'Mairie',
        ],
        'consuel' => [
            'getter' => ['Setting', 'getStatusConsuel'],
            'idCol'  => 'id_status_consuel',
            'updCol' => 'status_consuel',
            'idType' => 9,
            'master' => 'admin',
            'notif'  => 'status_consuel',
            'label'  => 'Consuel',
        ],
        'enedis' => [
            'getter' => ['Setting', 'getStatusEnedis'],
            'idCol'  => 'id_status_enedis',
            'updCol' => 'status_enedis',
            'idType' => 10,
            'master' => 'admin',
            'notif'  => 'status_enedis',
            'label'  => 'Enedis',
        ],
        'paiement' => [
            'getter' => ['Setting', 'getStatusPaiement'],
            'idCol'  => 'id_status_paiement',
            'updCol' => 'status_paiement',
            'idType' => 11,
            'master' => 'payment',
            'notif'  => 'status_paiement',
            'label'  => 'Paiement',
        ],
        'financement' => [
            'getter' => ['Setting', 'getStatusFinancement'],
            'idCol'  => 'id_status_finance',
            'updCol' => 'status_financement',
            'idType' => 5,
            'master' => 'admin',
            'notif'  => 'status_financement',
            'label'  => 'Financement',
        ],
        'prev' => [
            'getter' => ['Setting', 'getStatusPrev'],
            'idCol'  => 'id_status_prev',
            'updCol' => 'status_prev',
            'idType' => 1,
            'master' => 'chantier',
            'notif'  => 'status_prev',
            'label'  => 'Prévisite',
        ],
    ];

    /**
     * POST /api/v2/projects/bulk/status/:family
     * body: { ids: int[], id_status: int }
     */
    public static function statusMetier(array $params): void
    {
        self::requireCap(Caps::PROJECTS_BULK_STATUS);
        /** @var object $currentUser */
        $currentUser = $GLOBALS['currentUser'];

        $family = strtolower((string)($params['family'] ?? ''));
        if (!isset(self::METIER_MAP[$family])) {
            Response::invalidField('family', 'Unknown status family');
        }
        $cfg = self::METIER_MAP[$family];

        $body = Request::json();
        Request::require($body, ['ids', 'id_status']);

        $ids = self::cleanIds($body['ids']);
        if (!$ids) Response::invalidField('ids', 'No project selected');

        $idStatus = (int)$body['id_status'];
        $status = call_user_func($cfg['getter'], [$cfg['idCol'] => $idStatus]);
        if (!$status) {
            Response::invalidField('id_status', 'Unknown ' . $cfg['label'] . ' status');
        }

        $hist = [
            'from_status' => $cfg['label'],
            'id_status'   => $idStatus,
            'name_status' => $status->name_status ?? '',
        ];

        // Master cible (admin / chantier / payment) en fonction de la famille
        [$mAdmin, $mChantier, $mPayment] = ['', '', ''];
        if ($cfg['master'] === 'admin')    $mAdmin    = $status->corresp_master_admin    ?? '';
        if ($cfg['master'] === 'chantier') $mChantier = $status->corresp_master_chantier ?? '';
        if ($cfg['master'] === 'payment')  $mPayment  = $status->corresp_master_payment  ?? '';

        $ok = 0;
        $skipped = [];
        $stColor = $status->color ?? '';

        foreach ($ids as $idProject) {
            $project = Project::findOne(['id_project' => $idProject]);
            if (!$project) {
                $skipped[] = ['id' => $idProject, 'reason' => 'introuvable'];
                continue;
            }
            $contact = Contact::findOne(['c.id_contact' => (int)$project->id_contact]);
            if (!$contact || !LegacyAcl::canAccessProject($contact, $idProject)) {
                $skipped[] = ['id' => $idProject, 'reason' => 'droits insuffisants'];
                continue;
            }

            if ($family === 'pose' && in_array($idStatus, LegacyVerlaineConst::STATUS_POSE_INSTALL_DONE, true)) {
                try {
                    Project::processInstallDone($idProject);
                } catch (\Throwable $e) {
                    Logger::error('projects.install_done_failed', ['error' => $e->getMessage(), 'project_id' => $idProject]);
                }
            }

            Project::update(
                [$cfg['updCol'] => $idStatus, 'date_update' => date('Y-m-d H:i:s')],
                ['id_project' => $idProject]
            );

            Project::createSuivi([
                'id_contact'      => (int)$project->id_contact,
                'id_project'      => $idProject,
                'date_dossier'    => date('Y-m-d'),
                'status_dossier'  => $idStatus,
                'comment_dossier' => '',
                'id_type'         => (string)$cfg['idType'],
            ]);

            Master::updateMasters($idProject, '', $mChantier, $mPayment, $mAdmin, '', '', $hist);
            Project::processNotifStatus($idProject, $cfg['notif']);

            CrmAction::create([
                'id_crmuser'     => (int)$currentUser->id_crmuser,
                'table_action'   => 'Contacts',
                'id_entity'      => (int)$project->id_contact,
                'id_sub_entity'  => $idProject,
                'type_action'    => 'MODIFICATION STATUT ' . strtoupper($cfg['label']) . ' (BULK)',
                'date_action'    => date('Y-m-d H:i:s'),
                'details_action' => $status->name_status ?? '',
            ]);

            // Domain-level events derived from the métier family transition.
            // We only emit the "high-level" lifecycle event the integrators care
            // about (`signed`/`installed`/`paid`); the generic
            // `project.status_com_changed` is reserved for the commercial axis.
            $derived = match ($family) {
                'pose'     => in_array($idStatus, LegacyVerlaineConst::STATUS_POSE_INSTALL_DONE, true) ? 'project.installed' : null,
                'paiement' => 'project.paid',
                default    => null,
            };
            if ($derived !== null) {
                self::emitProjectEvent($derived, $idProject, [
                    'family'      => $family,
                    'id_status'   => $idStatus,
                    'name_status' => $status->name_status ?? '',
                ]);
            }

            $ok++;
        }

        Response::ok([
            'updated' => $ok,
            'skipped' => $skipped,
            'family'  => $family,
            'status'  => [
                'id'    => $idStatus,
                'name'  => $status->name_status ?? '',
                'color' => $stColor,
            ],
        ]);
    }

    /**
     * POST /api/v2/projects/bulk/campain
     * body: { ids: int[], name_campain: string }
     */
    public static function campain(): void
    {
        self::requireCap(Caps::PROJECTS_BULK_CAMPAIN);
        /** @var object $currentUser */
        $currentUser = $GLOBALS['currentUser'];

        $body = Request::json();
        Request::require($body, ['ids', 'name_campain']);

        $ids = self::cleanIds($body['ids']);
        if (!$ids) Response::invalidField('ids', 'No project selected');

        $name = trim((string)$body['name_campain']);
        $camp = Setting::getCampain(['name_campain' => $name]);
        if (!$camp) Response::invalidField('name_campain', 'Unknown campaign');

        [$ok, $skipped] = self::eachAuthorized($ids, function ($project, $idProject) use ($currentUser, $camp, $name) {
            CrmAction::create([
                'id_crmuser'     => (int)$currentUser->id_crmuser,
                'table_action'   => 'Contacts',
                'id_entity'      => (int)$project->id_contact,
                'id_sub_entity'  => $idProject,
                'type_action'    => 'PROJET CHANGE CAMPAGNE (BULK)',
                'date_action'    => date('Y-m-d H:i:s'),
                'details_action' => $camp->name_campain,
            ]);
            Project::update(
                ['campain' => $name, 'date_update' => date('Y-m-d H:i:s')],
                ['id_project' => $idProject]
            );
            Contact::update(['date_update' => date('Y-m-d H:i:s')], ['id_contact' => (int)$project->id_contact]);
        });

        Response::ok(['updated' => $ok, 'skipped' => $skipped, 'name_campain' => $name]);
    }

    /**
     * POST /api/v2/projects/bulk/vendor
     * body: { ids: int[], id_vendor: int }
     */
    public static function vendor(): void
    {
        self::requireCap(Caps::PROJECTS_BULK_VENDOR);
        /** @var object $currentUser */
        $currentUser = $GLOBALS['currentUser'];

        $body = Request::json();
        Request::require($body, ['ids', 'id_vendor']);

        $ids = self::cleanIds($body['ids']);
        if (!$ids) Response::invalidField('ids', 'No project selected');

        $idVendor = (int)$body['id_vendor'];
        $vendor = Vendor::findOne(['id_vendor' => $idVendor]);
        if (!$vendor) Response::invalidField('id_vendor', 'Unknown vendor');

        [$ok, $skipped] = self::eachAuthorized($ids, function ($project, $idProject) use ($currentUser, $vendor, $idVendor) {
            CrmAction::create([
                'id_crmuser'     => (int)$currentUser->id_crmuser,
                'table_action'   => 'Contacts',
                'id_entity'      => (int)$project->id_contact,
                'id_sub_entity'  => $idProject,
                'type_action'    => 'PROJET CHANGE FOURNISSEUR (BULK)',
                'date_action'    => date('Y-m-d H:i:s'),
                'details_action' => $vendor->name_vendor ?? '',
            ]);
            Project::update(
                ['id_vendor' => $idVendor, 'date_update' => date('Y-m-d H:i:s')],
                ['id_project' => $idProject]
            );
            Contact::update(['date_update' => date('Y-m-d H:i:s')], ['id_contact' => (int)$project->id_contact]);
        });

        Response::ok([
            'updated'  => $ok,
            'skipped'  => $skipped,
            'vendor'   => ['id' => $idVendor, 'name' => $vendor->name_vendor ?? ''],
        ]);
    }

    /**
     * POST /api/v2/projects/bulk/type-dossier
     * body: { ids: int[], type_dossier: string (CSV ids) }
     */
    public static function typeDossier(): void
    {
        self::requireCap(Caps::PROJECTS_BULK_TYPE);
        /** @var object $currentUser */
        $currentUser = $GLOBALS['currentUser'];

        $body = Request::json();
        Request::require($body, ['ids', 'type_dossier']);

        $ids = self::cleanIds($body['ids']);
        if (!$ids) Response::invalidField('ids', 'No project selected');

        $typeDos = trim((string)$body['type_dossier']);
        // Normalisation : que des entiers séparés par virgule
        $typeDos = implode(',', array_filter(array_map('intval', explode(',', $typeDos))));

        [$ok, $skipped] = self::eachAuthorized($ids, function ($project, $idProject) use ($currentUser, $typeDos) {
            Project::update(
                ['type_dossier' => $typeDos, 'date_update' => date('Y-m-d H:i:s')],
                ['id_project' => $idProject]
            );
            CrmAction::create([
                'id_crmuser'     => (int)$currentUser->id_crmuser,
                'table_action'   => 'Contacts',
                'id_entity'      => (int)$project->id_contact,
                'id_sub_entity'  => $idProject,
                'type_action'    => 'CHANGEMENT TYPE DE DOSSIER (BULK)',
                'date_action'    => date('Y-m-d H:i:s'),
                'details_action' => $typeDos,
            ]);
            Contact::update(['date_update' => date('Y-m-d H:i:s')], ['id_contact' => (int)$project->id_contact]);
        });

        Response::ok(['updated' => $ok, 'skipped' => $skipped, 'type_dossier' => $typeDos]);
    }

    /**
     * POST /api/v2/projects/bulk/free-filter
     * body: { ids: int[], id_free_filter: int, type_freefilter: 1|2 }
     */
    public static function freeFilter(): void
    {
        self::requireCap(Caps::PROJECTS_BULK_FILTER);
        /** @var object $currentUser */
        $currentUser = $GLOBALS['currentUser'];

        $body = Request::json();
        Request::require($body, ['ids', 'id_free_filter']);

        $ids = self::cleanIds($body['ids']);
        if (!$ids) Response::invalidField('ids', 'No project selected');

        $idFreeFilter = (int)$body['id_free_filter'];
        $type         = (int)($body['type_freefilter'] ?? 1);
        $col          = $type === 2 ? 'id_free_filter_2' : 'id_free_filter';

        [$ok, $skipped] = self::eachAuthorized($ids, function ($project, $idProject) use ($currentUser, $col, $idFreeFilter) {
            $arr = [$col => $idFreeFilter, 'date_update' => date('Y-m-d H:i:s')];

            // Ticket 22492 - Attribution Auto Nicolas Capello (ff = 2 sur filtre 1)
            if ($col === 'id_free_filter' && $idFreeFilter === LegacyVerlaineConst::ID_FREE_FILTER_AUTO_CAPELLO) {
                $arr['id_crmuser'] = LegacyVerlaineConst::ID_CRMUSER_AUTO_CAPELLO;
            }

            Project::update($arr, ['id_project' => $idProject]);

            CrmAction::create([
                'id_crmuser'     => (int)$currentUser->id_crmuser,
                'table_action'   => 'Contacts',
                'id_entity'      => (int)$project->id_contact,
                'id_sub_entity'  => $idProject,
                'type_action'    => 'CONTACT CHANGE FILTRE LIBRE (BULK)',
                'date_action'    => date('Y-m-d H:i:s'),
                'details_action' => 'col=' . $col . ' val=' . $idFreeFilter,
            ]);
        });

        Response::ok(['updated' => $ok, 'skipped' => $skipped, 'col' => $col, 'value' => $idFreeFilter]);
    }

    /**
     * Helper : itère sur les ids avec ACL (`LegacyAcl::canAccessProject`)
     * et appelle $fn pour chaque projet autorisé.
     *
     * @param int[] $ids
     * @param callable(object,int):void $fn
     * @return array{0:int,1:array<int,array{id:int,reason:string}>}
     */
    private static function eachAuthorized(array $ids, callable $fn): array
    {
        $ok = 0;
        $skipped = [];
        foreach ($ids as $idProject) {
            $project = Project::findOne(['id_project' => $idProject]);
            if (!$project) {
                $skipped[] = ['id' => $idProject, 'reason' => 'NOT_FOUND'];
                continue;
            }
            $contact = Contact::findOne(['c.id_contact' => (int)$project->id_contact]);
            if (!$contact || !LegacyAcl::canAccessProject($contact, $idProject)) {
                $skipped[] = ['id' => $idProject, 'reason' => 'FORBIDDEN'];
                continue;
            }
            $fn($project, $idProject);
            $ok++;
        }
        return [$ok, $skipped];
    }

    private static function requireCap(string $cap): void
    {
        Caps::require($GLOBALS['currentCaps'] ?? [], $cap);
    }

    /**
     * @param mixed $raw
     * @return int[]
     */
    private static function cleanIds($raw): array
    {
        if (!is_array($raw)) return [];
        $out = [];
        foreach ($raw as $v) {
            $i = (int)$v;
            if ($i > 0) $out[] = $i;
        }
        return array_values(array_unique($out));
    }
}
