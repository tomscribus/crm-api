<?php
/**
 * LegacyFunnelBuilder - port direct des providers de jarvis-bridge-verlaine
 * (`App\CRM\FunnelProvider\*`).
 *
 * Exécute des "steps" déclaratifs (provider + params) contre la BD legacy
 * et permet de composer des KPIs custom par formule. Vit dans `legacy/`
 * car couplé au schéma `iso_*`.
 */

require_once __DIR__ . '/LegacyFilterContext.php';

interface LegacyFunnelProviderInterface
{
    public function execute(array $params, LegacyFilterContext $ctx): array;
}

final class LegacyCrmStatusCountProvider implements LegacyFunnelProviderInterface
{
    public function execute(array $params, LegacyFilterContext $ctx): array
    {
        $statusIds = $params['status_ids'] ?? [];
        $mode = $params['mode'] ?? '';
        if (!is_array($statusIds) || $statusIds === [] || ($mode !== 'eq' && $mode !== 'not_in')) {
            return ['count' => 0, 'ca' => null];
        }

        $ids = array_map(static fn($id): int => (int) $id, $statusIds);
        $ids = array_values(array_filter($ids, static fn(int $id): bool => $id > 0));
        if ($ids === []) return ['count' => 0, 'ca' => null];

        $list = implode(',', $ids);
        $statusCond = $mode === 'eq'
            ? "p.id_status_com IN ({$list})"
            : "p.id_status_com NOT IN ({$list})";

        $extra = isset($params['extra_condition']) && is_string($params['extra_condition']) && $params['extra_condition'] !== ''
            ? ' AND ' . $params['extra_condition']
            : '';

        $useDedup = ($params['use_dedup'] ?? true) === true;
        $where = $ctx->getWhereClause();
        $dedup = $ctx->getDedupSubquery();
        $baseWhere = "{$where} AND {$statusCond}{$extra}";
        $sql = $useDedup
            ? "SELECT COUNT(*) AS c FROM iso_projects p WHERE {$baseWhere} AND p.id_project IN ({$dedup})"
            : "SELECT COUNT(*) AS c FROM iso_projects p WHERE {$baseWhere}";
        $row = $ctx->fetchOne($sql);
        $count = (int) ($row['c'] ?? 0);

        $caFilterKey = $params['ca_filter'] ?? null;
        $ca = null;
        if ($caFilterKey !== null && $caFilterKey !== '' && is_string($caFilterKey)) {
            $prFilter = match ($caFilterKey) {
                'signed' => $ctx->getSignedDateFilter(),
                'devis'  => $ctx->getDevisDateFilter(),
                'pose'   => $ctx->getPoseDateFilter(),
                default  => null,
            };
            if ($prFilter !== null) {
                $caSql = $useDedup
                    ? "SELECT COALESCE(SUM(pr.global_ttc),0) AS ca
                       FROM iso_prestations pr
                       INNER JOIN iso_projects p ON p.id_project = pr.id_project
                       WHERE {$baseWhere} AND p.id_project IN ({$dedup}) {$prFilter}"
                    : "SELECT COALESCE(SUM(pr.global_ttc),0) AS ca
                       FROM iso_prestations pr
                       INNER JOIN iso_projects p ON p.id_project = pr.id_project
                       WHERE {$baseWhere} {$prFilter}";
                $caRow = $ctx->fetchOne($caSql);
                $ca = (float) ($caRow['ca'] ?? 0);
            }
        }
        return ['count' => $count, 'ca' => $ca];
    }
}

final class LegacyCrmLeadsEntrantsProvider implements LegacyFunnelProviderInterface
{
    public function execute(array $params, LegacyFilterContext $ctx): array
    {
        $useDedup = ($params['use_dedup'] ?? true) === true;
        $where = $ctx->getWhereClause();
        $dedup = $ctx->getDedupSubquery();
        $sql = $useDedup
            ? "SELECT COUNT(*) AS c FROM iso_projects p WHERE {$where} AND p.id_project IN ({$dedup})"
            : "SELECT COUNT(*) AS c FROM iso_projects p WHERE {$where}";
        $row = $ctx->fetchOne($sql);
        return ['count' => (int) ($row['c'] ?? 0), 'ca' => null];
    }
}

