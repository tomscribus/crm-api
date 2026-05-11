<?php
/**
 * LegacyProjectsStore - lit `iso_projects` + jointures CRM pour la liste.
 *
 * → C'est l'ancien `sql/ProjectsListQuery.php` déplacé ici.
 * → Utilise `LegacyAcl` pour l'autorisation (plus de `CrmUser::is*` inline).
 * → Sera remplacé en phase 2 par `domain/ProjectRepositoryD1.php` (TS/D1).
 *
 * Le format de sortie ('rows' / 'total' / pagination) est STABLE et porté
 * tel quel : c'est le contrat consommé par `controllers/ProjectsApiController`
 * et donc par la SPA.
 */

require_once __DIR__ . '/LegacyDb.php';
require_once __DIR__ . '/LegacyAcl.php';

final class LegacyProjectsStore
{
    /** Colonnes triables (clé front => expression SQL réelle). */
    public const SORT_WHITELIST = [
        'id_project'        => 'proj.id_project',
        'date_create'       => 'proj.date_create',
        'date_update'       => 'proj.date_update',
        'date_last_comment' => 'proj.date_last_comment',
        'first_name'        => 'c.first_name',
        'last_name'         => 'c.last_name',
        'tel1'              => 'c.tel1',
        'post_code'         => 'c.post_code',
        'dept'              => 'c.dept',
        'date_next_recall'  => 'proj.date_next_recall',
        'id_status_com'     => 'proj.id_status_com',
        'id_status_conf'    => 'proj.id_status_conf',
        'id_master_ultimate'=> 'proj.id_master_ultimate',
        'type_dossier'      => 'proj.type_dossier',
        'id_crmuser'        => 'proj.id_crmuser',
    ];

    /** Filtres pris en charge. */
    public const FILTER_KEYS = [
        'id_status_com', 'id_status_conf', 'id_master_ultimate', 'type_dossier',
        'id_crmuser', 'id_crmuser_assist', 'id_team', 'post_code', 'dept', 'tel',
        'date_next_recall_from', 'date_next_recall_to',
        'date_create_from', 'date_create_to',
    ];

    /** Recherche globale: colonnes LIKE (téléphones inclus). */
    public const SEARCH_COLS = [
        'c.first_name', 'c.last_name', 'c.email',
        'c.tel1', 'c.tel2',
        'c.adr1', 'c.city', 'c.post_code',
        'c.raison_sociale', 'c.siret', 'c.fonction',
        'proj.id_project', 'proj.id_contact',
    ];

    private object $user;
    /** @var array<string,mixed> */
    private array $params;
    /** @var string[] */
    private array $caps;
    private LegacyDb $db;

    /**
     * @param string[] $caps  capabilities du user (ex: $GLOBALS['currentCaps'])
     */
    public function __construct(object $currentUser, array $params, array $caps = [], ?LegacyDb $db = null)
    {
        $this->user   = $currentUser;
        $this->params = $params;
        $this->caps   = $caps;
        $this->db     = $db ?? LegacyDb::singleton();
    }

