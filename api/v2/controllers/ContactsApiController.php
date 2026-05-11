<?php
/**
 * GET /api/v2/contacts/:id - fiche contact + projets liés.
 */

class ContactsApiController
{
    public static function show(array $params): void
    {
        /** @var object $currentUser */
        $currentUser = $GLOBALS['currentUser'];

        $id = (int)($params['id'] ?? 0);
        if ($id <= 0) {
            Response::invalidField('id', 'Invalid contact id');
        }

        $ct = Contact::findOne(['c.id_contact' => $id]);
        if (!$ct) {
            Response::notFound('Contact not found');
        }

        if (!Contact::checkRight($ct)) {
            Response::forbidden();
        }

        $projects = DbQuery::QuerySQL(
            'SELECT id_project, name_project, type_dossier, date_create, id_status_com, id_master_ultimate
             FROM iso_projects
             WHERE id_contact = ' . $id . '
             ORDER BY date_create DESC'
        );

        $projList = [];
        if ($projects) {
            while ($p = mysqli_fetch_assoc($projects)) {
                $projList[] = [
                    'id_project'        => (int)$p['id_project'],
                    'name_project'      => $p['name_project'] ?? '',
                    'type_dossier'      => $p['type_dossier'] ?? '',
                    'date_create'       => $p['date_create'] ?? null,
                    'id_status_com'     => $p['id_status_com'] !== null ? (int)$p['id_status_com'] : null,
                    'id_master_ultimate'=> $p['id_master_ultimate'] !== null ? (int)$p['id_master_ultimate'] : null,
                ];
            }
        }

        Response::ok([
            'contact' => self::shapeContact($ct),
            'projects' => $projList,
        ]);
    }

    private static function shapeContact(object $ct): array
    {
        return [
            'id_contact'       => (int)$ct->id_contact,
            'title'            => $ct->title ?? '',
            'first_name'       => $ct->first_name ?? '',
            'last_name'        => $ct->last_name ?? '',
            'raison_sociale'   => $ct->raison_sociale ?? '',
            'siret'            => $ct->siret ?? '',
            'fonction'         => $ct->fonction ?? '',
            'first_name_sig'   => $ct->first_name_sig ?? '',
            'last_name_sig'    => $ct->last_name_sig ?? '',
            'fonction_sig'     => $ct->fonction_sig ?? '',
            'tel1'             => $ct->tel1 ?? '',
            'tel2'             => $ct->tel2 ?? '',
            'email'            => $ct->email ?? '',
            'adr1'             => $ct->adr1 ?? '',
            'adr2'             => $ct->adr2 ?? '',
            'post_code'        => $ct->post_code ?? '',
            'city'             => $ct->city ?? '',
            'dept'             => $ct->dept ?? '',
            'code_insee'       => $ct->code_insee ?? '',
            'cadastre'         => $ct->cadastre ?? '',
            'altitude'         => $ct->altitude ?? '',
            'geolat'           => $ct->geolat ?? '',
            'geolng'           => $ct->geolng ?? '',
            'date_create'      => $ct->date_create ?? null,
            'date_update'      => $ct->date_update ?? null,
            'duplicate_to'     => isset($ct->duplicate_to) ? (int)$ct->duplicate_to : 0,
            'duplicate_from'   => isset($ct->duplicate_from) ? (int)$ct->duplicate_from : 0,
        ];
    }
}
