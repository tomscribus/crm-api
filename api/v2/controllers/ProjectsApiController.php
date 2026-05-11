<?php
/**
 * GET /api/v2/projects        - liste paginée
 * GET /api/v2/projects/:id    - détail projet (cohabite avec project.php legacy)
 */

require_once __DIR__ . '/../legacy/LegacyProjectsStore.php';
require_once __DIR__ . '/../legacy/LegacyVerlaineConst.php';
require_once __DIR__ . '/../legacy/LegacyAcl.php';
require_once __DIR__ . '/../domain/Capabilities.php';
require_once __DIR__ . '/../Logger.php';

class ProjectsApiController
{
    public static function index(): void
    {
        /** @var object $currentUser */
        $currentUser = $GLOBALS['currentUser'];

        $params = [
            'page'    => $_GET['page'] ?? 1,
            'perPage' => $_GET['perPage'] ?? 50,
            'sort'    => $_GET['sort'] ?? 'id_project',
            'order'   => $_GET['order'] ?? 'desc',
            'q'       => $_GET['q'] ?? '',
            'filters' => is_array($_GET['filters'] ?? null) ? $_GET['filters'] : [],
        ];

        try {
            $caps   = $GLOBALS['currentCaps'] ?? [];
            $store  = new LegacyProjectsStore($currentUser, $params, $caps);
            $result = $store->execute();
        } catch (Throwable $e) {
            Logger::error('projects.list_failed', ['error' => $e->getMessage()]);
            Response::serverError('Failed to load projects');
        }

        Response::ok($result);
    }