final class LegacyInjectionCountProvider implements LegacyFunnelProviderInterface
{
    public function execute(array $params, LegacyFilterContext $ctx): array
    {
        $ds = $ctx->esc($ctx->getDateStart());
        $de = $ctx->esc($ctx->getDateEnd());
        $inj = $ctx->getInjectionSourceFilter();
        $extra = isset($params['extra_condition']) && is_string($params['extra_condition']) && $params['extra_condition'] !== ''
            ? ' AND ' . $params['extra_condition']
            : '';

        $sql = "SELECT COUNT(*) AS c FROM iso_injections_track it
            WHERE it.date BETWEEN '{$ds}' AND '{$de} 23:59:59'
            {$inj}{$extra}";
        $row = $ctx->fetchOne($sql);
        return ['count' => (int) ($row['c'] ?? 0), 'ca' => null];
    }
}

final class LegacyFormulaProvider implements LegacyFunnelProviderInterface
{
    /** @var array<string, int> */
    private array $resolvedCounts = [];

    public function setResolvedCounts(array $counts): void
    {
        $this->resolvedCounts = $counts;
    }

    public function execute(array $params, LegacyFilterContext $ctx): array
    {
        $expr = $params['expression'] ?? '';
        if (!is_string($expr) || $expr === '') return ['count' => 0, 'ca' => null];
        if (!preg_match('/^\s*([a-zA-Z0-9_]+)\s*([+-])\s*([a-zA-Z0-9_]+)\s*$/', $expr, $m)) {
            return ['count' => 0, 'ca' => null];
        }
        $a = $this->resolvedCounts[$m[1]] ?? 0;
        $b = $this->resolvedCounts[$m[3]] ?? 0;
        $count = $m[2] === '+' ? $a + $b : max(0, $a - $b);
        return ['count' => $count, 'ca' => null];
    }
}

final class LegacyAcquisitionConversionsProvider implements LegacyFunnelProviderInterface
{
    public function execute(array $params, LegacyFilterContext $ctx): array
    {
        return ['count' => 0, 'ca' => null];
    }
}

final class LegacyFunnelBuilder
{
    /** @var array<string, LegacyFunnelProviderInterface> */
    private array $providers;
    private LegacyFormulaProvider $formulaProvider;

    public function __construct()
    {
        $this->formulaProvider = new LegacyFormulaProvider();
        $this->providers = [
            'crm_leads_entrants'      => new LegacyCrmLeadsEntrantsProvider(),
            'crm_status_count'        => new LegacyCrmStatusCountProvider(),
            'injection_count'         => new LegacyInjectionCountProvider(),
            'formula'                 => $this->formulaProvider,
            'acquisition_conversions' => new LegacyAcquisitionConversionsProvider(),
        ];
    }

    public function run(array $steps, LegacyFilterContext $ctx): array
    {
        $nonFormula = [];
        $formula = [];
        foreach ($steps as $i => $step) {
            $p = $step['provider'] ?? '';
            if ($p === 'formula') $formula[$i] = $step;
            else                  $nonFormula[$i] = $step;
        }

        $counts = [];
        $byKey = [];

        foreach ($nonFormula as $step) {
            $key = $step['step_key'] ?? '';
            $pid = $step['provider'] ?? '';
            if ($key === '') continue;
            $prov = $this->providers[$pid] ?? null;
            if ($prov === null) {
                $byKey[$key] = ['count' => 0, 'ca' => null];
                $counts[$key] = 0;
                continue;
            }
            $out = $prov->execute($step['provider_params'] ?? [], $ctx);
            $counts[$key] = $out['count'];
            $byKey[$key] = $out;
        }

        foreach ($formula as $step) {
            $key = $step['step_key'] ?? '';
            if ($key === '') continue;
            $this->formulaProvider->setResolvedCounts($counts);
            $out = $this->formulaProvider->execute($step['provider_params'] ?? [], $ctx);
            $counts[$key] = $out['count'];
            $byKey[$key] = $out;
        }

        $outList = [];
        foreach ($steps as $step) {
            $key = $step['step_key'] ?? '';
            if ($key === '' || !isset($byKey[$key])) continue;
            $r = $byKey[$key];
            $outList[] = ['step_key' => $key, 'count' => $r['count'], 'ca' => $r['ca']];
        }
        return $outList;
    }
}