    public function execute(): array
    {
        $page    = max(1, (int)($this->params['page'] ?? 1));
        $perPage = max(1, min(200, (int)($this->params['perPage'] ?? 50)));
        $offset  = ($page - 1) * $perPage;

        $sortKey = (string)($this->params['sort'] ?? 'id_project');
        $sortKey = isset(self::SORT_WHITELIST[$sortKey]) ? $sortKey : 'id_project';
        $sortCol = self::SORT_WHITELIST[$sortKey];
        $order   = strtolower((string)($this->params['order'] ?? 'desc')) === 'asc' ? 'ASC' : 'DESC';

        $where    = $this->buildWhere();
        $needsRdv = LegacyAcl::projectsNeedsRdvJoin($this->user);

        $select = "
            proj.id_project,
            proj.id_contact,
            proj.id_status_com,
            proj.id_status_conf,
            proj.id_master_ultimate,
            proj.type_dossier,
            proj.date_create,
            proj.date_update,
            proj.date_next_recall,
            proj.date_last_comment,
            proj.status_cee,
            proj.status_mpr,
            proj.status_pose,
            proj.status_dpm,
            proj.status_consuel,
            proj.status_enedis,
            proj.status_paiement,
            proj.status_financement,
            c.first_name,
            c.last_name,
            c.tel1,
            c.tel2,
            c.email,
            c.post_code,
            c.city,
            c.dept,
            stcom.name_status_com,
            stcom.color_status_com,
            stconf.name_status_conf,
            stconf.color_status_conf,
            mu.name_master_ultimate,
            mu.color_master_ultimate,
            stcee.name_status   AS name_status_cee,    stcee.color   AS color_cee,
            stmpr.name_status   AS name_status_mpr,    stmpr.color   AS color_mpr,
            stpose.name_status  AS name_status_pose,   stpose.color  AS color_pose,
            stmair.name_status  AS name_status_mairie, stmair.color  AS color_mairie,
            stcons.name_status  AS name_status_consuel,stcons.color  AS color_consuel,
            stene.name_status   AS name_status_enedis, stene.color   AS color_enedis,
            stpay.name_status   AS name_status_paiement,stpay.color  AS color_paiement,
            stfin.name_status   AS name_status_financement, stfin.color AS color_financement,
            u.user_name AS user_name_com,
            u.id_crmuser AS id_crmuser_com,
            u.id_team    AS id_team_com,
            tm.name_team AS name_team_com,
            proj.id_affiliate,
            affag.name_agency,
            affag.date_open_agency,
            EXISTS(SELECT 1 FROM iso_contacts_docs cd WHERE cd.id_project = proj.id_project) AS has_docs,
            EXISTS(SELECT 1 FROM iso_rdv rd WHERE rd.id_project = proj.id_project) AS has_rdv
        ";

        $sql = "
            SELECT {$select}
            FROM iso_projects proj
            STRAIGHT_JOIN iso_contacts c ON c.id_contact = proj.id_contact
            LEFT JOIN iso_crmusers u ON u.id_crmuser = proj.id_crmuser
            LEFT JOIN iso_crmusers u2 ON u2.id_crmuser = proj.id_crmuser_assist
            LEFT JOIN iso_teams tm ON tm.id_team = u.id_team
            LEFT JOIN iso_status_com stcom ON stcom.id_status_com = proj.id_status_com
            LEFT JOIN iso_status_conf stconf ON stconf.id_status_conf = proj.id_status_conf
            LEFT JOIN iso_masters_ultimate mu ON mu.id_master_ultimate = proj.id_master_ultimate
            LEFT JOIN iso_status_cee         stcee  ON stcee.id_status_cee         = proj.status_cee
            LEFT JOIN iso_status_mpr         stmpr  ON stmpr.id_status_mpr         = proj.status_mpr
            LEFT JOIN iso_status_pose        stpose ON stpose.id_status_pose       = proj.status_pose
            LEFT JOIN iso_status_mairie      stmair ON stmair.id_status_mairie     = proj.status_dpm
            LEFT JOIN iso_status_consuel     stcons ON stcons.id_status_consuel    = proj.status_consuel
            LEFT JOIN iso_status_enedis      stene  ON stene.id_status_enedis      = proj.status_enedis
            LEFT JOIN iso_status_paiement    stpay  ON stpay.id_status_paiement    = proj.status_paiement
            LEFT JOIN iso_status_financement stfin  ON stfin.id_status_finance     = proj.status_financement
            LEFT JOIN iso_installators inst ON inst.id_installator = proj.id_installator
            LEFT JOIN iso_installators instsav ON instsav.id_installator = proj.id_installator_sav
            LEFT JOIN iso_affiliates_agencies affag ON proj.id_affiliate = affag.id_affiliate
            " . ($needsRdv ? "LEFT JOIN iso_rdv r ON r.id_project = proj.id_project" : "") . "
            WHERE {$where}
            " . ($needsRdv ? "GROUP BY proj.id_project" : "") . "
            ORDER BY {$sortCol} {$order}
            LIMIT {$offset}, {$perPage}
        ";

        $countSql = "
            SELECT COUNT(DISTINCT proj.id_project) AS tot
            FROM iso_projects proj
            STRAIGHT_JOIN iso_contacts c ON c.id_contact = proj.id_contact
            LEFT JOIN iso_crmusers u ON u.id_crmuser = proj.id_crmuser
            LEFT JOIN iso_crmusers u2 ON u2.id_crmuser = proj.id_crmuser_assist
            LEFT JOIN iso_installators inst ON inst.id_installator = proj.id_installator
            LEFT JOIN iso_installators instsav ON instsav.id_installator = proj.id_installator_sav
            LEFT JOIN iso_affiliates_agencies affag ON proj.id_affiliate = affag.id_affiliate
            " . ($needsRdv ? "LEFT JOIN iso_rdv r ON r.id_project = proj.id_project" : "") . "
            WHERE {$where}
        ";

        $rows = [];
        foreach ($this->db->fetchAll($sql) as $r) {
            $rows[] = $this->shapeRow($r);
        }

        $totalRow = $this->db->fetchOne($countSql);
        $total = (int)($totalRow['tot'] ?? 0);

        return [
            'rows'    => $rows,
            'total'   => $total,
            'page'    => $page,
            'perPage' => $perPage,
            'sort'    => $sortKey,
            'order'   => strtolower($order),
        ];
    }