    public static function show(array $params): void
    {
        $id = (int)($params['id'] ?? 0);
        if ($id <= 0) {
            Response::invalidField('id', 'Invalid project id');
        }

        $project = Project::findOne(['id_project' => $id]);
        if (!$project) {
            Response::notFound('Project not found');
        }

        $contact = Contact::findOne(['c.id_contact' => (int)$project->id_contact]);
        if (!$contact) {
            Response::notFound('Linked contact not found');
        }

        if (!LegacyAcl::canAccessProject($contact, $id)) {
            Response::forbidden();
        }

        $stCom = $project->id_status_com > 0 ? Setting::getStatusCom(['id_status_com' => $project->id_status_com]) : null;
        $stConf = $project->id_status_conf > 0 ? Setting::getStatusConf(['id_status_conf' => $project->id_status_conf]) : null;
        $masterCom         = $project->id_master_com > 0 ? Master::getMasterCom(['id_master_com' => $project->id_master_com]) : null;
        $masterChantier    = $project->id_master_chantier > 0 ? Master::getMasterChantier(['id_master_chantier' => $project->id_master_chantier]) : null;
        $masterPayment     = $project->id_master_payment > 0 ? Master::getMasterPayment(['id_master_payment' => $project->id_master_payment]) : null;
        $masterAdmin       = $project->id_master_admin > 0 ? Master::getMasterAdmin(['id_master_admin' => $project->id_master_admin]) : null;
        $masterFacturation = $project->id_master_facturation > 0 ? Master::getMasterFacturation(['id_master_facturation' => $project->id_master_facturation]) : null;
        $masterUlt         = $project->id_master_ultimate > 0 ? Master::getMasterUltimate(['id_master_ultimate' => $project->id_master_ultimate]) : null;

        $crmCom = $project->id_crmuser > 0 ? CrmUser::findOne(['u.id_crmuser' => $project->id_crmuser]) : null;
        $crmAssist = $project->id_crmuser_assist > 0 ? CrmUser::findOne(['u.id_crmuser' => $project->id_crmuser_assist]) : null;

        $vendor = isset($project->id_vendor) && $project->id_vendor > 0
            ? Vendor::findOne(['id_vendor' => (int)$project->id_vendor])
            : null;

        $agency = $project->id_affiliate > 0
            ? AffiliateAgency::findOne(['id_affiliate' => $project->id_affiliate])
            : null;

        $typesOpe = self::resolveTypesDossier($project->type_dossier ?? '');

        Response::ok([
            'project' => [
                'id_project'         => (int)$project->id_project,
                'id_contact'         => (int)$project->id_contact,
                'name_project'       => $project->name_project ?? '',
                'type_dossier'       => $project->type_dossier ?? '',
                'type_dossier_lib'   => $typesOpe,
                'date_create'        => $project->date_create ?? null,
                'date_update'        => $project->date_update ?? null,
                'date_next_recall'   => $project->date_next_recall ?? null,
                'campain'            => $project->campain ?? '',
                'source'             => $project->source ?? '',
                'note'               => $project->note ?? '',
                'revenu_fiscal'      => isset($project->revenu_fiscal) ? (int)$project->revenu_fiscal : null,
                'nb_foyer'           => isset($project->nb_foyer) ? (int)$project->nb_foyer : null,
                'nb_person'          => isset($project->nb_person) ? (int)$project->nb_person : null,
                'type_preca'         => $project->type_preca ?? '',
                'precampr'           => $project->precampr ?? '',
                'status_com'         => $stCom ? [
                    'id'    => (int)$stCom->id_status_com,
                    'name'  => $stCom->name_status_com,
                    'color' => $stCom->color_status_com ?? '',
                ] : null,
                'status_conf'        => $stConf ? [
                    'id'    => (int)$stConf->id_status_conf,
                    'name'  => $stConf->name_status_conf,
                    'color' => $stConf->color_status_conf ?? '',
                ] : null,
                'master_com'         => self::serializeMaster($masterCom, 'com'),
                'master_chantier'    => self::serializeMaster($masterChantier, 'chantier'),
                'master_payment'     => self::serializeMaster($masterPayment, 'payment'),
                'master_admin'       => self::serializeMaster($masterAdmin, 'admin'),
                'master_facturation' => self::serializeMaster($masterFacturation, 'facturation'),
                'master_ultimate'    => self::serializeMaster($masterUlt, 'ultimate'),
                'metiers' => [
                    'cee'         => self::statusByTable('iso_status_cee',         'id_status_cee',         (int)($project->status_cee ?? 0)),
                    'mpr'         => self::statusByTable('iso_status_mpr',         'id_status_mpr',         (int)($project->status_mpr ?? 0)),
                    'pose'        => self::statusByTable('iso_status_pose',        'id_status_pose',        (int)($project->status_pose ?? 0)),
                    'mairie'      => self::statusByTable('iso_status_mairie',      'id_status_mairie',      (int)($project->status_dpm ?? 0)),
                    'consuel'     => self::statusByTable('iso_status_consuel',     'id_status_consuel',     (int)($project->status_consuel ?? 0)),
                    'enedis'      => self::statusByTable('iso_status_enedis',      'id_status_enedis',      (int)($project->status_enedis ?? 0)),
                    'paiement'    => self::statusByTable('iso_status_paiement',    'id_status_paiement',    (int)($project->status_paiement ?? 0)),
                    'financement' => self::statusByTable('iso_status_financement', 'id_status_finance',     (int)($project->status_financement ?? 0)),
                    'conformite'  => self::statusByTable('iso_status_conformite',  'id_status_conformite',  (int)($project->status_conformite ?? 0)),
                    'controle'    => self::statusByTable('iso_status_controle',    'id_status_controle',    (int)($project->status_controle ?? 0)),
                ],
                'commercial'  => $crmCom ? [
                    'id'        => (int)$crmCom->id_crmuser,
                    'user_name' => $crmCom->user_name,
                    'email'     => $crmCom->email ?? '',
                ] : null,
                'assistant'   => $crmAssist ? [
                    'id'        => (int)$crmAssist->id_crmuser,
                    'user_name' => $crmAssist->user_name,
                ] : null,
                'vendor'      => $vendor ? [
                    'id'   => (int)$vendor->id_vendor,
                    'name' => $vendor->name_vendor,
                ] : null,
                'agency'      => $agency ? [
                    'id'        => (int)$agency->id_affiliate,
                    'name'      => $agency->name_agency ?? '',
                    'date_open' => $agency->date_open_agency ?? null,
                ] : null,
            ],
        ]);
    }

