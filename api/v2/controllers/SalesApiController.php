<?php
/**
 * SalesApiController - liste des commerciaux + performances.
 *
 * Endpoints :
 *   GET /sales/users               (liste des commerciaux actifs)
 *   GET /sales/categories          (catégories : interne / affilie / grand_compte)
 *   GET /sales/performance         (KPIs agrégés par commercial ou fournisseur)
 *   GET /sales/details             (détail des deals par stage)
 */

require_once __DIR__ . '/../legacy/LegacyReportingStore.php';
require_once __DIR__ . '/../legacy/LegacyDb.php';
require_once __DIR__ . '/../domain/Capabilities.php';
require_once __DIR__ . '/../Cacheable.php';

final class SalesApiController
{
    public static function users(): void
    {
        Caps::require($GLOBALS['currentCaps'] ?? [], Caps::SALES_READ);

        $q = trim((string) ($_GET['q'] ?? ''));
        $page    = max(1, (int) ($_GET['page'] ?? 1));
        $perPage = min(200, max(1, (int) ($_GET['per_page'] ?? 100)));
        $offset  = ($page - 1) * $perPage;

        $db = LegacyDb::singleton();
        $where = ['cu.id_crmuser > 0', 'cu.is_inactive = 0'];
        if ($q !== '') {
            $like = $db->escapeLike($q);
            $where[] = "(cu.first_name_user LIKE '%{$like}%' OR cu.last_name_user LIKE '%{$like}%' OR cu.user_name LIKE '%{$like}%' OR cu.email LIKE '%{$like}%')";
        }
        $w = implode(' AND ', $where);

        $total = (int) ($db->fetchOne("SELECT COUNT(*) AS c FROM iso_crmusers cu WHERE {$w}")['c'] ?? 0);
        $rows = [];
        foreach ($db->fetchAll(
            "SELECT cu.id_crmuser, cu.user_name, cu.first_name_user, cu.last_name_user, cu.email,
                    cu.id_profil, p.name_profil,
                    cu.id_team,   t.name_team,
                    CASE WHEN t.is_big_account > 0 THEN 'grand_compte' WHEN t.id_affiliate > 0 THEN 'affilie' ELSE 'interne' END AS category
             FROM iso_crmusers cu
             LEFT JOIN iso_teams t   ON t.id_team   = cu.id_team
             LEFT JOIN iso_profils p ON p.id_profil = cu.id_profil
             WHERE {$w}
             ORDER BY cu.last_name_user ASC, cu.first_name_user ASC
             LIMIT {$perPage} OFFSET {$offset}"
        ) as $r) {
            $rows[] = [
                'id'         => (int) $r['id_crmuser'],
                'user_name'  => (string) ($r['user_name'] ?? ''),
                'first_name' => (string) ($r['first_name_user'] ?? ''),
                'last_name'  => (string) ($r['last_name_user'] ?? ''),
                'email'      => (string) ($r['email'] ?? ''),
                'profile'    => ['id' => (int) ($r['id_profil'] ?? 0), 'name' => (string) ($r['name_profil'] ?? '')],
                'team'       => ['id' => (int) ($r['id_team'] ?? 0),   'name' => (string) ($r['name_team'] ?? '')],
                'category'   => (string) ($r['category'] ?? ''),
            ];
        }
        Response::ok([
            'data'     => $rows,
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
            'pages'    => (int) ceil($total / max(1, $perPage)),
        ]);
    }

    public static function show(array $params): void
    {
        Caps::require($GLOBALS['currentCaps'] ?? [], Caps::SALES_READ);

        $id = (int) ($params['user_id'] ?? 0);
        if ($id <= 0) { Response::notFound(); return; }

        $db = LegacyDb::singleton();
        $r = $db->fetchOne(
            "SELECT cu.id_crmuser, cu.user_name, cu.first_name_user, cu.last_name_user, cu.email,
                    cu.id_profil, p.name_profil,
                    cu.id_team,   t.name_team,
                    CASE WHEN t.is_big_account > 0 THEN 'grand_compte' WHEN t.id_affiliate > 0 THEN 'affilie' ELSE 'interne' END AS category
             FROM iso_crmusers cu
             LEFT JOIN iso_teams t   ON t.id_team   = cu.id_team
             LEFT JOIN iso_profils p ON p.id_profil = cu.id_profil
             WHERE cu.id_crmuser = {$id}"
        );
        if (!$r) { Response::notFound(); return; }

        Response::ok(['data' => [
            'id'         => (int) $r['id_crmuser'],
            'user_name'  => (string) ($r['user_name'] ?? ''),
            'first_name' => (string) ($r['first_name_user'] ?? ''),
            'last_name'  => (string) ($r['last_name_user'] ?? ''),
            'email'      => (string) ($r['email'] ?? ''),
            'profile'    => ['id' => (int) ($r['id_profil'] ?? 0), 'name' => (string) ($r['name_profil'] ?? '')],
            'team'       => ['id' => (int) ($r['id_team'] ?? 0),   'name' => (string) ($r['name_team'] ?? '')],
            'category'   => (string) ($r['category'] ?? ''),
        ]]);
    }

