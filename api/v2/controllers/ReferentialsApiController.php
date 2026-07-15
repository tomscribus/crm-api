<?php
/**
 * GET /api/v2/ref/* - listes de référentiels (statuts, types, utilisateurs...).
 */

require_once __DIR__ . '/../legacy/LegacyCrmUsersStore.php';
require_once __DIR__ . '/../legacy/LegacyDb.php';
require_once __DIR__ . '/../Cacheable.php';

class ReferentialsApiController
{
    public static function statusCom(): void
    {
        $rows = Setting::getAllStatusCom('', 'corresp_master_com ASC');
        $out = [];
        if ($rows) {
            foreach ($rows as $r) {
                $out[] = [
                    'id'           => (int)$r['id_status_com'],
                    'name'         => $r['name_status_com'],
                    'color'        => $r['color_status_com'] ?? '',
                    'need_reason'  => (bool)($r['need_reason'] ?? false),
                ];
            }
        }
        Cacheable::respond(['data' => $out], 60);
    }

    public static function typesDossier(): void
    {
        $rows = Setting::getTypesOpes(['to_display' => 1]);
        $out = [];
        if ($rows && $rows->num_rows > 0) {
            foreach ($rows as $r) {
                $out[] = [
                    'id'   => (int)$r['id_type_ope'],
                    'name' => $r['name_type_ope'],
                    'lib'  => $r['lib_type_ope'],
                ];
            }
        }
        Cacheable::respond(['data' => $out], 60);
    }

    public static function crmusers(): void
    {
        /** @var object $currentUser */
        $currentUser = $GLOBALS['currentUser'];
        $role  = strtolower((string)($_GET['role'] ?? ''));
        $where = LegacyCrmUsersStore::listWhere($currentUser, $role);
        $rows  = CrmUser::getAllSimple($where === '1=1' ? '' : $where);

        // Une seule passe : matérialise les lignes (getAllSimple peut être un
        // itérable, pas un array) et collecte les id_crmuser.
        $list = [];
        $ids  = [];
        if ($rows) {
            foreach ($rows as $r) {
                $list[] = $r;
                $ids[]  = (int)$r['id_crmuser'];
            }
        }

        // id_affiliate de chaque crmuser (via sa team) — nécessaire pour générer
        // les relevés affiliés (le feed affilié est keyé sur id_affiliate).
        // Best-effort : si l'enrichissement échoue, on renvoie quand même la liste
        // (id_affiliate = 0), pour ne jamais casser /ref/crmusers.
        // owned_affiliate_id : l'affiliate dont CE crmuser est le propriétaire
        // (iso_affiliates_agencies.id_crmuser) → c'est LUI seul qui touche le
        // zone/lead de l'agence, sur l'affiliate qu'il possède (pas celui de sa
        // team, qui peut différer). 0 s'il n'est propriétaire d'aucune agence.
        $affMap   = [];
        $ownedMap = [];
        if ($ids) {
            try {
                $inList = implode(',', $ids);
                foreach (LegacyDb::singleton()->fetchAll(
                    "SELECT cu.id_crmuser,
                            COALESCE(t.id_affiliate, 0) AS id_affiliate,
                            COALESCE((SELECT ag.id_affiliate FROM iso_affiliates_agencies ag
                                      WHERE ag.id_crmuser = cu.id_crmuser LIMIT 1), 0) AS owned_affiliate
                     FROM iso_crmusers cu
                     LEFT JOIN iso_teams t ON t.id_team = cu.id_team
                     WHERE cu.id_crmuser IN ({$inList})"
                ) as $a) {
                    $affMap[(int)$a['id_crmuser']]   = (int)$a['id_affiliate'];
                    $ownedMap[(int)$a['id_crmuser']] = (int)$a['owned_affiliate'];
                }
            } catch (\Throwable $e) {
                $affMap   = [];
                $ownedMap = [];
            }
        }

        $out = [];
        foreach ($list as $r) {
            $id = (int)$r['id_crmuser'];
            $out[] = [
                'id'                => $id,
                'user_name'         => $r['user_name'],
                'id_profil'         => (int)$r['id_profil'],
                'id_affiliate'      => $affMap[$id] ?? 0,
                'owned_affiliate_id' => $ownedMap[$id] ?? 0,
            ];
        }
        Response::ok(['data' => $out]);
    }