    /**
     * PATCH /api/v2/projects/:id/status-com
     * body: { id_status_com: int }
     */
    public static function updateStatusCom(array $params): void
    {
        self::requireCap(Caps::PROJECTS_EDIT);
        /** @var object $currentUser */
        $currentUser = $GLOBALS['currentUser'];

        $project = self::loadAuthorizedProject($params);
        $body = Request::json();
        Request::require($body, ['id_status_com']);

        $idStatusCom = (int)$body['id_status_com'];
        $statusCom = Setting::getStatusCom(['id_status_com' => $idStatusCom]);
        if (!$statusCom) {
            Response::invalidField('id_status_com', 'Unknown commercial status');
        }

        if ($statusCom->display_profils != ''
            && !in_array($currentUser->id_profil, explode(',', $statusCom->display_profils))) {
            Response::forbidden('This status is not allowed for your profile');
        }

        // Ticket 20345 - rétractation
        $retract = LegacyVerlaineConst::ID_STATUS_COM_RETRACTATION;
        if ((int)$idStatusCom === $retract && (int)$project->id_status_com !== $retract) {
            Project::processRetractation((int)$project->id_project);
        }

        Project::update(
            [
                'id_status_com'        => $idStatusCom,
                'id_status_com_reason' => 0,
                'date_update'          => date('Y-m-d H:i:s'),
            ],
            ['id_project' => (int)$project->id_project]
        );

        // Ticket 21752 - notification
        Project::processNotifStatus((int)$project->id_project, 'id_status_com');

        // Recalcul des masters (commercial, chantier, payment, admin, ultimate)
        $idMasterCom = $statusCom->corresp_master_com;
        $idMasterChantier = $idMasterPayment = $idMasterAdmin = $idMasterFacturation = $idMasterUltimate = '';

        Master::updateMasters(
            (int)$project->id_project,
            $idMasterCom,
            $idMasterChantier,
            $idMasterPayment,
            $idMasterAdmin,
            $idMasterFacturation,
            $idMasterUltimate,
            [
                'from_status' => 'Commercial',
                'id_status'   => $idStatusCom,
                'name_status' => $statusCom->name_status_com,
            ]
        );

        CrmAction::create([
            'id_crmuser'     => (int)$currentUser->id_crmuser,
            'table_action'   => 'Contacts',
            'id_entity'      => (int)$project->id_contact,
            'id_sub_entity'  => (int)$project->id_project,
            'type_action'    => 'MODIFICATION STATUT COMMERCIAL',
            'date_action'    => date('Y-m-d H:i:s'),
            'details_action' => $statusCom->name_status_com,
        ]);

        Response::ok([
            'status_com' => [
                'id'    => (int)$statusCom->id_status_com,
                'name'  => $statusCom->name_status_com,
                'color' => $statusCom->color_status_com ?? '',
            ],
        ]);
    }

    /**
     * PATCH /api/v2/projects/:id/status-conf
     * body: { id_status_conf: int }
     */
    public static function updateStatusConf(array $params): void
    {
        self::requireCap(Caps::PROJECTS_EDIT);
        /** @var object $currentUser */
        $currentUser = $GLOBALS['currentUser'];

        $project = self::loadAuthorizedProject($params);
        $body = Request::json();
        Request::require($body, ['id_status_conf']);

        $idStatusConf = (int)$body['id_status_conf'];
        $stConf = $idStatusConf > 0 ? Setting::getStatusConf(['id_status_conf' => $idStatusConf]) : null;
        if ($idStatusConf > 0 && !$stConf) {
            Response::invalidField('id_status_conf', 'Unknown confirmer status');
        }

        Project::update(
            ['id_status_conf' => $idStatusConf, 'date_update' => date('Y-m-d H:i:s')],
            ['id_project' => (int)$project->id_project]
        );

        CrmAction::create([
            'id_crmuser'     => (int)$currentUser->id_crmuser,
            'table_action'   => 'Contacts',
            'id_entity'      => (int)$project->id_contact,
            'id_sub_entity'  => (int)$project->id_project,
            'type_action'    => 'MODIFICATION STATUT CONFIRMATEUR',
            'date_action'    => date('Y-m-d H:i:s'),
            'details_action' => $stConf ? $stConf->name_status_conf : 'None',
        ]);

        Response::ok([
            'status_conf' => $stConf ? [
                'id'    => (int)$stConf->id_status_conf,
                'name'  => $stConf->name_status_conf,
                'color' => $stConf->color_status_conf ?? '',
            ] : null,
        ]);
    }

    /**
     * PATCH /api/v2/projects/:id/recall
     * body: { date_next_recall: 'YYYY-MM-DD HH:MM' | null }
     */
    public static function updateRecall(array $params): void
    {
        self::requireCap(Caps::PROJECTS_EDIT);
        /** @var object $currentUser */
        $currentUser = $GLOBALS['currentUser'];

        $project = self::loadAuthorizedProject($params);
        $body = Request::json();

        $raw = isset($body['date_next_recall']) ? trim((string)$body['date_next_recall']) : '';
        $newValue = null;

        if ($raw !== '') {
            $ts = strtotime(str_replace('T', ' ', $raw));
            if ($ts === false) {
                Response::invalidField('date_next_recall', 'Invalid date format (expected YYYY-MM-DD HH:MM)');
            }
            $newValue = date('Y-m-d H:i:s', $ts);
        }

        Project::update(
            ['date_next_recall' => $newValue, 'date_update' => date('Y-m-d H:i:s')],
            ['id_project' => (int)$project->id_project]
        );

        CrmAction::create([
            'id_crmuser'     => (int)$currentUser->id_crmuser,
            'table_action'   => 'Contacts',
            'id_entity'      => (int)$project->id_contact,
            'id_sub_entity'  => (int)$project->id_project,
            'type_action'    => $newValue ? 'AJOUT RAPPEL' : 'SUPPRESSION RAPPEL',
            'date_action'    => date('Y-m-d H:i:s'),
            'details_action' => $newValue ?? '',
        ]);

        Response::ok(['date_next_recall' => $newValue]);
    }

