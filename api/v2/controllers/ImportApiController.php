<?php
/**
 * Import XLSX en 2 étapes (refonte propre des cases 'import-ct' et 'import-cols' de crmajax.php).
 *
 *  POST /api/v2/projects/import/preview   (multipart, file)
 *      → upload XLSX, retourne { columns: [{idx, header}], sample: string[][] (max 8 lignes), available_fields: { key: label } }
 *      → stocke le fichier sous private_uploads/IMPCT_v2_<id_user>.xlsx
 *
 *  POST /api/v2/projects/import/process   (json)
 *      body: { mapping: { "0": "first_name", "1": "tel1", ... } }
 *      → applique l'import en réutilisant 100% de la logique legacy
 */

require_once __DIR__ . '/../domain/Capabilities.php';

class ImportApiController
{
    public static function preview(): void
    {
        self::guard();
        global $template;
        /** @var object $currentUser */
        $currentUser = $GLOBALS['currentUser'];

        if (empty($_FILES['file']['tmp_name']) || !is_uploaded_file($_FILES['file']['tmp_name'])) {
            Response::invalidField('file', 'No file uploaded');
        }

        $ext = strtolower(pathinfo($_FILES['file']['name'], PATHINFO_EXTENSION));
        if ($ext !== 'xlsx' && $ext !== 'xls') {
            Response::invalidField('file', 'Unsupported file extension (XLS or XLSX expected)');
        }

        $dirup = $template['url_private_uploads_inc'];
        $stored = $dirup . self::filenameFor($currentUser);
        if (!@move_uploaded_file($_FILES['file']['tmp_name'], $stored)) {
            Response::serverError('Failed to store uploaded file');
        }

        require_once dirname(__DIR__, 3) . '/crm/lib/excel/PHPExcel.php';

        @ini_set('memory_limit', '1024M');
        $book = PHPExcel_IOFactory::load($stored);
        $sheet = $book->getActiveSheet();
        $highestRow    = $sheet->getHighestRow();
        $highestCol    = $sheet->getHighestColumn();
        $highestColIdx = PHPExcel_Cell::columnIndexFromString($highestCol);

        $columns = [];
        for ($c = 0; $c < $highestColIdx; $c++) {
            $columns[] = [
                'idx'    => $c,
                'header' => trim((string)$sheet->getCellByColumnAndRow($c, 1)->getValue()),
            ];
        }

        $sample = [];
        $sampleRows = min(8, $highestRow - 1);
        for ($r = 2; $r <= 1 + $sampleRows; $r++) {
            $row = [];
            for ($c = 0; $c < $highestColIdx; $c++) {
                $row[] = trim((string)$sheet->getCellByColumnAndRow($c, $r)->getValue());
            }
            $sample[] = $row;
        }

        Response::ok([
            'columns'          => $columns,
            'sample'           => $sample,
            'total_rows'       => max(0, $highestRow - 1),
            'available_fields' => Contact::$importableFields + [
                'type_dossier'   => 'Case type (project)',
                'type_chauffage' => 'Heating type (project)',
                'id_vendor'      => 'Vendor (project)',
                'id_crmuser'     => 'Sales rep (project, by email/login)',
                'campain'        => 'Campaign (project)',
                'note'           => 'Note (comment)',
            ],
        ]);
    }