    /**
     * GET /api/v2/ref/managers
     * Liste des MANAGERS (team leaders) + leur périmètre (crmusers gérés), pour la bannière
     * d'impersonation de fee-manager. Colonnes de iso_crmusers_managers : id_manager, id_crmuser.
     * @return void
     */
    public static function managers(): void
    {
        $out = [];
        try {
            foreach (LegacyDb::singleton()->fetchAll(
                "SELECT m.id_manager AS id_crmuser, cu.user_name,
                        GROUP_CONCAT(m.id_crmuser) AS managed
                 FROM iso_crmusers_managers m
                 JOIN iso_crmusers cu ON cu.id_crmuser = m.id_manager AND cu.is_inactive = 0
                 GROUP BY m.id_manager, cu.user_name"
            ) as $r) {
                $managed = array_values(array_filter(array_map('intval', explode(',', (string)($r['managed'] ?? '')))));
                $out[] = [
                    'id_crmuser'       => (int)$r['id_crmuser'],
                    'user_name'        => (string)$r['user_name'],
                    'managed_crmusers' => $managed,
                ];
            }
        } catch (\Throwable $e) {
            $out = [];   // best-effort : jamais casser la bannière si la table/colonnes diffèrent
        }
        Response::ok(['data' => $out]);
    }

    /**
     * GET /api/v2/ref/status/:family
     * family ∈ cee|mpr|pose|mairie|consuel|enedis|paiement|financement|conformite|controle|conf|prev
     */
    public static function campains(): void
    {
        $rows = Setting::getCampains('');
        $out = [];
        if ($rows) {
            foreach ($rows as $r) {
                $out[] = [
                    'id'   => isset($r['id_campain']) ? (int)$r['id_campain'] : 0,
                    'name' => $r['name_campain'] ?? '',
                ];
            }
        }
        Cacheable::respond(['data' => $out], 60);
    }

    public static function vendors(): void
    {
        $rows = Vendor::getAll();
        $out = [];
        if ($rows) {
            foreach ($rows as $r) {
                $out[] = [
                    'id'   => (int)$r['id_vendor'],
                    'name' => $r['name_vendor'] ?? '',
                ];
            }
        }
        Cacheable::respond(['data' => $out], 60);
    }

    public static function freeFilters(): void
    {
        $out = [];
        foreach (Setting::$free_filter as $id => $label) {
            $out[] = ['id' => (int)$id, 'name' => $label];
        }
        Cacheable::respond(['data' => $out], 300);
    }

    public static function teams(): void
    {
        $rows = Team::getAll();
        $out = [];
        if ($rows) {
            foreach ($rows as $r) {
                $out[] = [
                    'id'   => (int)$r['id_team'],
                    'name' => $r['name_team'] ?? '',
                ];
            }
        }
        Cacheable::respond(['data' => $out], 60);
    }

    public static function masterUltimate(): void
    {
        $rows = Master::getAllMastersUltimate();
        $out = [];
        if ($rows) {
            foreach ($rows as $r) {
                $out[] = [
                    'id'    => (int)$r['id_master_ultimate'],
                    'name'  => $r['name_master_ultimate'] ?? '',
                    'color' => $r['color_master_ultimate'] ?? '',
                ];
            }
        }
        Cacheable::respond(['data' => $out], 60);
    }

    public static function statusFamily(array $params): void
    {
        $family = strtolower((string)($params['family'] ?? ''));
        $map = [
            'cee'         => ['m' => 'getAllStatusCee',         'idCol' => 'id_status_cee'],
            'mpr'         => ['m' => 'getAllStatusMpr',         'idCol' => 'id_status_mpr'],
            'pose'        => ['m' => 'getAllStatusPose',        'idCol' => 'id_status_pose'],
            'mairie'      => ['m' => 'getAllStatusMairie',      'idCol' => 'id_status_mairie'],
            'consuel'     => ['m' => 'getAllStatusConsuel',     'idCol' => 'id_status_consuel'],
            'enedis'      => ['m' => 'getAllStatusEnedis',      'idCol' => 'id_status_enedis'],
            'paiement'    => ['m' => 'getAllStatusPaiement',    'idCol' => 'id_status_paiement'],
            'financement' => ['m' => 'getAllStatusFinancement', 'idCol' => 'id_status_finance'],
            'conformite'  => ['m' => 'getAllStatusConformite',  'idCol' => 'id_status_conformite'],
            'controle'    => ['m' => 'getAllStatusControle',    'idCol' => 'id_status_controle'],
            'conf'        => ['m' => 'getAllStatusConf',        'idCol' => 'id_status_conf'],
            'prev'        => ['m' => 'getAllStatusPrev',        'idCol' => 'id_status_prev'],
        ];

        if (!isset($map[$family])) {
            Response::invalidField('family', 'Unknown status family');
        }

        $rows = call_user_func([Setting::class, $map[$family]['m']]);
        $idCol = $map[$family]['idCol'];

        $out = [];
        if ($rows) {
            foreach ($rows as $r) {
                $out[] = [
                    'id'    => (int)$r[$idCol],
                    'name'  => $family === 'conf' ? ($r['name_status_conf'] ?? '') : ($r['name_status'] ?? ''),
                    'color' => $r['color'] ?? ($r['color_status_conf'] ?? ''),
                    'step'  => isset($r['step']) ? (int)$r['step'] : null,
                ];
            }
        }
        Cacheable::respond(['family' => $family, 'data' => $out], 60);
    }
}
