<?php
/**
 * ReportingApiController - funnel, conversions, treasury, builder.
 *
 * Endpoints :
 *   GET  /reporting/bootstrap
 *   GET  /reporting/funnel/structure
 *   GET  /reporting/funnel
 *   GET  /reporting/funnel/node
 *   GET  /reporting/funnel/nodes
 *   GET  /reporting/funnel/by-source
 *   GET  /reporting/funnel/by-vendor
 *   GET  /reporting/funnel/details
 *   GET  /reporting/conversions/years
 *   GET  /reporting/conversions/months
 *   GET  /reporting/conversions/weeks
 *   GET  /reporting/conversions/distribution
 *   GET  /reporting/treasury/performance
 *   GET  /reporting/treasury/details
 *   POST /reporting/funnel/builder
 *   GET  /reporting/refs/sources
 *   GET  /reporting/refs/types-opes
 *   GET  /reporting/refs/vendors
 *   GET  /reporting/refs/conversion-types
 */

require_once __DIR__ . '/../legacy/LegacyReportingStore.php';
require_once __DIR__ . '/../legacy/LegacyFunnelBuilder.php';
require_once __DIR__ . '/../domain/Capabilities.php';
require_once __DIR__ . '/../Cacheable.php';
require_once __DIR__ . '/../Cache.php';

final class ReportingApiController
{
    public static function bootstrap(): void
    {
        self::guard();
        $store = LegacyReportingStore::fromGlobals();
        Response::ok([
            'data' => [
                'crm_backoffice_url' => (string) Config::get('CRM_BACKOFFICE_URL', ''),
                'conversion_types'   => $store->getConversionTypes(),
            ],
        ]);
    }

    public static function funnelStructure(): void
    {
        self::guard();
        $payload = self::cached('funnel:structure', 600, fn() => [
            'data' => LegacyReportingStore::fromGlobals()->getPipelineStructure(),
        ]);
        Cacheable::respond($payload, 60);
    }

    public static function funnel(): void
    {
        self::guard();
        $store = LegacyReportingStore::fromGlobals();
        [$ds, $de, $type, $vendor, $cti, $sourceIds, $sourceCondition] = self::commonFilters($store);
        $key = self::cacheKey('funnel:full', compact('ds', 'de', 'type', 'vendor', 'cti', 'sourceIds', 'sourceCondition'));
        $payload = self::cached($key, 60, function () use ($store, $ds, $de, $sourceCondition, $type, $vendor, $cti, $sourceIds) {
            $stages = $store->getFunnelStages($ds, $de, $sourceCondition, $type, $vendor, $cti, $sourceIds);
            return [
                'data' => [
                    'stages'   => $stages,
                    'groups'   => $store->getFunnelGroups($stages),
                    'pipeline' => $store->getPipelineDefinition($stages),
                    'stats'    => $store->getFunnelStats($ds, $de, $sourceCondition, $type, $vendor, $cti),
                ],
            ];
        });
        Cacheable::respond($payload, 60);
    }

    public static function funnelNode(): void
    {
        self::guard();
        $store = LegacyReportingStore::fromGlobals();
        [$ds, $de, $type, $vendor, $cti, $sourceIds, $sourceCondition] = self::commonFilters($store);
        $nodeId = (string) ($_GET['node_id'] ?? '');
        if ($nodeId === '') Response::missingFields(['node_id']);
        $ctx = $store->makeCtx($ds, $de, $sourceCondition, $type, $vendor, $cti, $sourceIds);
        Response::ok(['data' => $store->resolveNode($nodeId, $ctx)]);
    }

    public static function funnelNodes(): void
    {
        self::guard();
        $store = LegacyReportingStore::fromGlobals();
        $nodeIds = array_values(array_filter(array_map('trim', explode(',', (string) ($_GET['node_ids'] ?? '')))));
        if ($nodeIds === []) Response::missingFields(['node_ids']);
        [$ds, $de, $type, $vendor, $cti, $sourceIds, $sourceCondition] = self::commonFilters($store);
        $ctx = $store->makeCtx($ds, $de, $sourceCondition, $type, $vendor, $cti, $sourceIds);
        $nodes = [];
        foreach ($nodeIds as $nid) $nodes[$nid] = $store->resolveNode($nid, $ctx);
        Response::ok([
            'data' => [
                'nodes' => $nodes,
                'stats' => $store->getFunnelStats($ds, $de, $sourceCondition, $type, $vendor, $cti),
            ],
        ]);
    }