    public static function categories(): void
    {
        Caps::require($GLOBALS['currentCaps'] ?? [], Caps::SALES_READ);
        Cacheable::respond(
            ['data' => LegacyReportingStore::fromGlobals()->getSalesCategories()],
            300
        );
    }

    public static function performance(): void
    {
        $caps = $GLOBALS['currentCaps'] ?? [];
        Caps::require($caps, Caps::SALES_READ);
        // Si l'appelant n'a pas SALES_READ_ALL, on force le filtre sur lui-même
        // (sa perf perso uniquement).

        [$dateStart, $dateEnd, $typeOpe, $groupBy, $crmTypeIds, $commercialCategory, $sourceCondition] = self::commonParams();
        $store = LegacyReportingStore::fromGlobals();

        $result = $store->getSalesPerformance($dateStart, $dateEnd, $typeOpe, $groupBy, $crmTypeIds, $commercialCategory, $sourceCondition);

        if (!Caps::can($caps, Caps::SALES_READ_ALL)) {
            $myId = (int) (($GLOBALS['currentUser']->id_crmuser) ?? 0);
            $result['rows'] = array_values(array_filter(
                $result['rows'],
                fn($r) => (string)($r['entity_id'] ?? '') === (string)$myId
            ));
        }
        Response::ok(['data' => $result]);
    }

    public static function details(): void
    {
        $caps = $GLOBALS['currentCaps'] ?? [];
        Caps::require($caps, Caps::SALES_READ);

        [$dateStart, $dateEnd, $typeOpe, $groupBy, $crmTypeIds, $commercialCategory, $sourceCondition] = self::commonParams();
        $page    = max(1, (int) ($_GET['page'] ?? 1));
        $perPage = min(200, max(1, (int) ($_GET['per_page'] ?? 50)));
        $sort    = (string) ($_GET['sort'] ?? 'delay_desc');
        $stage   = (string) ($_GET['stage'] ?? 'devis_envoye');
        $filterId = (string) ($_GET['filter_id'] ?? '');

        if (!Caps::can($caps, Caps::SALES_READ_ALL)) {
            $myId = (int) (($GLOBALS['currentUser']->id_crmuser) ?? 0);
            $filterId = (string) $myId;
            $groupBy = 'commercial';
        }

        $result = LegacyReportingStore::fromGlobals()->getSalesDetails(
            $dateStart, $dateEnd, $filterId, $typeOpe, $sort, $groupBy,
            $page, $perPage, $crmTypeIds, $commercialCategory, $sourceCondition, $stage
        );
        Response::ok([
            'data'     => $result['rows'],
            'total'    => $result['total'],
            'page'     => $result['page'],
            'per_page' => $result['per_page'],
            'pages'    => $result['per_page'] > 0 ? (int) ceil($result['total'] / $result['per_page']) : 1,
        ]);
    }

    public static function deals(): void
    {
        Caps::require($GLOBALS['currentCaps'] ?? [], Caps::SALES_READ);

        $dateStart = (string) ($_GET['date_start'] ?? '');
        $dateEnd   = (string) ($_GET['date_end']   ?? '');
        $commercialId = max(0, (int) ($_GET['commercial_id'] ?? 0));

        $result = LegacyReportingStore::fromGlobals()->getCommissionDeals($dateStart, $dateEnd, $commercialId);

        Response::ok($result);
    }

    /**
     * @return array{0:string,1:string,2:string,3:string,4:array,5:string,6:string}
     */
    private static function commonParams(): array
    {
        $g = $_GET;
        $store = LegacyReportingStore::fromGlobals();
        $sourceIds = self::parseIntList((string) ($g['source_ids'] ?? ''));
        $crmTypeIds = self::resolveCrmTypeIds($g, $store);
        $sourceCondition = $sourceIds !== [] ? $store->resolveSourceIds($sourceIds) : '';
        $groupBy = in_array((string) ($g['group_by'] ?? ''), ['commercial', 'vendor'], true) ? (string) $g['group_by'] : 'commercial';
        return [
            (string) ($g['date_start'] ?? ''),
            (string) ($g['date_end']   ?? ''),
            (string) ($g['type_ope']   ?? ''),
            $groupBy,
            $crmTypeIds,
            (string) ($g['commercial_category'] ?? ''),
            $sourceCondition,
        ];
    }

    private static function parseIntList(string $raw): array
    {
        if ($raw === '') return [];
        return array_values(array_filter(array_map('intval', explode(',', $raw))));
    }

    private static function resolveCrmTypeIds(array $g, LegacyReportingStore $store): array
    {
        $raw = (string) ($g['crm_type_ids'] ?? '');
        if ($raw !== '') {
            return array_values(array_filter(array_map('trim', explode(',', $raw)), 'strlen'));
        }
        $segmentId = (string) ($g['segment_id'] ?? '');
        if ($segmentId === '__other__') {
            return array_map(fn(int $id) => -$id, $store->resolveOtherSegmentIds());
        }
        if ($segmentId !== '' && ctype_digit($segmentId)) {
            $mapped = $store->resolveSegmentId((int) $segmentId);
            if ($mapped !== []) return $mapped;
        }
        return [];
    }
}
