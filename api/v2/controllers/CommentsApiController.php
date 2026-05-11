<?php
/**
 * GET /api/v2/projects/:id/comments  - liste des commentaires d'un projet
 * POST /api/v2/projects/:id/comments - ajoute un commentaire
 */

require_once __DIR__ . '/../legacy/LegacyAcl.php';

class CommentsApiController
{
    public static function index(array $params): void
    {
        $project = self::loadAuthorizedProject($params);

        $rows = Comment::getBy([
            'c.id_contact' => (int)$project->id_contact,
            'id_project'   => (int)$project->id_project,
        ]);

        $out = [];
        if ($rows) {
            foreach ($rows as $r) {
                $out[] = [
                    'id_comment'    => (int)$r['id_comment'],
                    'date_comment'  => $r['date_comment'] ?? null,
                    'date_recall'   => $r['date_recall'] ?? null,
                    'text_comment'  => $r['text_comment'] ?? '',
                    'custom_msg'    => $r['custom_msg'] ?? '',
                    'type_comment'  => isset($r['type_comment']) ? (int)$r['type_comment'] : 0,
                    'is_read'       => isset($r['is_read']) ? (int)$r['is_read'] : 0,
                    'user_name'     => $r['user_name'] ?? '',
                    'id_user_comment'   => isset($r['id_user_comment']) ? (int)$r['id_user_comment'] : 0,
                    'id_user_recipient' => isset($r['id_user_recipient']) ? (int)$r['id_user_recipient'] : 0,
                ];
            }
        }

        Response::ok(['data' => $out]);
    }

    public static function create(array $params): void
    {
        /** @var object $currentUser */
        $currentUser = $GLOBALS['currentUser'];

        $project = self::loadAuthorizedProject($params);
        $body = Request::json();
        Request::require($body, ['comment']);

        $text = trim((string)$body['comment']);
        if ($text === '') {
            Response::invalidField('comment', 'Comment is empty');
        }

        $textWithUser = $currentUser->user_name . ' : ' . $text;

        $idComment = Comment::create([
            'id_contact'      => (int)$project->id_contact,
            'id_project'      => (int)$project->id_project,
            'date_comment'    => date('Y-m-d H:i:s'),
            'text_comment'    => $textWithUser,
            'id_user_comment' => (int)$currentUser->id_crmuser,
        ]);

        if (!$idComment) {
            Response::serverError('Failed to create comment');
        }

        Contact::update(['date_update' => date('Y-m-d H:i:s')], ['id_contact' => (int)$project->id_contact]);
        Project::update(
            ['date_update' => date('Y-m-d H:i:s'), 'date_last_comment' => date('Y-m-d H:i:s')],
            ['id_project' => (int)$project->id_project]
        );

        CrmAction::create([
            'id_crmuser'     => (int)$currentUser->id_crmuser,
            'table_action'   => 'Contacts',
            'id_entity'      => (int)$project->id_contact,
            'id_sub_entity'  => (int)$project->id_project,
            'type_action'    => 'AJOUT COMMENTAIRE',
            'date_action'    => date('Y-m-d H:i:s'),
            'details_action' => $text,
        ]);

        Response::ok([
            'id_comment'   => (int)$idComment,
            'text_comment' => $textWithUser,
            'date_comment' => date('Y-m-d H:i:s'),
            'user_name'    => $currentUser->user_name,
        ]);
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
}