    private function shapeRow(array $r): array
    {
        return [
            'id_project'       => (int)$r['id_project'],
            'id_contact'       => (int)$r['id_contact'],
            'first_name'       => $r['first_name'] ?? '',
            'last_name'        => $r['last_name'] ?? '',
            'tel1'             => $r['tel1'] ?? '',
            'tel2'             => $r['tel2'] ?? '',
            'email'            => $r['email'] ?? '',
            'post_code'        => $r['post_code'] ?? '',
            'city'             => $r['city'] ?? '',
            'dept'             => $r['dept'] ?? '',
            'type_dossier'     => $r['type_dossier'] ?? '',
            'date_create'      => $r['date_create'] ?? null,
            'date_update'      => $r['date_update'] ?? null,
            'date_next_recall' => $r['date_next_recall'] ?? null,
            'date_last_comment'=> $r['date_last_comment'] ?? null,
            'status_com'       => self::pill($r['id_status_com'], $r['name_status_com'] ?? '', $r['color_status_com'] ?? ''),
            'status_conf'      => self::pill($r['id_status_conf'], $r['name_status_conf'] ?? '', $r['color_status_conf'] ?? ''),
            'master_ultimate'  => self::pill($r['id_master_ultimate'], $r['name_master_ultimate'] ?? '', $r['color_master_ultimate'] ?? ''),
            'metiers' => [
                'cee'         => self::pill($r['status_cee'],         $r['name_status_cee']         ?? '', $r['color_cee']         ?? ''),
                'mpr'         => self::pill($r['status_mpr'],         $r['name_status_mpr']         ?? '', $r['color_mpr']         ?? ''),
                'pose'        => self::pill($r['status_pose'],        $r['name_status_pose']        ?? '', $r['color_pose']        ?? ''),
                'mairie'      => self::pill($r['status_dpm'],         $r['name_status_mairie']      ?? '', $r['color_mairie']      ?? ''),
                'consuel'     => self::pill($r['status_consuel'],     $r['name_status_consuel']     ?? '', $r['color_consuel']     ?? ''),
                'enedis'      => self::pill($r['status_enedis'],      $r['name_status_enedis']      ?? '', $r['color_enedis']      ?? ''),
                'paiement'    => self::pill($r['status_paiement'],    $r['name_status_paiement']    ?? '', $r['color_paiement']    ?? ''),
                'financement' => self::pill($r['status_financement'], $r['name_status_financement'] ?? '', $r['color_financement'] ?? ''),
            ],
            'commercial' => [
                'id'        => $r['id_crmuser_com'] !== null ? (int)$r['id_crmuser_com'] : null,
                'name'      => $r['user_name_com'] ?? '',
                'id_team'   => $r['id_team_com'] !== null ? (int)$r['id_team_com'] : null,
                'team_name' => $r['name_team_com'] ?? '',
            ],
            'flags' => [
                'has_comments' => !empty($r['date_last_comment']),
                'has_recall'   => !empty($r['date_next_recall']),
                'has_docs'     => (int)($r['has_docs'] ?? 0) > 0,
                'has_rdv'      => (int)($r['has_rdv'] ?? 0) > 0,
                'agency_zone'  => self::agencyZone($r),
            ],
        ];
    }