    public static function funnelBySource(): void
    {
        self::guard();
        $store = LegacyReportingStore::fromGlobals();
        [$ds, $de, $type, $vendor, $cti] = self::commonFilters($store);
        $key = self::cacheKey('funnel:by_source', compact('ds', 'de', 'type', 'vendor', 'cti'));
        $payload = self::cached($key, 60, fn() => ['data' => $store->getFunnelBySource($ds, $de, $type, $vendor, $cti)]);
        Cacheable::respond($payload, 60);
    }

    public static function funnelByVendor(): void
    {
        self::guard();
        $store = LegacyReportingStore::fromGlobals();
        [$ds, $de, $type, $vendor, $cti, , $sourceCondition] = self::commonFilters($store);
        $key = self::cacheKey('funnel:by_vendor', compact('ds', 'de', 'type', 'vendor', 'cti', 'sourceCondition'));
        $payload = self::cached($key, 60, fn() => ['data' => $store->getFunnelByVendor($ds, $de, $sourceCondition, $type, $cti)]);
        Cacheable::respond($payload, 60);
    }

    public static function funnelDetails(): void
    {
        self::guard();
        $store = LegacyReportingStore::fromGlobals();
        [$ds, $de, $type, $vendor, $cti, $sourceIds, $sourceCondition] = self::commonFilters($store);
        $stage = (string) ($_GET['stage'] ?? '');
        if ($stage === '') Response::missingFields(['stage']);
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $perPage = min(200, max(10, (int) ($_GET['per_page'] ?? 50)));
        $r = $store->getStageDetails($stage, $ds, $de, $sourceCondition, $type, $vendor, $cti, $page, $perPage, $sourceIds);
        Response::ok([
            'data'     => $r['rows'],
            'total'    => $r['total'],
            'page'     => $r['page'],
            'per_page' => $r['per_page'],
            'pages'    => $r['per_page'] > 0 ? (int) ceil($r['total'] / $r['per_page']) : 1,
        ]);
    }

    public static function conversionYears(): void
    {
        self::guard();
        Response::ok(['data' => LegacyReportingStore::fromGlobals()->getConversionByYears((string) ($_GET['type_ope'] ?? ''))]);
    }

    public static function conversionMonths(): void
    {
        self::guard();
        Response::ok(['data' => LegacyReportingStore::fromGlobals()->getConversionByMonths(
            (string) ($_GET['year'] ?? ''),
            (string) ($_GET['type_ope'] ?? ''),
        )]);
    }

    public static function conversionWeeks(): void
    {
        self::guard();
        Response::ok(['data' => LegacyReportingStore::fromGlobals()->getConversionByWeeks(
            (string) ($_GET['year'] ?? ''),
            (string) ($_GET['month'] ?? ''),
            (string) ($_GET['type_ope'] ?? ''),
        )]);
    }

    public static function conversionDistribution(): void
    {
        self::guard();
        $store = LegacyReportingStore::fromGlobals();
        [$ds, $de, , , $cti] = self::commonFilters($store);
        Response::ok(['data' => $store->getConversionDistribution($ds, $de, (string) ($_GET['dimension'] ?? 'month'), $cti)]);
    }

    public static function treasuryPerformance(): void
    {
        self::guard();
        $groupBy = in_array((string) ($_GET['group_by'] ?? ''), ['commercial', 'vendor'], true) ? (string) $_GET['group_by'] : 'commercial';
        Response::ok(['data' => LegacyReportingStore::fromGlobals()->getTreasuryPerformance(
            (string) ($_GET['date_start'] ?? ''),
            (string) ($_GET['date_end'] ?? ''),
            $groupBy,
        )]);
    }

    public static function treasuryDetails(): void
    {
        self::guard();
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $perPage = min(200, max(10, (int) ($_GET['per_page'] ?? 50)));
        $groupBy = in_array((string) ($_GET['group_by'] ?? ''), ['commercial', 'vendor'], true) ? (string) $_GET['group_by'] : 'commercial';
        $r = LegacyReportingStore::fromGlobals()->getTreasuryDetails(
            (string) ($_GET['date_start'] ?? ''),
            (string) ($_GET['date_end'] ?? ''),
            (string) ($_GET['filter_type'] ?? ''),
            (string) ($_GET['filter_id'] ?? ''),
            $groupBy,
            (string) ($_GET['sort'] ?? 'ca_desc'),
            $page,
            $perPage,
        );
        Response::ok([
            'data'     => $r['rows'],
            'total'    => $r['total'],
            'page'     => $r['page'],
            'per_page' => $r['per_page'],
            'pages'    => $r['per_page'] > 0 ? (int) ceil($r['total'] / $r['per_page']) : 1,
        ]);
    }

