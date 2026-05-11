<?php
/**
 * GET /api/v2/projects/:id/activity  -> historique d'actions du projet
 *
 * Source : table legacy `iso_crmaction` (id_entity = id_contact, id_sub_entity = id_project).
 * Les "RDV" et "ENVOI EMAIL" sont déjà tracés via cette table par le CRM existant.
 */

require_once __DIR__ . '/../legacy/LegacyAcl.php';

class ActivityApiController
{
    public static function index(array $params): void
    {
        $id = (int)($params['id'] ?? 0);
        if ($id <= 0) Response::invalidField('id', 'Invalid project id');

        $project = Project::findOne(['id_project' => $id]);
        if (!$project) Response::notFound('Project not found');

        $contact = Contact::findOne(['c.id_contact' => (int)$project->id_contact]);
        if (!$contact || !LegacyAcl::canAccessProject($contact, $id)) {
            Response::forbidden();
        }

        global $db;
        $idContact = (int)$project->id_contact;
        $sql = "SELECT ca.id_crmaction, ca.type_action, ca.date_action, ca.details_action,
                       ca.id_crmuser, u.user_name
                FROM iso_crmaction ca
                LEFT JOIN iso_crmusers u ON u.id_crmuser = ca.id_crmuser
                WHERE ca.id_entity = {$idContact}
                  AND (ca.id_sub_entity = {$id} OR ca.id_sub_entity = 0)
                  AND ca.table_action = 'Contacts'
                ORDER BY ca.date_action DESC, ca.id_crmaction DESC
                LIMIT 200";

        $rows = [];
        $res = $db->query($sql);
        if ($res) {
            while ($r = $res->fetch_assoc()) {
                $rows[] = [
                    'id'            => (int)$r['id_crmaction'],
                    'type'          => (string)$r['type_action'],
                    'date'          => $r['date_action'],
                    'details'       => $r['details_action'] ?? '',
                    'id_crmuser'    => isset($r['id_crmuser']) ? (int)$r['id_crmuser'] : 0,
                    'user_name'     => $r['user_name'] ?? '',
                ];
            }
        }

        Response::ok(['data' => $rows]);
    }
}