    public static function process(): void
    {
        self::guard();
        global $template;
        /** @var object $currentUser */
        $currentUser = $GLOBALS['currentUser'];

        $body = Request::json();
        Request::require($body, ['mapping']);
        $mapping = is_array($body['mapping']) ? $body['mapping'] : [];

        $dirup = $template['url_private_uploads_inc'];
        $stored = $dirup . self::filenameFor($currentUser);
        if (!is_file($stored)) {
            Response::error(409, 'NO_PREVIEW', 'No file uploaded. Call /projects/import/preview first.');
        }

        require_once dirname(__DIR__, 3) . '/crm/lib/excel/PHPExcel.php';
        @ini_set('memory_limit', '1024M');
        @ini_set('max_execution_time', '0');

        $book = PHPExcel_IOFactory::load($stored);
        $sheet = $book->getActiveSheet();
        $highestRow    = $sheet->getHighestRow();
        $highestCol    = $sheet->getHighestColumn();
        $highestColIdx = PHPExcel_Cell::columnIndexFromString($highestCol);

        $arrColsProj = ['type_dossier', 'type_chauffage', 'id_vendor', 'id_crmuser', 'campain'];
        $arrColsExc  = ['note'];

        $nbImp = 0;
        $log   = '';

        for ($row = 2; $row <= $highestRow; $row++) {
            $arr = [];
            $arrProj = [];
            $note = '';
            $arrTypeDos = $arrSubDos = [];

            for ($col = 0; $col < $highestColIdx; $col++) {
                $val = trim((string)$sheet->getCellByColumnAndRow($col, $row)->getValue());
                $field = $mapping[(string)$col] ?? '0';
                if ($field === '0' || $field === '' || $field === null) continue;

                if (!in_array($field, $arrColsExc, true) && !in_array($field, $arrColsProj, true)) {
                    if ($field === 'date_create') {
                        $val = (substr($val, 0, 1) === "'") ? substr($val, 1) : $val;
                        $dt = strpos($val, '/') !== false
                            ? Tool::dmYHistoYmdHis($val)
                            : (strtotime($val) ? date('Y-m-d H:i:s', strtotime($val)) : '');
                        if ($dt === '' && is_numeric($val)) {
                            $val = date('Y-m-d', PHPExcel_Shared_Date::ExcelToPHP($val));
                        } else {
                            $val = $dt;
                        }
                    } elseif ($field === 'tel1' || $field === 'tel2') {
                        $val = Tool::formatPhoneNumber($val);
                    }
                    $arr[$field] = $val;
                } elseif ($field === 'note') {
                    $note = $val;
                } elseif (in_array($field, $arrColsProj, true)) {
                    if ($field === 'type_chauffage') {
                        $val = str_replace(' ', ',', trim(str_replace('|', ' ', $val)));
                        $arrProj['type_chauf'] = $val;
                    } elseif ($field === 'type_dossier') {
                        Setting::get_correspondance_typedos($val, $arrTypeDos, $arrSubDos);
                        $arrProj['type_sub_dossier'] = $arrSubDos ? implode(',', array_unique($arrSubDos)) : '';
                        $arrProj['type_dossier']     = $arrTypeDos ? implode(',', array_unique($arrTypeDos)) : '';
                    } elseif ($field === 'id_crmuser' || $field === 'id_crmuser_assist') {
                        $usr = CrmUser::findOne(['email' => $val]);
                        if (!$usr) $usr = CrmUser::findOne(['user_name' => $val]);
                        $arrProj[$field] = $usr ? (int)$usr->id_crmuser : 0;
                    } else {
                        $arrProj[$field] = $val;
                    }
                }
            }

            if (!isset($arr['date_create']) || !$arr['date_create']) {
                $arr['date_create'] = date('Y-m-d H:i');
            }
            $arr['codekey'] = substr(str_shuffle('0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ'), 0, 8);

            $campain = false;
            if (!empty($arrProj['campain'])) {
                $campain = Setting::getCampain(['name_campain' => $arrProj['campain']]);
            }

            // Liaison affilié si CP/INSEE renseigné
            if ((isset($arr['post_code']) && $arr['post_code'] !== '') || (isset($arr['code_insee']) && $arr['code_insee'] !== '')) {
                if (!empty($arr['post_code'])) {
                    $arr['dept'] = substr($arr['post_code'], 0, 2);
                }
                $idAff = Setting::getAffiliateByZone(trim((string)($arr['post_code'] ?? '')), trim((string)($arr['code_insee'] ?? '')));
                $arrProj['id_affiliate'] = $idAff;

                $affiliate = Affiliate::findOne(['id_affiliate' => $idAff]);
                if ($affiliate) {
                    $agency = AffiliateAgency::findOne(['id_affiliate' => $idAff]);
                    $canOpe = !$agency || $agency->type_ope === '' || array_intersect($arrTypeDos, explode(',', (string)$agency->type_ope));

                    if ($agency && $agency->attribution_auto > 0 && $agency->id_crmuser > 0 && $canOpe) {
                        if ($campain && $campain->rights_affiliates === '1') {
                            if (!in_array(3, $arrSubDos, true)) {
                                $arrProj['id_crmuser'] = (int)$agency->id_crmuser;
                            }
                        }
                    }
                }
            }

            // Création contact + projet (mêmes règles que le legacy)
            if (!empty($arr['tel1']) && (int)$arr['tel1'] !== 0) {
                $existProjContact = false;
                $doublonDos = Project::getDoublonsTypeDos($arr, $arrTypeDos, true);
                if (!$doublonDos) {
                    $existProjContact = Project::findDoublonTel($arr['tel1'] ?? '', $arr['tel2'] ?? '');
                }

                if ($doublonDos) {
                    $log .= 'Ligne ' . $row . ' - Doublon type dossier<br>';
                    continue;
                }

                if ($existProjContact) {
                    $idContact = (int)$existProjContact->id_contact;
                } elseif ($idContact = Contact::create($arr)) {
                    CrmAction::create([
                        'id_crmuser'     => (int)$currentUser->id_crmuser,
                        'table_action'   => 'Contacts',
                        'id_entity'      => (int)$idContact,
                        'type_action'    => 'CREATION (IMPORT XLSX V2)',
                        'date_action'    => date('Y-m-d H:i:s'),
                        'details_action' => Tool::arrayToStr($arr),
                    ]);
                } else {
                    $log .= 'Ligne ' . $row . ' - Erreur insertion contact<br>';
                    continue;
                }

                $arrProj['id_contact']    = (int)$idContact;
                $arrProj['date_create']   = $arr['date_create'] ?? date('Y-m-d H:i:s');
                $arrProj['id_status_com'] = 1;

                if ($idproj = Project::create($arrProj)) {
                    Contact::updateNbProjects((int)$arrProj['id_contact']);
                    $nbImp++;

                    CrmAction::create([
                        'id_crmuser'     => (int)$currentUser->id_crmuser,
                        'table_action'   => 'Contacts',
                        'id_entity'      => (int)$idContact,
                        'id_sub_entity'  => (int)$idproj,
                        'type_action'    => 'CREATION PROJET (IMPORT XLSX V2)',
                        'date_action'    => date('Y-m-d H:i:s'),
                        'details_action' => Tool::arrayToStr($arrProj),
                    ]);

                    if (isset($arrProj['type_dossier'])) {
                        Prestation::createAutoDevisLED((int)$idproj, (int)$idContact, (string)$arrProj['type_dossier']);
                    }

                    Master::updateMasters(
                        (int)$idproj, 1, '', '', '', '', '',
                        ['from_status' => 'Commercial', 'id_status' => 1, 'name_status' => 'Nouveau prospect']
                    );

                    if ($note !== '') {
                        Comment::create([
                            'id_contact'   => (int)$idContact,
                            'id_project'   => (int)$idproj,
                            'date_comment' => $arr['date_create'] ?? date('Y-m-d H:i:s'),
                            'text_comment' => $note,
                        ]);
                    }
                }
            } else {
                $log .= 'Ligne ' . $row . ' - tel1 manquant<br>';
            }
        }

        @unlink($stored);

        if ($nbImp > 0) {
            $log .= 'Fin de l\'importation : ' . $nbImp . ' projets créés.<br>';
        }

        Response::ok(['imported' => $nbImp, 'log' => $log]);
    }

    private static function guard(): void
    {
        Caps::require($GLOBALS['currentCaps'] ?? [], Caps::PROJECTS_IMPORT);
    }

    private static function filenameFor(object $u): string
    {
        return 'IMPCT_v2_' . (int)$u->id_crmuser . '.xlsx';
    }
}