    public static function funnelBuilder(): void
    {
        self::guard();
        $body = Request::json();
        $steps = $body['steps'] ?? [];
        if (!is_array($steps) || $steps === []) {
            Response::ok(['data' => []]);
        }
        $store = LegacyReportingStore::fromGlobals();
        [$ds, $de, $type, $vendor, $cti, $sourceIds, $sourceCondition] = self::commonFilters($store);
        $ctx = $store->buildFilterContext($ds, $de, $sourceCondition, $type, $vendor, $cti, $sourceIds);
        Response::ok(['data' => (new LegacyFunnelBuilder())->run($steps, $ctx)]);
    }

    // ── refs (sources, types_opes, vendors) ────────────────────────────

    public static function refsSources(): void
    {
        self::guard();
        $store = LegacyReportingStore::fromGlobals();
        Cacheable::respond(['data' => $store->getSources(
            (string) ($_GET['date_start'] ?? ''),
            (string) ($_GET['date_end'] ?? ''),
            (string) ($_GET['type_ope'] ?? ''),
            (string) ($_GET['vendor'] ?? ''),
            self::resolveCrmTypeIds($_GET, $store),
        )], 60);
    }

    public static function refsTypesOpes(): void
    {
        self::guard();
        $store = LegacyReportingStore::fromGlobals();
        [$ds, $de, , $vendor, $cti, , $sourceCondition] = self::commonFilters($store);
        Cacheable::respond(['data' => $store->getTypesOpes($ds, $de, $sourceCondition, $vendor, $cti)], 60);
    }

    public static function refsVendors(): void
    {
        self::guard();
        $store = LegacyReportingStore::fromGlobals();
        [$ds, $de, $type, , $cti, , $sourceCondition] = self::commonFilters($store);
        Cacheable::respond(['data' => $store->getVendors($ds, $de, $sourceCondition, $type, $cti)], 60);
    }

    public static function refsConversionTypes(): void
    {
        self::guard();
        Cacheable::respond(['data' => LegacyReportingStore::fromGlobals()->getConversionTypes()], 300);
    }

    // ── helpers ────────────────────────────────────────────────────────

    private static function guard(): void
    {
        Caps::require($GLOBALS['currentCaps'] ?? [], Caps::REPORTING_READ);
    }

    /**
     * @return array{0:string,1:string,2:string,3:string,4:array,5:array,6:string}
     */
    private static function commonFilters(LegacyReportingStore $store): array
    {
        $g = $_GET;
        $sourceIds = self::parseIntList((string) ($g['source_ids'] ?? ''));
        $sourceCondition = $sourceIds !== [] ? $store->resolveSourceIds($sourceIds) : '';
        return [
            (string) ($g['date_start'] ?? ''),
            (string) ($g['date_end']   ?? ''),
            (string) ($g['type_ope']   ?? ''),
            (string) ($g['vendor']     ?? ''),
            self::resolveCrmTypeIds($g, $store),
            $sourceIds,
            $sourceCondition,
        ];
    }

    private static function parseIntList(string $raw): array
    {
        if ($raw === '') return [];
        return array_values(array_filter(array_map('intval', explode(',', $raw))));
    }

    /**
     * Server-side memoization for expensive reporting computations.
     * Tagged `reporting` so that any project mutation can `Cache::tag('reporting')->bust()`.
     */
    private static function cached(string $key, int $ttl, callable $compute): mixed
    {
        $caps = $GLOBALS['currentCaps'] ?? [];
        $userId = (int) (($GLOBALS['currentUser']->id_crmuser) ?? 0);
        // Scope cache by ACL: a manager and a sales user must NOT see the
        // same cached result.
        $aclSig = sha1(implode(',', $caps) . '|' . $userId);
        return Cache::remember($key . '|acl:' . $aclSig, $ttl, $compute, ['reporting']);
    }

    private static function cacheKey(string $base, array $params): string
    {
        ksort($params);
        $sig = hash('sha256', json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return $base . ':' . substr($sig, 0, 16);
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