    /**
     * PATCH /api/v2/projects/:id/note
     * body: { note: string }
     */
    public static function updateNote(array $params): void
    {
        self::requireCap(Caps::PROJECTS_EDIT);
        /** @var object $currentUser */
        $currentUser = $GLOBALS['currentUser'];

        $project = self::loadAuthorizedProject($params);
        $body = Request::json();

        $note = isset($body['note']) ? (string)$body['note'] : '';

        Project::update(
            ['note' => $note, 'date_update' => date('Y-m-d H:i:s')],
            ['id_project' => (int)$project->id_project]
        );

        CrmAction::create([
            'id_crmuser'     => (int)$currentUser->id_crmuser,
            'table_action'   => 'Contacts',
            'id_entity'      => (int)$project->id_contact,
            'id_sub_entity'  => (int)$project->id_project,
            'type_action'    => 'MODIFICATION NOTE PROJET',
            'date_action'    => date('Y-m-d H:i:s'),
            'details_action' => mb_substr($note, 0, 1000),
        ]);

        Response::ok(['note' => $note]);
    }

    private static function loadAuthorizedProject(array $params): object
    {
        $id = (int)($params['id'] ?? 0);
        if ($id <= 0) {
            Response::invalidField('id', 'Invalid project id');
        }
        $project = Project::findOne(['id_project' => $id]);
        if (!$project) {
            Response::notFound('Project not found');
        }
        $contact = Contact::findOne(['c.id_contact' => (int)$project->id_contact]);
        if (!$contact) {
            Response::notFound('Linked contact not found');
        }
        if (!LegacyAcl::canAccessProject($contact, $id)) {
            Response::forbidden();
        }
        return $project;
    }

    private static function requireCap(string $cap): void
    {
        Caps::require($GLOBALS['currentCaps'] ?? [], $cap);
    }

    /**
     * @return array<int, array{id:int,name:string}>
     */
    private static function resolveTypesDossier(string $csv): array
    {
        $csv = trim($csv);
        if ($csv === '') return [];

        $ids = array_filter(array_map('intval', explode(',', $csv)));
        if (!$ids) return [];

        $list = implode(',', array_map('intval', $ids));
        $res = DbQuery::querySQL("SELECT id_type_ope, name_type_ope, lib_type_ope FROM iso_types_opes WHERE id_type_ope IN ({$list})");
        $out = [];
        if ($res) {
            while ($r = mysqli_fetch_assoc($res)) {
                $out[] = [
                    'id'   => (int)$r['id_type_ope'],
                    'name' => $r['name_type_ope'],
                    'lib'  => $r['lib_type_ope'],
                ];
            }
        }
        return $out;
    }

    /**
     * @return array{id:int,name:string,color:string}|null
     */
    private static function statusByTable(string $table, string $idCol, int $id): ?array
    {
        if ($id <= 0) return null;
        $row = DbQuery::querySimple($table, '*', "{$idCol} = " . $id, true);
        if (!$row) return null;
        return [
            'id'    => (int)$row->{$idCol},
            'name'  => $row->name_status ?? '',
            'color' => $row->color ?? '',
        ];
    }

    /**
     * Sérialise une étape "master" du pipeline projet.
     *
     * @param object|null $row     Résultat de Master::getMasterX().
     * @param string      $kind    'com'|'chantier'|'payment'|'admin'|'facturation'|'ultimate'.
     */
    private static function serializeMaster($row, string $kind): ?array
    {
        if (!$row) return null;
        return [
            'id'    => (int)($row->{"id_master_{$kind}"} ?? 0),
            'name'  => (string)($row->{"name_master_{$kind}"} ?? ''),
            'color' => (string)($row->{"color_master_{$kind}"} ?? ''),
        ];
    }
}
