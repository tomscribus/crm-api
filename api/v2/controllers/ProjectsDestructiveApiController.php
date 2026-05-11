<?php
/**
 * Actions destructives ou structurelles sur les projets.
 * Toutes gardées par la capability `Caps::PROJECTS_BULK_DELETE`.
 *
 *  POST   /api/v2/projects/bulk/duplicate  { ids:int[] }
 *  POST   /api/v2/projects/bulk/recycle    { ids:int[] }
 *  DELETE /api/v2/projects/bulk            { ids:int[] }
 *
 * Reproduit fidèlement les cases 'duplique-projects', 'recycle-projects', 'delete-projects' de crmajax.php.
 */

require_once __DIR__ . '/../domain/Capabilities.php';

class ProjectsDestructiveApiController
{
    public static function duplicate(): void
    {
        self::guard();
        $currentUser = $GLOBALS['currentUser'];

        $ids = self::ids();
        $ok = 0;
        foreach ($ids as $idProject) {
            Project::dupliqueProject($idProject);
            CrmAction::create([
                'id_crmuser'     => (int)$currentUser->id_crmuser,
                'table_action'   => 'Projects',
                'id_entity'      => $idProject,
                'type_action'    => 'PROJET DUPLIQUE (BULK)',
                'date_action'    => date('Y-m-d H:i:s'),
                'details_action' => '',
            ]);
            $ok++;
        }
        Response::ok(['updated' => $ok]);
    }

    public static function recycle(): void
    {
        self::guard();
        $currentUser = $GLOBALS['currentUser'];

        $ids = self::ids();
        $ok = 0;
        foreach ($ids as $idProject) {
            Project::recycleProject($idProject);
            CrmAction::create([
                'id_crmuser'     => (int)$currentUser->id_crmuser,
                'table_action'   => 'Projects',
                'id_entity'      => $idProject,
                'type_action'    => 'PROJET RECYCLE (BULK)',
                'date_action'    => date('Y-m-d H:i:s'),
                'details_action' => '',
            ]);
            $ok++;
        }
        Response::ok(['updated' => $ok]);
    }

    public static function delete(): void
    {
        self::guard();
        $currentUser = $GLOBALS['currentUser'];

        $ids = self::ids();
        $ok = 0;
        foreach ($ids as $idProject) {
            Project::deleteProjectElements($idProject);
            CrmAction::create([
                'id_crmuser'     => (int)$currentUser->id_crmuser,
                'table_action'   => 'Projects',
                'id_entity'      => $idProject,
                'type_action'    => 'PROJET SUPPRIME (BULK)',
                'date_action'    => date('Y-m-d H:i:s'),
                'details_action' => '',
            ]);
            $ok++;
        }
        Response::ok(['deleted' => $ok]);
    }

    private static function guard(): void
    {
        Caps::require($GLOBALS['currentCaps'] ?? [], Caps::PROJECTS_BULK_DELETE);
    }

    private static function ids(): array
    {
        $body = Request::json();
        Request::require($body, ['ids']);
        $raw = $body['ids'];
        if (!is_array($raw)) Response::invalidField('ids', 'ids must be an array');
        $out = [];
        foreach ($raw as $v) {
            $i = (int)$v;
            if ($i > 0) $out[] = $i;
        }
        if (!$out) Response::invalidField('ids', 'No project selected');
        return array_values(array_unique($out));
    }
}