    private static function agencyZone(array $r): ?array
    {
        if ((int)($r['id_affiliate'] ?? 0) <= 0) return null;
        $name = (string)($r['name_agency'] ?? '');
        if ($name === '') return null;
        return [
            'name'      => $name,
            'date_open' => $r['date_open_agency'] ?? null,
        ];
    }

    private static function pill($id, string $name, string $color): ?array
    {
        if ($id === null || $id === '' || (int)$id <= 0) {
            return null;
        }
        return ['id' => (int)$id, 'name' => $name, 'color' => $color];
    }

    private function buildWhere(): string
    {
        $clauses = ['TRUE'];
        $clauses[] = LegacyAcl::projectsWhere($this->user, $this->caps);

        $f = $this->params['filters'] ?? [];

        foreach ([
            'id_status_com'      => 'proj.id_status_com',
            'id_status_conf'     => 'proj.id_status_conf',
            'id_master_ultimate' => 'proj.id_master_ultimate',
            'id_crmuser'         => 'proj.id_crmuser',
            'id_crmuser_assist'  => 'proj.id_crmuser_assist',
            'id_team'            => 'u.id_team',
            'dept'               => 'c.dept',
        ] as $key => $col) {
            if (!empty($f[$key])) {
                $ids = $this->intList((array)$f[$key]);
                if ($ids !== '') {
                    $clauses[] = "{$col} IN ({$ids})";
                }
            }
        }

        if (!empty($f['type_dossier'])) {
            $ids = $this->intList((array)$f['type_dossier']);
            if ($ids !== '') {
                $parts = [];
                foreach (explode(',', $ids) as $id) {
                    $id = (int)trim($id);
                    $parts[] = "FIND_IN_SET({$id}, proj.type_dossier)";
                }
                $clauses[] = '(' . implode(' OR ', $parts) . ')';
            }
        }

        if (!empty($f['post_code'])) {
            $clauses[] = "c.post_code LIKE '" . $this->db->escapeLike((string)$f['post_code']) . "%'";
        }

        if (!empty($f['tel'])) {
            $tel = preg_replace('/[^0-9+]/', '', (string)$f['tel']);
            if ($tel !== '') {
                $like = $this->db->escapeLike($tel);
                $clauses[] = "(c.tel1 LIKE '%{$like}%' OR c.tel2 LIKE '%{$like}%')";
            }
        }

        if (!empty($f['date_next_recall_from'])) {
            $d = $this->isoDate((string)$f['date_next_recall_from']);
            if ($d) $clauses[] = "proj.date_next_recall >= '{$d} 00:00:00'";
        }
        if (!empty($f['date_next_recall_to'])) {
            $d = $this->isoDate((string)$f['date_next_recall_to']);
            if ($d) $clauses[] = "proj.date_next_recall <= '{$d} 23:59:59'";
        }
        if (!empty($f['date_create_from'])) {
            $d = $this->isoDate((string)$f['date_create_from']);
            if ($d) $clauses[] = "proj.date_create >= '{$d} 00:00:00'";
        }
        if (!empty($f['date_create_to'])) {
            $d = $this->isoDate((string)$f['date_create_to']);
            if ($d) $clauses[] = "proj.date_create <= '{$d} 23:59:59'";
        }

        $q = trim((string)($this->params['q'] ?? ''));
        if ($q !== '') {
            $like = $this->db->escapeLike($q);
            $parts = [];
            foreach (self::SEARCH_COLS as $col) {
                $parts[] = "{$col} LIKE '%{$like}%'";
            }
            $clauses[] = '(' . implode(' OR ', $parts) . ')';
        }

        return implode(' AND ', $clauses);
    }

    private function intList(array $v): string
    {
        $ids = [];
        foreach ($v as $x) {
            if (is_numeric($x)) {
                $ids[] = (int)$x;
            }
        }
        return implode(',', $ids);
    }

    private function isoDate(string $v): ?string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
            return $v;
        }
        if (preg_match('#^(\d{2})/(\d{2})/(\d{4})$#', $v, $m)) {
            return "{$m[3]}-{$m[2]}-{$m[1]}";
        }
        return null;
    }
}
