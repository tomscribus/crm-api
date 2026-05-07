<?php
/**
 * LegacyProjectsApiController - PATCH routes for iso_projects.
 *
 * PATCH /projects/:id/status-com
 * PATCH /projects/:id/status-conf
 * PATCH /projects/:id/recall
 * PATCH /projects/:id/note
 *
 * The GET list/show routes are handled by the new clean ProjectsApiController.
 */

require_once __DIR__ . '/../legacy/LegacyProjectsStore.php';
require_once __DIR__ . '/../legacy/LegacyVerlaineConst.php';
require_once __DIR__ . '/../legacy/LegacyAcl.php';
require_once __DIR__ . '/../domain/Capabilities.php';
require_once __DIR__ . '/../Logger.php';

class LegacyProjectsApiController
{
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

        Project::processNotifStatus((int)$project->id_project, 'id_status_com');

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
        if ($id <= 0) Response::invalidField('id', 'Invalid project id');

        $project = Project::findOne(['id_project' => $id]);
        if (!$project) Response::notFound('Project not found');

        $contact = Contact::findOne(['c.id_contact' => (int)$project->id_contact]);
        if (!$contact) Response::notFound('Linked contact not found');

        if (!LegacyAcl::canAccessProject($contact, $id)) Response::forbidden();

        return $project;
    }

    private static function requireCap(string $cap): void
    {
        Caps::require($GLOBALS['currentCaps'] ?? [], $cap);
    }
}
