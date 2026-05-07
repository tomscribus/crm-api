<?php
/**
 * LegacyReportingStore - port direct de jarvis-bridge-verlaine
 * `GroupeVerlaineLegacyAdapter`.
 *
 * Contient TOUTE la logique reporting/funnel/sales-perf/treasury liée au
 * schéma Verlaine `iso_*`. À supprimer en phase 2 (remplacement par
 * `infra/d1/D1ReportingStore.php`).
 *
 * Tout SQL touchant aux tables `iso_*` vit ICI ou dans les autres
 * `legacy/Legacy*Store.php`. Les controllers/* ne savent rien du schéma.
 */

require_once __DIR__ . '/LegacyDb.php';
require_once __DIR__ . '/LegacyFilterContext.php';

final class LegacyReportingStore
{
    private mysqli $db;
    private int $dedupCounter = 0;
    private array $dedupCache = [];
    private ?array $crmCountsCache = null;
    private ?array $injectionStatsCache = null;
    private ?array $prestationColumnsCache = null;

    // ── Définition du funnel (Verlaine) ─────────────────────────────────
    //
    // Source unique : chaque stage = SQL (resolver, ids, mode, from, extra,
    // ca_filter, details) + visuel (label, color, type, major, formula)
    // + liens (entries, exits, top_exits = listes d'IDs).
    //
    // Pour reordonner le pipeline : modifier PIPELINE_ORDER.
    // Pour ajouter un stage : l'ajouter dans FUNNEL + le référencer en
    // entry/exit du parent.

    private const FUNNEL = [
        'leads_injection'      => ['resolver' => 'resolveInjection', 'details' => 'detailsInjection'],

        'leads_api_pub'        => ['label' => 'Leads API Pub',     'color' => '#f59e0b', 'resolver' => 'resolveNoop', 'details' => 'detailsApiPub'],
        'saisie_manuelle'      => ['label' => 'Saisie manuelle',   'color' => '#f59e0b', 'resolver' => 'resolveNoop', 'formula' => 'leads_entrants - leads_injection + injection_doublon + injection_frauduleux'],
        'injection_hors_api'   => ['label' => 'Autres injections', 'color' => '#f59e0b', 'resolver' => 'resolveNoop', 'formula' => 'leads_injection - leads_api_pub'],

        'injection_doublon'    => ['label' => 'Leads Incorrects',  'color' => '#ef4444', 'resolver' => 'resolveInjectionDoublon',    'details' => 'detailsInjectionDoublon'],
        'injection_frauduleux' => ['label' => 'Frauduleux',        'color' => '#ef4444', 'resolver' => 'resolveInjectionFrauduleux', 'details' => 'detailsInjectionFrauduleux'],
        'ecarts'               => ['label' => 'Ecarts',            'color' => '#ef4444', 'resolver' => 'resolveNoop', 'formula' => 'leads_injection - injection_doublon - injection_frauduleux - leads_entrants'],

        'leads_entrants'       => ['label' => 'Leads entrants',    'color' => '#f59e0b', 'resolver' => 'resolveCrmAll', 'details' => 'detailsCrm',
            'entries'   => ['leads_api_pub', 'saisie_manuelle', 'injection_hors_api'],
            'top_exits' => ['injection_doublon', 'injection_frauduleux', 'ecarts'],
            'exits'     => ['nouveau'],
        ],

        'nouveau'              => ['label' => 'Non traites',       'color' => '#f59e0b', 'type' => 'pending',  'ids' => [1],  'mode' => 'eq', 'resolver' => 'resolveCrmStatus', 'details' => 'detailsCrm'],

        'leads_traites'        => ['label' => 'Leads traites',     'color' => '#f59e0b', 'resolver' => 'resolveNoop', 'formula' => 'leads_entrants - nouveau',
            'exits'     => ['nrp', 'faux_numero', 'doublon'],
        ],

        'nrp'                  => ['label' => 'NRP',               'color' => '#f59e0b', 'type' => 'pending',  'ids' => [2],  'mode' => 'eq', 'resolver' => 'resolveCrmStatus', 'details' => 'detailsCrm'],
        'faux_numero'          => ['label' => 'Faux numero',       'color' => '#ef4444', 'type' => 'exit',     'ids' => [35], 'mode' => 'eq', 'resolver' => 'resolveCrmStatus', 'details' => 'detailsCrm'],
        'doublon'              => ['label' => 'Doublon',           'color' => '#ef4444', 'type' => 'exit',     'ids' => [36], 'mode' => 'eq', 'resolver' => 'resolveCrmStatus', 'details' => 'detailsCrm'],

        'qualifie'             => ['label' => 'Leads qualifies',   'color' => '#10b981', 'major' => true, 'ids' => [1,2,34,35,36], 'mode' => 'not_in', 'resolver' => 'resolveCrmStatus', 'details' => 'detailsCrm',
            'exits'     => ['hors_cible'],
        ],

        'hors_cible'           => ['label' => 'Hors cible',        'color' => '#f59e0b', 'type' => 'pending',  'ids' => [34], 'mode' => 'eq', 'resolver' => 'resolveCrmStatus', 'details' => 'detailsCrm'],

        'devis_envoye'         => ['label' => 'Devis envoyes',     'color' => '#10b981', 'ids' => [5,6,7,8,10,11,15,16,17,18,20,23,33,38], 'ca_filter' => 'devis', 'resolver' => 'resolveCrmStatus', 'details' => 'detailsCrm',
            'exits'     => ['devis_relance', 'signature_envoyee'],
        ],

        'devis_relance'        => ['label' => 'Client relance',         'color' => '#f59e0b', 'type' => 'pending', 'ids' => [6],  'mode' => 'eq', 'resolver' => 'resolveCrmStatus', 'details' => 'detailsCrm'],
        'signature_envoyee'    => ['label' => 'En cours de signature',  'color' => '#f59e0b', 'type' => 'pending', 'ids' => [7],  'mode' => 'eq', 'resolver' => 'resolveCrmStatus', 'details' => 'detailsCrm'],

        'signe'                => ['label' => 'Devis signes',      'color' => '#10b981', 'major' => true, 'ids' => [8,10,11,23,33,38], 'ca_filter' => 'signed', 'resolver' => 'resolveCrmStatus', 'details' => 'detailsCrm',
            'exits'     => ['retracte', 'a_programmer'],
        ],

        'retracte'             => ['label' => 'Retractes',         'color' => '#dc2626', 'ids' => [8,10,38], 'resolver' => 'resolveCrmStatus', 'details' => 'detailsCrm'],
        'a_programmer'         => ['label' => 'A programmer',      'color' => '#0ea5e9', 'type' => 'pending', 'from' => 'signe', 'extra' => "(p.status_pose IN (1,6,11,12) OR p.status_pose IS NULL OR p.status_pose = 0)", 'resolver' => 'resolveCrmStatus', 'details' => 'detailsCrm'],

        'programme'            => ['label' => 'Programmes',        'color' => '#0284c7', 'from' => 'signe', 'extra' => "p.status_pose = 2", 'resolver' => 'resolveCrmStatus', 'details' => 'detailsCrm',
            'exits'     => ['pose_annule'],
        ],

        'pose_annule'          => ['label' => 'Annule / Infaisable', 'color' => '#b91c1c', 'from' => 'signe', 'extra' => "p.status_pose IN (4,8)", 'resolver' => 'resolveCrmStatus', 'details' => 'detailsCrm'],

        'pose'                 => ['label' => 'Installes',         'color' => '#0369a1', 'from' => 'signe', 'extra' => "p.status_pose IN (3,7,9,10)", 'ca_filter' => 'pose', 'resolver' => 'resolveCrmStatus', 'details' => 'detailsCrm'],
        'facture'              => ['label' => 'Factures',          'color' => '#14b8a6', 'from' => 'signe', 'extra' => "p.id_master_facturation IN (1, 2)", 'resolver' => 'resolveCrmStatus', 'details' => 'detailsCrm'],
        'paye'                 => ['label' => 'Payes',             'color' => '#0d9488', 'major' => true, 'from' => 'signe', 'extra' => "p.id_master_payment IN (3, 4)", 'resolver' => 'resolveCrmStatus', 'details' => 'detailsCrm'],
    ];

    private const PIPELINE_ORDER = [
        'leads_entrants', 'leads_traites', 'qualifie', 'devis_envoye',
        'signe', 'programme', 'pose', 'facture', 'paye',
    ];

    public function __construct(mysqli $db)
    {
        $this->db = $db;
        @$this->db->query("SET SESSION max_statement_time = 30");
    }

    public static function fromGlobals(): self
    {
        return new self(LegacyDb::singleton()->raw());
    }

    // ── Stage helpers ───────────────────────────────────────────────────

    private static function stageCondition(string $key): string
    {
        $def = self::FUNNEL[$key] ?? null;
        if ($def === null) return '1=1';

        $ids = $def['ids'] ?? (isset($def['from']) ? self::FUNNEL[$def['from']]['ids'] ?? null : null);
        if ($ids === null) return '1=1';

        $list = implode(',', $ids);
        $mode = $def['mode'] ?? 'in';

        $cond = match ($mode) {
            'eq'     => "p.id_status_com = {$ids[0]}",
            'not_in' => "p.id_status_com NOT IN ({$list})",
            default  => "p.id_status_com IN ({$list})",
        };

        if (isset($def['extra'])) $cond .= ' AND ' . $def['extra'];
        return $cond;
    }

    private static function stageAlias(string $key): string
    {
        return match ($key) {
            'leads_entrants' => 'total',
            'qualifie'       => 'qualified',
            'devis_envoye'   => 'quote_sent',
            'signe'          => 'signed',
            'facture'        => 'factured',
            'paye'           => 'paid',
            default          => $key,
        };
    }

    private function buildStageCaseWhens(): string
    {
        $parts = [];
        $signeCond = self::stageCondition('signe');

        foreach (self::FUNNEL as $id => $def) {
            if ($id === 'leads_entrants' || ($def['resolver'] ?? '') !== 'resolveCrmStatus') continue;
            $cond = self::stageCondition($id);
            $alias = self::stageAlias($id);
            $parts[] = "SUM(CASE WHEN {$cond} THEN 1 ELSE 0 END) AS {$alias}";
        }

        $parts[] = "COALESCE(SUM(CASE WHEN {$signeCond} THEN COALESCE(_pr_rev.rev, 0) ELSE 0 END), 0) AS revenue";
        return implode(",\n                       ", $parts);
    }

    private function revenueJoin(string $signedDateFilter): string
    {
        return "LEFT JOIN (SELECT pr.id_project, SUM(pr.global_ttc) AS rev FROM iso_prestations pr WHERE 1=1 {$signedDateFilter} GROUP BY pr.id_project) _pr_rev ON _pr_rev.id_project = p.id_project";
    }

    // ── Funnel (lecture) ────────────────────────────────────────────────

    public function getFunnelStages(string $dateStart, string $dateEnd, string $sourceCondition, string $typeOpe, string $vendor, array $crmTypeIds = [], array $sourceIds = []): array
    {
        $ctx = $this->makeCtx($dateStart, $dateEnd, $sourceCondition, $typeOpe, $vendor, $crmTypeIds, $sourceIds);
        $result = [];
        foreach (self::FUNNEL as $id => $def) {
            $result[] = $this->resolveNode($id, $ctx);
        }
        return $result;
    }

    public function resolveNode(string $nodeId, array $ctx): array
    {
        $def = self::FUNNEL[$nodeId] ?? null;
        if ($def === null) return ['id' => $nodeId, 'count' => 0, 'ca' => null, 'hasDetails' => false];

        $resolver = $def['resolver'] ?? 'resolveNoop';
        $resolved = $this->$resolver($nodeId, $def, $ctx);
        return [
            'id'         => $nodeId,
            'count'      => $resolved['count'],
            'ca'         => $resolved['ca'],
            'hasDetails' => isset($def['details']),
        ];
    }

    public function makeCtx(string $dateStart, string $dateEnd, string $sourceCondition, string $typeOpe, string $vendor, array $crmTypeIds = [], array $sourceIds = []): array
    {
        return [
            'where'      => $this->buildFilters($dateStart, $dateEnd, $sourceCondition, $typeOpe, $vendor, $crmTypeIds),
            'dedup'      => $this->globalDedup($dateStart, $dateEnd, $typeOpe, $vendor, $crmTypeIds),
            'dateStart'  => $dateStart,
            'dateEnd'    => $dateEnd,
            'sourceIds'  => $sourceIds,
            'crmTypeIds' => $crmTypeIds,
            'caFilters'  => [
                'signed' => $this->signedDateFilter($dateStart, $dateEnd),
                'devis'  => $this->devisDateFilter($dateStart, $dateEnd),
                'pose'   => $this->poseDateFilter($dateStart, $dateEnd),
            ],
        ];
    }

    // ── Stage resolvers ─────────────────────────────────────────────────

    private function resolveNoop(string $id, array $def, array $ctx): array
    {
        return ['count' => 0, 'ca' => null];
    }

    private function loadCrmCounts(array $ctx): array
    {
        if ($this->crmCountsCache !== null) return $this->crmCountsCache;

        $cases = ["COUNT(*) AS cnt_leads_entrants"];
        foreach (self::FUNNEL as $stageId => $stageDef) {
            if ($stageId === 'leads_entrants') continue;
            if (($stageDef['resolver'] ?? '') !== 'resolveCrmStatus') continue;
            $cond = self::stageCondition($stageId);
            $cases[] = "SUM(CASE WHEN {$cond} THEN 1 ELSE 0 END) AS cnt_{$stageId}";
        }

        $this->crmCountsCache = $this->fetchOne(
            "SELECT " . implode(', ', $cases) . " FROM iso_projects p WHERE {$ctx['where']} AND p.id_project IN ({$ctx['dedup']})"
        );
        return $this->crmCountsCache ?? [];
    }

    private function resolveCrmAll(string $id, array $def, array $ctx): array
    {
        $row = $this->loadCrmCounts($ctx);
        return ['count' => (int) ($row['cnt_leads_entrants'] ?? 0), 'ca' => null];
    }

    private function resolveCrmStatus(string $id, array $def, array $ctx): array
    {
        $row = $this->loadCrmCounts($ctx);
        $count = (int) ($row["cnt_{$id}"] ?? 0);

        $ca = null;
        $caType = $def['ca_filter'] ?? null;
        if ($caType !== null && $count > 0 && isset($ctx['caFilters'][$caType])) {
            $cond = self::stageCondition($id);
            $caRow = $this->fetchOne(
                "SELECT COALESCE(SUM(pr.global_ttc),0) AS ca
                 FROM iso_prestations pr
                 INNER JOIN iso_projects p ON p.id_project = pr.id_project
                 WHERE {$cond} AND {$ctx['where']} AND p.id_project IN ({$ctx['dedup']}) {$ctx['caFilters'][$caType]}"
            );
            $ca = (float) ($caRow['ca'] ?? 0);
        }
        return ['count' => $count, 'ca' => $ca];
    }

    private function resolveInjection(string $id, array $def, array $ctx): array
    {
        $stats = $this->getInjectionStats($ctx['dateStart'], $ctx['dateEnd'], $ctx['sourceIds'], $ctx['crmTypeIds'] ?? []);
        return ['count' => $stats['total'], 'ca' => null];
    }

    private function resolveInjectionDoublon(string $id, array $def, array $ctx): array
    {
        $stats = $this->getInjectionStats($ctx['dateStart'], $ctx['dateEnd'], $ctx['sourceIds'], $ctx['crmTypeIds'] ?? []);
        return ['count' => $stats['doublons'], 'ca' => null];
    }

    private function resolveInjectionFrauduleux(string $id, array $def, array $ctx): array
    {
        $stats = $this->getInjectionStats($ctx['dateStart'], $ctx['dateEnd'], $ctx['sourceIds'], $ctx['crmTypeIds'] ?? []);
        return ['count' => $stats['frauduleux'], 'ca' => null];
    }

    public function getFunnelGroups(array $stages): array
    {
        return [];
    }

    private static function nodeMetadata(string $nid): array
    {
        $def = self::FUNNEL[$nid] ?? null;
        if ($def === null || !isset($def['label'])) return [];
        $isFormula = isset($def['formula']) && ($def['resolver'] ?? 'resolveNoop') === 'resolveNoop';
        $entry = [
            'id'          => $nid,
            'label'       => $def['label'],
            'color'       => $def['color'] ?? '#6b7280',
            'type'        => $def['type'] ?? 'exit',
            'count'       => null,
            'hasDetails'  => isset($def['details']),
            'formulaOnly' => $isFormula,
        ];
        if (isset($def['formula'])) $entry['formula'] = $def['formula'];
        return $entry;
    }

    public function getPipelineStructure(): array
    {
        $pipeline = [];
        $resolveBranches = fn(array $ids): array =>
            array_values(array_filter(array_map([self::class, 'nodeMetadata'], $ids)));

        foreach (self::PIPELINE_ORDER as $id) {
            $step = self::FUNNEL[$id] ?? null;
            if ($step === null) continue;
            $isFormula = isset($step['formula']) && ($step['resolver'] ?? 'resolveNoop') === 'resolveNoop';
            $pipeline[] = [
                'id'          => $id,
                'label'       => $step['label'] ?? $id,
                'color'       => $step['color'] ?? '#6b7280',
                'major'       => !empty($step['major']),
                'count'       => null,
                'ca'          => null,
                'hasDetails'  => isset($step['details']),
                'formulaOnly' => $isFormula,
                'formula'     => $step['formula'] ?? null,
                'exits'       => $resolveBranches($step['exits'] ?? []),
                'entries'     => $resolveBranches($step['entries'] ?? []),
                'topExits'    => $resolveBranches($step['top_exits'] ?? []),
            ];
        }
        return $pipeline;
    }

    public function getPipelineDefinition(array $stages): array
    {
        $counts = [];
        foreach ($stages as $s) $counts[$s['id']] = (int) ($s['count'] ?? 0);

        $stagesByKey = array_column($stages, null, 'id');
        $pipeline = [];

        $resolveBranches = function (array $branchIds) use ($counts): array {
            $out = [];
            foreach ($branchIds as $bid) {
                $bdef = self::FUNNEL[$bid] ?? null;
                if ($bdef === null) continue;
                $branchCount = isset($bdef['formula'])
                    ? self::evalFormula($bdef['formula'], $counts)
                    : ($counts[$bid] ?? 0);
                $entry = [
                    'id'    => $bid,
                    'label' => $bdef['label'] ?? $bid,
                    'color' => $bdef['color'] ?? '#6b7280',
                    'type'  => $bdef['type'] ?? 'exit',
                    'count' => $branchCount,
                ];
                if (isset($bdef['formula'])) $entry['formula'] = $bdef['formula'];
                $out[] = $entry;
            }
            return $out;
        };

        foreach (self::PIPELINE_ORDER as $id) {
            $step = self::FUNNEL[$id] ?? null;
            if ($step === null) continue;

            $count = isset($step['formula'])
                ? self::evalFormula($step['formula'], $counts)
                : ($counts[$id] ?? 0);

            $pipeline[] = [
                'id'       => $id,
                'label'    => $step['label'] ?? $id,
                'color'    => $step['color'] ?? '#6b7280',
                'major'    => !empty($step['major']),
                'count'    => $count,
                'exits'    => $resolveBranches($step['exits'] ?? []),
                'entries'  => $resolveBranches($step['entries'] ?? []),
                'topExits' => $resolveBranches($step['top_exits'] ?? []),
                'ca'       => $stagesByKey[$id]['ca'] ?? null,
            ];
        }
        return $pipeline;
    }

    private static function evalFormula(string $formula, array $counts): int
    {
        $tokens = preg_split('/\s+/', trim($formula));
        if (count($tokens) === 1) return $counts[$tokens[0]] ?? 0;
        $result = $counts[$tokens[0]] ?? 0;
        for ($i = 1; $i < count($tokens) - 1; $i += 2) {
            $op = $tokens[$i];
            $val = $counts[$tokens[$i + 1]] ?? 0;
            $result = $op === '+' ? $result + $val : $result - $val;
        }
        return max(0, $result);
    }

    public function getInjectionStats(string $dateStart, string $dateEnd, array $sourceIds = [], array $crmTypeIds = []): array
    {
        if ($this->injectionStatsCache !== null) return $this->injectionStatsCache;
        if ($dateStart === '' || $dateEnd === '') return $this->injectionStatsCache = ['total' => 0, 'doublons' => 0, 'frauduleux' => 0];

        $ds = $this->esc($dateStart);
        $de = $this->esc($dateEnd);
        $dateFilter = "it.date BETWEEN '{$ds}' AND '{$de} 23:59:59'";
        $srcFilter = $this->injectionSourceFilter($sourceIds);
        $typeJoin = '';
        $typeFilter = '';
        if ($crmTypeIds !== []) {
            $typeJoin = "INNER JOIN iso_contacts c ON c.id_contact = it.id_entity AND it.table_entity = 'Contacts'
                         INNER JOIN iso_projects p ON p.id_contact = c.id_contact";
            $typeFilter = ' AND ' . $this->buildTypeDossierFilter($crmTypeIds);
        }
        $row = $this->fetchOne(
            "SELECT COUNT(DISTINCT it.id_injection_track) AS total,
                    COUNT(DISTINCT CASE WHEN it.is_doublon = 1 THEN it.id_injection_track END) AS doublons,
                    COUNT(DISTINCT CASE WHEN it.is_fraudulent = 1 THEN it.id_injection_track END) AS frauduleux
             FROM iso_injections_track it {$typeJoin} WHERE {$dateFilter} {$srcFilter}{$typeFilter}"
        );
        return $this->injectionStatsCache = [
            'total'      => (int) ($row['total'] ?? 0),
            'doublons'   => (int) ($row['doublons'] ?? 0),
            'frauduleux' => (int) ($row['frauduleux'] ?? 0),
        ];
    }

    public function getFunnelStats(string $dateStart, string $dateEnd, string $sourceCondition = '', string $typeOpe = '', string $vendor = '', array $crmTypeIds = []): array
    {
        $where = $this->buildFilters($dateStart, $dateEnd, $sourceCondition, $typeOpe, $vendor, $crmTypeIds);
        $signeCond = self::stageCondition('signe');
        $dedup = $this->globalDedup($dateStart, $dateEnd, $typeOpe, $vendor, $crmTypeIds);
        $total = $this->fetchOne("SELECT COUNT(*) AS c FROM iso_projects p WHERE {$where} AND p.id_project IN ({$dedup})");
        $signed = $this->fetchOne("SELECT COUNT(*) AS c FROM iso_projects p WHERE {$signeCond} AND {$where} AND p.id_project IN ({$dedup})");
        $revenue = $this->fetchOne(
            "SELECT COALESCE(SUM(pr.global_ttc),0) AS v
             FROM iso_prestations pr
             INNER JOIN iso_projects p ON p.id_project = pr.id_project
             WHERE {$signeCond} AND {$where} AND p.id_project IN ({$dedup})"
        );

        return [
            'injection_count' => $this->getInjectionStats($dateStart, $dateEnd)['total'],
            'total_leads'     => (int) ($total['c'] ?? 0),
            'signed_count'    => (int) ($signed['c'] ?? 0),
            'total_ca'        => (float) ($revenue['v'] ?? 0),
            'conversion_rate' => ((int) ($total['c'] ?? 0)) > 0
                ? round((int) ($signed['c'] ?? 0) / (int) ($total['c'] ?? 0) * 100, 2)
                : 0,
        ];
    }

    public function getSources(string $dateStart, string $dateEnd, string $typeOpe, string $vendor, array $crmTypeIds = []): array
    {
        $where = $this->buildFilters($dateStart, $dateEnd, '', $typeOpe, $vendor, $crmTypeIds);
        $dedup = $this->globalDedup($dateStart, $dateEnd, $typeOpe, $vendor, $crmTypeIds);
        $sl = $this->sourceLabel();
        return $this->fetchAll(
            "SELECT {$sl} AS id, {$sl} AS name, COUNT(*) AS count
             FROM iso_projects p
             WHERE {$where} AND p.id_project IN ({$dedup})
             GROUP BY id
             ORDER BY count DESC"
        );
    }

    public function getTypesOpes(string $dateStart, string $dateEnd, string $sourceCondition, string $vendor, array $crmTypeIds = []): array
    {
        $where = $this->buildFilters($dateStart, $dateEnd, $sourceCondition, '', $vendor, $crmTypeIds);
        $dedup = $this->globalDedup($dateStart, $dateEnd, '', $vendor, $crmTypeIds);
        $types = $this->fetchAll("SELECT id_type_ope AS id, lib_type_ope AS label, name_type_ope AS name, TRIM(name_tot) AS name_tot FROM iso_types_opes WHERE to_display = 1 ORDER BY lib_type_ope");
        $validCols = $this->getPrestationColumns();

        $caseParts = [];
        $validTypes = [];
        foreach ($types as $t) {
            $col = $t['name_tot'];
            if ($col === '' || !preg_match('/^[a-zA-Z0-9_]+$/', $col) || !in_array($col, $validCols, true)) continue;
            $caseParts[] = "COUNT(DISTINCT CASE WHEN pr.{$col} > 0 THEN p.id_project END) AS `cnt_{$t['id']}`";
            $validTypes[] = $t;
        }
        if ($caseParts === []) return [];

        $row = $this->fetchOne(
            "SELECT " . implode(', ', $caseParts) . "
             FROM iso_projects p
             INNER JOIN iso_prestations pr ON pr.id_project = p.id_project
             WHERE {$where} AND p.id_project IN ({$dedup})"
        );

        $result = [];
        foreach ($validTypes as $t) {
            $count = (int) ($row["cnt_{$t['id']}"] ?? 0);
            if ($count > 0) {
                $result[] = ['id' => $t['id'], 'code' => $t['label'], 'name' => $t['name'], 'count' => $count];
            }
        }
        return $result;
    }

    public function getVendors(string $dateStart, string $dateEnd, string $sourceCondition, string $typeOpe, array $crmTypeIds = []): array
    {
        $where = $this->buildFilters($dateStart, $dateEnd, $sourceCondition, $typeOpe, '', $crmTypeIds);
        $dedup = $this->globalDedup($dateStart, $dateEnd, $typeOpe, '', $crmTypeIds);
        return $this->fetchAll(
            "SELECT v.id_vendor AS id, v.name_vendor AS name, COUNT(*) AS count
             FROM iso_projects p
             INNER JOIN iso_vendors v ON v.id_vendor = p.id_vendor
             WHERE p.id_vendor > 0 AND {$where} AND p.id_project IN ({$dedup})
             GROUP BY v.id_vendor, v.name_vendor
             ORDER BY count DESC"
        );
    }

    public function getFunnelBySource(string $dateStart, string $dateEnd, string $typeOpe, string $vendor, array $crmTypeIds = []): array
    {
        $where = $this->buildFilters($dateStart, $dateEnd, '', $typeOpe, $vendor, $crmTypeIds);
        $dedup = $this->globalDedup($dateStart, $dateEnd, $typeOpe, $vendor, $crmTypeIds);
        $sf = $this->signedDateFilter($dateStart, $dateEnd);

        $sl = $this->sourceLabel();
        $stageCases = $this->buildStageCaseWhens();
        $revJoin = $this->revenueJoin($sf);
        return $this->fetchAll(
            "SELECT {$sl} AS source_id, {$sl} AS source_name,
                    COUNT(*) AS total,
                    {$stageCases}
             FROM iso_projects p
             {$revJoin}
             WHERE {$where} AND p.id_project IN ({$dedup})
             GROUP BY source_id
             ORDER BY total DESC"
        );
    }

    public function getFunnelByVendor(string $dateStart, string $dateEnd, string $sourceCondition, string $typeOpe, array $crmTypeIds = []): array
    {
        $where = $this->buildFilters($dateStart, $dateEnd, $sourceCondition, $typeOpe, '', $crmTypeIds);
        $dedup = $this->globalDedup($dateStart, $dateEnd, $typeOpe, '', $crmTypeIds);
        $sf = $this->signedDateFilter($dateStart, $dateEnd);

        $stageCases = $this->buildStageCaseWhens();
        $revJoin = $this->revenueJoin($sf);
        return $this->fetchAll(
            "SELECT v.id_vendor AS vendor_id, v.name_vendor AS vendor_name,
                    COUNT(*) AS total,
                    {$stageCases}
             FROM iso_projects p
             INNER JOIN iso_vendors v ON v.id_vendor = p.id_vendor
             {$revJoin}
             WHERE p.id_vendor > 0 AND {$where} AND p.id_project IN ({$dedup})
             GROUP BY v.id_vendor, v.name_vendor
             ORDER BY total DESC"
        );
    }

    public function getStageDetails(string $stage, string $dateStart, string $dateEnd, string $sourceCondition, string $typeOpe, string $vendor, array $crmTypeIds = [], int $page = 1, int $perPage = 50, array $sourceIds = []): array
    {
        $def = self::FUNNEL[$stage] ?? null;
        $detailsMethod = $def['details'] ?? null;
        if ($def === null || $detailsMethod === null) {
            return ['total' => 0, 'rows' => [], 'page' => $page, 'per_page' => $perPage];
        }

        $ctx = [
            'where'     => $this->buildFilters($dateStart, $dateEnd, $sourceCondition, $typeOpe, $vendor, $crmTypeIds),
            'dedup'     => $this->globalDedup($dateStart, $dateEnd, $typeOpe, $vendor, $crmTypeIds),
            'dateStart' => $dateStart,
            'dateEnd'   => $dateEnd,
            'sourceIds' => $sourceIds,
        ];
        return $this->$detailsMethod($stage, $def, $ctx, $page, $perPage);
    }

    // ── Stage details ───────────────────────────────────────────────────

    private function detailsCrm(string $stage, array $def, array $ctx, int $page, int $perPage): array
    {
        $cond = self::stageCondition($stage);
        $caType = $def['ca_filter'] ?? 'signed';
        $caFilter = match ($caType) {
            'devis' => "AND pr.date_devis != '0000-00-00'",
            'pose'  => "AND pr.date_pose != '0000-00-00'",
            default => "AND pr.date_devis_signed != '0000-00-00 00:00:00'",
        };

        $countRow = $this->fetchOne("SELECT COUNT(*) AS total FROM iso_projects p WHERE {$cond} AND {$ctx['where']} AND p.id_project IN ({$ctx['dedup']})");
        $total = (int) ($countRow['total'] ?? 0);

        $offset = ($page - 1) * $perPage;
        $rows = $this->fetchAll(
            "SELECT p.id_project AS id, p.name_project AS name,
                    CONCAT(co.first_name, ' ', co.last_name) AS client,
                    CONCAT(COALESCE(co.post_code,''), ' ', COALESCE(co.city,'')) AS location,
                    p.date_create AS date,
                    (SELECT COALESCE(SUM(pr.global_ttc),0) FROM iso_prestations pr WHERE pr.id_project = p.id_project {$caFilter}) AS ca,
                    {$this->sourceLabel()} AS source,
                    p.type_dossier AS type,
                    v.name_vendor AS vendor,
                    sc.name_status_com AS status
             FROM iso_projects p
             LEFT JOIN iso_contacts co ON co.id_contact = p.id_contact
             LEFT JOIN iso_vendors v ON v.id_vendor = p.id_vendor
             LEFT JOIN iso_status_com sc ON sc.id_status_com = p.id_status_com
             WHERE {$cond} AND {$ctx['where']} AND p.id_project IN ({$ctx['dedup']})
             GROUP BY p.id_project
             ORDER BY p.date_create DESC
             LIMIT {$perPage} OFFSET {$offset}"
        );
        return ['total' => $total, 'rows' => $rows, 'page' => $page, 'per_page' => $perPage];
    }

    private function detailsInjection(string $stage, array $def, array $ctx, int $page, int $perPage): array
    {
        return $this->getInjectionDetails($stage, $ctx['dateStart'], $ctx['dateEnd'], $page, $perPage, $ctx['sourceIds']);
    }

    private function detailsApiPub(string $stage, array $def, array $ctx, int $page, int $perPage): array
    {
        if ($ctx['dateStart'] === '' || $ctx['dateEnd'] === '') {
            return ['total' => 0, 'rows' => [], 'page' => $page, 'per_page' => $perPage];
        }
        $ds = $this->esc($ctx['dateStart']);
        $de = $this->esc($ctx['dateEnd']);
        $dateFilter = "it.date BETWEEN '{$ds}' AND '{$de} 23:59:59'";
        $utmFilter = "AND (it.utm_source IN ('google','google_ads','Google','facebook','facebook_ads','Facebook','Meta','meta','fb','ig','pmax','bing','bing_ads','tiktok','tiktok_ads') OR (it.gclid IS NOT NULL AND it.gclid != '') OR (it.msclkid IS NOT NULL AND it.msclkid != ''))";

        $countRow = $this->fetchOne("SELECT COUNT(*) AS total FROM iso_injections_track it WHERE {$dateFilter} {$utmFilter}");
        $total = (int) ($countRow['total'] ?? 0);

        $offset = ($page - 1) * $perPage;
        $rows = $this->fetchAll(
            "SELECT it.id_injection_track AS id,
                    CONCAT(COALESCE(it.first_name,''), ' ', COALESCE(it.last_name,'')) AS client,
                    it.tel1 AS phone,
                    it.email,
                    it.source_page AS source,
                    it.utm_source,
                    it.utm_campain AS utm_campaign,
                    it.date,
                    it.is_doublon,
                    it.is_fraudulent,
                    COALESCE(it.details_fraudulent,'') AS fraud_details
             FROM iso_injections_track it
             WHERE {$dateFilter} {$utmFilter}
             ORDER BY it.date DESC
             LIMIT {$perPage} OFFSET {$offset}"
        );
        return ['total' => $total, 'rows' => $this->mapInjectionRows($rows), 'page' => $page, 'per_page' => $perPage];
    }

    private function detailsInjectionDoublon(string $stage, array $def, array $ctx, int $page, int $perPage): array
    {
        return $this->getInjectionDetails('injection_doublon', $ctx['dateStart'], $ctx['dateEnd'], $page, $perPage, $ctx['sourceIds']);
    }

    private function detailsInjectionFrauduleux(string $stage, array $def, array $ctx, int $page, int $perPage): array
    {
        return $this->getInjectionDetails('injection_frauduleux', $ctx['dateStart'], $ctx['dateEnd'], $page, $perPage, $ctx['sourceIds']);
    }

    private function getInjectionDetails(string $stage, string $dateStart, string $dateEnd, int $page, int $perPage, array $sourceIds = []): array
    {
        if ($dateStart === '' || $dateEnd === '') {
            return ['total' => 0, 'rows' => [], 'page' => $page, 'per_page' => $perPage];
        }
        $ds = $this->esc($dateStart);
        $de = $this->esc($dateEnd);
        $dateFilter = "it.date BETWEEN '{$ds}' AND '{$de} 23:59:59'";
        $srcFilter = $this->injectionSourceFilter($sourceIds);
        $extraFilter = match ($stage) {
            'injection_doublon'    => "AND it.is_doublon = 1",
            'injection_frauduleux' => "AND it.is_fraudulent = 1",
            default                => '',
        };

        $countRow = $this->fetchOne("SELECT COUNT(*) AS total FROM iso_injections_track it WHERE {$dateFilter} {$srcFilter} {$extraFilter}");
        $total = (int) ($countRow['total'] ?? 0);

        $offset = ($page - 1) * $perPage;
        $rows = $this->fetchAll(
            "SELECT it.id_injection_track AS id,
                    CONCAT(COALESCE(it.first_name,''), ' ', COALESCE(it.last_name,'')) AS client,
                    it.tel1 AS phone,
                    it.email,
                    it.source_page AS source,
                    it.utm_source,
                    it.utm_campain AS utm_campaign,
                    it.date,
                    it.is_doublon,
                    it.is_fraudulent,
                    COALESCE(it.details_fraudulent,'') AS fraud_details
             FROM iso_injections_track it
             WHERE {$dateFilter} {$srcFilter} {$extraFilter}
             ORDER BY it.date DESC
             LIMIT {$perPage} OFFSET {$offset}"
        );
        return ['total' => $total, 'rows' => $this->mapInjectionRows($rows), 'page' => $page, 'per_page' => $perPage];
    }

    private function mapInjectionRows(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'id'           => (int) $r['id'],
                'name'         => '',
                'client'       => trim((string) ($r['client'] ?? '')),
                'location'     => '',
                'date'         => $r['date'] ?? '',
                'ca'           => null,
                'source'       => $r['utm_source'] ?: $r['source'] ?: '',
                'type'         => '',
                'vendor'       => '',
                'status'       => $r['is_fraudulent'] ? 'fraudulent' : ($r['is_doublon'] ? 'duplicate' : 'injected'),
                'phone'        => $r['phone'] ?? '',
                'email'        => $r['email'] ?? '',
                'utm_campaign' => $r['utm_campaign'] ?? '',
            ];
        }
        return $out;
    }

    public function getConversionDistribution(string $dateStart, string $dateEnd, string $dimension, array $crmTypeIds = []): array
    {
        $where = $this->buildFilters($dateStart, $dateEnd, '', '', '', $crmTypeIds);
        $signeCond = self::stageCondition('signe');
        $groupExpr = match ($dimension) {
            'day_of_week' => 'DAYOFWEEK(p.date_create)',
            'hour'        => 'HOUR(p.date_create)',
            'month'       => 'MONTH(p.date_create)',
            default       => 'MONTH(p.date_create)',
        };

        $rows = $this->fetchAll(
            "SELECT {$groupExpr} AS dim_key,
                    COUNT(*) AS total,
                    SUM(CASE WHEN {$signeCond} THEN 1 ELSE 0 END) AS signed
             FROM iso_projects p
             WHERE {$where}
             GROUP BY dim_key
             ORDER BY dim_key"
        );

        $dayLabels = [1 => 'Sun', 2 => 'Mon', 3 => 'Tue', 4 => 'Wed', 5 => 'Thu', 6 => 'Fri', 7 => 'Sat'];
        $monthLabels = [1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr', 5 => 'May', 6 => 'Jun', 7 => 'Jul', 8 => 'Aug', 9 => 'Sep', 10 => 'Oct', 11 => 'Nov', 12 => 'Dec'];

        foreach ($rows as &$r) {
            $k = (int) $r['dim_key'];
            $r['label'] = match ($dimension) {
                'day_of_week' => $dayLabels[$k] ?? (string) $k,
                'hour'        => str_pad((string) $k, 2, '0', STR_PAD_LEFT) . 'h',
                'month'       => $monthLabels[$k] ?? (string) $k,
                default       => (string) $k,
            };
            $r['conversion_rate'] = (int) $r['total'] > 0
                ? round((int) $r['signed'] / (int) $r['total'] * 100, 2)
                : 0;
        }
        return $rows;
    }

    public function getConversionByYears(string $typeOpe): array
    {
        $typeWhere = $this->typeOpeJoin($typeOpe);
        $signeCond = self::stageCondition('signe');
        $signedOnly = "AND pr.date_devis_signed != '0000-00-00 00:00:00'";
        $rows = $this->fetchAll(
            "SELECT YEAR(p.date_create) AS year,
                    COUNT(*) AS total,
                    SUM(CASE WHEN {$signeCond} THEN 1 ELSE 0 END) AS signed,
                    COALESCE(SUM(CASE WHEN {$signeCond} THEN (SELECT COALESCE(SUM(pr.global_ttc),0) FROM iso_prestations pr WHERE pr.id_project = p.id_project {$signedOnly}) ELSE 0 END), 0) AS revenue
             FROM iso_projects p
             {$typeWhere['join']}
             WHERE YEAR(p.date_create) >= 2020 {$typeWhere['where']}
             GROUP BY YEAR(p.date_create)
             ORDER BY year"
        );
        foreach ($rows as &$r) {
            $r['conversion_rate'] = (int) $r['total'] > 0 ? round((int) $r['signed'] / (int) $r['total'] * 100, 2) : 0;
        }
        return $rows;
    }

    public function getConversionByMonths(string $year, string $typeOpe): array
    {
        $y = $this->esc($year);
        $typeWhere = $this->typeOpeJoin($typeOpe);
        $signeCond = self::stageCondition('signe');
        $signedOnly = "AND pr.date_devis_signed != '0000-00-00 00:00:00'";
        $rows = $this->fetchAll(
            "SELECT MONTH(p.date_create) AS month,
                    COUNT(*) AS total,
                    SUM(CASE WHEN {$signeCond} THEN 1 ELSE 0 END) AS signed,
                    COALESCE(SUM(CASE WHEN {$signeCond} THEN (SELECT COALESCE(SUM(pr.global_ttc),0) FROM iso_prestations pr WHERE pr.id_project = p.id_project {$signedOnly}) ELSE 0 END), 0) AS revenue
             FROM iso_projects p
             {$typeWhere['join']}
             WHERE YEAR(p.date_create) = '{$y}' {$typeWhere['where']}
             GROUP BY MONTH(p.date_create)
             ORDER BY month"
        );
        $months = ['', 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        foreach ($rows as &$r) {
            $r['month_name'] = $months[(int) $r['month']] ?? '';
            $r['conversion_rate'] = (int) $r['total'] > 0 ? round((int) $r['signed'] / (int) $r['total'] * 100, 2) : 0;
        }
        return $rows;
    }

    public function getConversionByWeeks(string $year, string $month, string $typeOpe): array
    {
        $y = $this->esc($year);
        $m = $this->esc($month);
        $typeWhere = $this->typeOpeJoin($typeOpe);
        $signeCond = self::stageCondition('signe');
        $signedOnly = "AND pr.date_devis_signed != '0000-00-00 00:00:00'";
        $rows = $this->fetchAll(
            "SELECT WEEK(p.date_create, 1) AS week,
                    MIN(DATE(p.date_create)) AS week_start,
                    COUNT(*) AS total,
                    SUM(CASE WHEN {$signeCond} THEN 1 ELSE 0 END) AS signed,
                    COALESCE(SUM(CASE WHEN {$signeCond} THEN (SELECT COALESCE(SUM(pr.global_ttc),0) FROM iso_prestations pr WHERE pr.id_project = p.id_project {$signedOnly}) ELSE 0 END), 0) AS revenue
             FROM iso_projects p
             {$typeWhere['join']}
             WHERE YEAR(p.date_create) = '{$y}' AND MONTH(p.date_create) = '{$m}' {$typeWhere['where']}
             GROUP BY WEEK(p.date_create, 1)
             ORDER BY week"
        );
        foreach ($rows as &$r) {
            $r['conversion_rate'] = (int) $r['total'] > 0 ? round((int) $r['signed'] / (int) $r['total'] * 100, 2) : 0;
        }
        return $rows;
    }

    public function getConversionTypes(): array
    {
        return $this->fetchAll(
            "SELECT id_type_ope, lib_type_ope, name_type_ope FROM iso_types_opes WHERE to_display = 1 ORDER BY id_type_ope"
        );
    }

    private const COMMERCIAL_CATEGORY_EXPR = "CASE WHEN t.is_big_account > 0 THEN 'grand_compte' WHEN t.id_affiliate > 0 THEN 'affilie' ELSE 'interne' END";
    private const CRMUSER_NAME_EXPR = "CASE WHEN cu.first_name_user != '' AND cu.last_name_user != '' THEN CONCAT(cu.first_name_user, ' ', cu.last_name_user) WHEN cu.user_name != '' THEN cu.user_name ELSE cu.email END";

    public function getSalesCategories(): array
    {
        return $this->fetchAll(
            "SELECT
                " . self::COMMERCIAL_CATEGORY_EXPR . " AS id,
                " . self::COMMERCIAL_CATEGORY_EXPR . " AS name,
                COUNT(DISTINCT cu.id_crmuser) AS nb_users
             FROM iso_crmusers cu
             LEFT JOIN iso_teams t ON t.id_team = cu.id_team
             WHERE cu.id_crmuser > 0
             GROUP BY id
             ORDER BY nb_users DESC"
        );
    }

    public function getSalesPerformance(string $dateStart, string $dateEnd, string $typeOpe = '', string $groupBy = 'commercial', array $crmTypeIds = [], string $commercialCategory = '', string $sourceCondition = ''): array
    {
        $where = $this->buildFilters($dateStart, $dateEnd, $sourceCondition, $typeOpe, '', $crmTypeIds);
        $dedup = $this->globalDedup($dateStart, $dateEnd, $typeOpe, '', $crmTypeIds);
        $devisEnvCond = self::stageCondition('devis_envoye');
        $signeCond = self::stageCondition('signe');
        $retracteCond = self::stageCondition('retracte');
        $poseCond = self::stageCondition('pose');
        $typeWhere = $this->typeOpeJoin($typeOpe);

        $isCommercial = $groupBy === 'commercial';
        $joinClause = $isCommercial
            ? "INNER JOIN iso_crmusers cu ON cu.id_crmuser = p.id_crmuser LEFT JOIN iso_teams t ON t.id_team = cu.id_team"
            : "INNER JOIN iso_vendors v ON v.id_vendor = p.id_vendor";
        $idCol = $isCommercial ? 'cu.id_crmuser' : 'v.id_vendor';
        $nameCol = $isCommercial ? self::CRMUSER_NAME_EXPR : 'v.name_vendor';
        $filterClause = $isCommercial ? "p.id_crmuser > 0" : "p.id_vendor > 0";

        if ($isCommercial && $commercialCategory !== '') {
            $catExpr = self::COMMERCIAL_CATEGORY_EXPR;
            $filterClause .= " AND {$catExpr} = '{$this->esc($commercialCategory)}'";
        }

        $catSelect = $isCommercial ? ", " . self::COMMERCIAL_CATEGORY_EXPR . " AS entity_category" : "";

        $sql = "SELECT
                    {$idCol} AS entity_id,
                    {$nameCol} AS entity_name
                    {$catSelect},
                    COUNT(*) AS leads_assigned,
                    SUM(CASE WHEN {$devisEnvCond} THEN 1 ELSE 0 END) AS quotes_sent,
                    SUM(CASE WHEN {$signeCond} THEN 1 ELSE 0 END) AS quotes_signed,
                    COALESCE(SUM(CASE WHEN {$devisEnvCond} THEN (
                        SELECT COALESCE(SUM(pr.global_ttc),0) FROM iso_prestations pr
                        WHERE pr.id_project = p.id_project AND pr.date_devis != '0000-00-00'
                    ) ELSE 0 END), 0) AS ca_sent,
                    COALESCE(SUM(CASE WHEN {$signeCond} THEN (
                        SELECT COALESCE(SUM(pr.global_ttc),0) FROM iso_prestations pr
                        WHERE pr.id_project = p.id_project AND pr.date_devis_signed != '0000-00-00 00:00:00'
                    ) ELSE 0 END), 0) AS ca_signed,
                    AVG(CASE WHEN {$signeCond} THEN DATEDIFF(
                        (SELECT MIN(pr.date_devis_signed) FROM iso_prestations pr WHERE pr.id_project = p.id_project AND pr.date_devis_signed != '0000-00-00 00:00:00'),
                        (SELECT MIN(pr.date_devis) FROM iso_prestations pr WHERE pr.id_project = p.id_project AND pr.date_devis != '0000-00-00')
                    ) ELSE NULL END) AS avg_close_days,
                    SUM(CASE WHEN {$devisEnvCond} AND NOT ({$signeCond}) THEN 1 ELSE 0 END) AS quotes_pending,
                    AVG(CASE WHEN {$devisEnvCond} AND NOT ({$signeCond}) THEN DATEDIFF(
                        NOW(),
                        (SELECT MIN(pr.date_devis) FROM iso_prestations pr WHERE pr.id_project = p.id_project AND pr.date_devis != '0000-00-00')
                    ) ELSE NULL END) AS avg_pending_days,
                    SUM(CASE WHEN {$retracteCond} THEN 1 ELSE 0 END) AS quotes_retracted,
                    COALESCE(SUM(CASE WHEN {$poseCond} THEN (
                        SELECT COALESCE(SUM(pr.global_ttc),0) FROM iso_prestations pr
                        WHERE pr.id_project = p.id_project AND pr.date_pose != '0000-00-00'
                    ) ELSE 0 END), 0) AS ca_installed
                FROM iso_projects p
                {$joinClause}
                {$typeWhere['join']}
                WHERE {$filterClause} AND {$where} AND p.id_project IN ({$dedup}) {$typeWhere['where']}
                GROUP BY {$idCol}, {$nameCol}
                ORDER BY quotes_signed DESC";
        $rows = $this->fetchAll($sql);

        $unassignedLabel = $isCommercial ? 'Unassigned (no sales)' : 'Unassigned (no vendor)';
        $unassignedFilter = $isCommercial ? "p.id_crmuser = 0" : "p.id_vendor = 0";
        $unSql = "SELECT
                    COUNT(*) AS leads_assigned,
                    SUM(CASE WHEN {$devisEnvCond} THEN 1 ELSE 0 END) AS quotes_sent,
                    SUM(CASE WHEN {$signeCond} THEN 1 ELSE 0 END) AS quotes_signed,
                    COALESCE(SUM(CASE WHEN {$devisEnvCond} THEN (
                        SELECT COALESCE(SUM(pr.global_ttc),0) FROM iso_prestations pr
                        WHERE pr.id_project = p.id_project AND pr.date_devis != '0000-00-00'
                    ) ELSE 0 END), 0) AS ca_sent,
                    COALESCE(SUM(CASE WHEN {$signeCond} THEN (
                        SELECT COALESCE(SUM(pr.global_ttc),0) FROM iso_prestations pr
                        WHERE pr.id_project = p.id_project AND pr.date_devis_signed != '0000-00-00 00:00:00'
                    ) ELSE 0 END), 0) AS ca_signed,
                    AVG(CASE WHEN {$signeCond} THEN DATEDIFF(
                        (SELECT MIN(pr.date_devis_signed) FROM iso_prestations pr WHERE pr.id_project = p.id_project AND pr.date_devis_signed != '0000-00-00 00:00:00'),
                        (SELECT MIN(pr.date_devis) FROM iso_prestations pr WHERE pr.id_project = p.id_project AND pr.date_devis != '0000-00-00')
                    ) ELSE NULL END) AS avg_close_days,
                    SUM(CASE WHEN {$devisEnvCond} AND NOT ({$signeCond}) THEN 1 ELSE 0 END) AS quotes_pending,
                    AVG(CASE WHEN {$devisEnvCond} AND NOT ({$signeCond}) THEN DATEDIFF(
                        NOW(),
                        (SELECT MIN(pr.date_devis) FROM iso_prestations pr WHERE pr.id_project = p.id_project AND pr.date_devis != '0000-00-00')
                    ) ELSE NULL END) AS avg_pending_days,
                    SUM(CASE WHEN {$retracteCond} THEN 1 ELSE 0 END) AS quotes_retracted,
                    COALESCE(SUM(CASE WHEN {$poseCond} THEN (
                        SELECT COALESCE(SUM(pr.global_ttc),0) FROM iso_prestations pr
                        WHERE pr.id_project = p.id_project AND pr.date_pose != '0000-00-00'
                    ) ELSE 0 END), 0) AS ca_installed
                FROM iso_projects p
                {$typeWhere['join']}
                WHERE {$unassignedFilter} AND {$where} AND p.id_project IN ({$dedup}) {$typeWhere['where']}";
        $unRow = ($isCommercial && $commercialCategory !== '') ? [] : ($this->fetchOne($unSql) ?? []);
        if ((int)($unRow['leads_assigned'] ?? 0) > 0) {
            $unRow['entity_id'] = '__unassigned__';
            $unRow['entity_name'] = $unassignedLabel;
            if ($isCommercial) $unRow['entity_category'] = '';
            $unRow['avg_close_days']   = isset($unRow['avg_close_days']) ? round((float)$unRow['avg_close_days'], 1) : null;
            $unRow['avg_pending_days'] = isset($unRow['avg_pending_days']) ? round((float)$unRow['avg_pending_days'], 1) : null;
            $rows[] = $unRow;
        }

        $globalLeads = 0;
        $globalSigned = 0;
        foreach ($rows as $r) {
            $globalLeads  += (int)$r['leads_assigned'];
            $globalSigned += (int)$r['quotes_signed'];
        }
        $globalRate = $globalLeads > 0 ? $globalSigned / $globalLeads : 0;
        $priorWeight = 15;

        foreach ($rows as &$r) {
            $leads  = (int)$r['leads_assigned'];
            $signed = (int)$r['quotes_signed'];
            $r['conversion_rate']    = $leads > 0 ? round($signed / $leads * 100, 2) : 0;
            $r['adjusted_rate']      = round(($signed + $priorWeight * $globalRate) / ($leads + $priorWeight) * 100, 2);
            $r['avg_close_days']     = $r['avg_close_days']   !== null ? round((float)$r['avg_close_days'], 1) : null;
            $r['avg_pending_days']   = $r['avg_pending_days'] !== null ? round((float)$r['avg_pending_days'], 1) : null;
        }

        $catTotFilter = ($isCommercial && $commercialCategory !== '')
            ? " AND EXISTS (SELECT 1 FROM iso_crmusers cu2 LEFT JOIN iso_teams t2 ON t2.id_team = cu2.id_team WHERE cu2.id_crmuser = p.id_crmuser AND " . str_replace(['t.', 'cu.'], ['t2.', 'cu2.'], self::COMMERCIAL_CATEGORY_EXPR) . " = '{$this->esc($commercialCategory)}')"
            : '';

        $totSql = "SELECT
                    COUNT(*) AS leads_assigned,
                    SUM(CASE WHEN {$devisEnvCond} THEN 1 ELSE 0 END) AS quotes_sent,
                    SUM(CASE WHEN {$signeCond} THEN 1 ELSE 0 END) AS quotes_signed,
                    COALESCE(SUM(CASE WHEN {$devisEnvCond} THEN (
                        SELECT COALESCE(SUM(pr.global_ttc),0) FROM iso_prestations pr
                        WHERE pr.id_project = p.id_project AND pr.date_devis != '0000-00-00'
                    ) ELSE 0 END), 0) AS ca_sent,
                    COALESCE(SUM(CASE WHEN {$signeCond} THEN (
                        SELECT COALESCE(SUM(pr.global_ttc),0) FROM iso_prestations pr
                        WHERE pr.id_project = p.id_project AND pr.date_devis_signed != '0000-00-00 00:00:00'
                    ) ELSE 0 END), 0) AS ca_signed,
                    AVG(CASE WHEN {$signeCond} THEN DATEDIFF(
                        (SELECT MIN(pr.date_devis_signed) FROM iso_prestations pr WHERE pr.id_project = p.id_project AND pr.date_devis_signed != '0000-00-00 00:00:00'),
                        (SELECT MIN(pr.date_devis) FROM iso_prestations pr WHERE pr.id_project = p.id_project AND pr.date_devis != '0000-00-00')
                    ) ELSE NULL END) AS avg_close_days,
                    SUM(CASE WHEN {$devisEnvCond} AND NOT ({$signeCond}) THEN 1 ELSE 0 END) AS quotes_pending,
                    SUM(CASE WHEN {$retracteCond} THEN 1 ELSE 0 END) AS quotes_retracted,
                    COALESCE(SUM(CASE WHEN {$poseCond} THEN (
                        SELECT COALESCE(SUM(pr.global_ttc),0) FROM iso_prestations pr
                        WHERE pr.id_project = p.id_project AND pr.date_pose != '0000-00-00'
                    ) ELSE 0 END), 0) AS ca_installed
                FROM iso_projects p
                {$typeWhere['join']}
                WHERE {$where} AND p.id_project IN ({$dedup}) {$typeWhere['where']}{$catTotFilter}";

        $totals = $this->fetchOne($totSql) ?? [];
        $tLeads = (int)($totals['leads_assigned'] ?? 0);
        $tSigned = (int)($totals['quotes_signed'] ?? 0);
        $totals['conversion_rate'] = $tLeads > 0 ? round($tSigned / $tLeads * 100, 2) : 0;
        $totals['avg_close_days']  = isset($totals['avg_close_days']) ? round((float)$totals['avg_close_days'], 1) : null;

        $result = ['rows' => $rows, 'totals' => $totals, 'group_by' => $groupBy];

        if ($sourceCondition !== '' || $crmTypeIds !== []) {
            $whereBase = $this->buildFilters($dateStart, $dateEnd, '', $typeOpe, '', []);
            $dedupBase = $this->globalDedup($dateStart, $dateEnd, $typeOpe, '', []);
            $base = $this->fetchOne(
                "SELECT
                    COUNT(*) AS leads_assigned,
                    SUM(CASE WHEN {$devisEnvCond} THEN 1 ELSE 0 END) AS quotes_sent,
                    SUM(CASE WHEN {$signeCond} THEN 1 ELSE 0 END) AS quotes_signed,
                    COALESCE(SUM(CASE WHEN {$signeCond} THEN (
                        SELECT COALESCE(SUM(pr.global_ttc),0) FROM iso_prestations pr
                        WHERE pr.id_project = p.id_project AND pr.date_devis_signed != '0000-00-00 00:00:00'
                    ) ELSE 0 END), 0) AS ca_signed,
                    SUM(CASE WHEN {$devisEnvCond} AND NOT ({$signeCond}) THEN 1 ELSE 0 END) AS quotes_pending,
                    SUM(CASE WHEN {$retracteCond} THEN 1 ELSE 0 END) AS quotes_retracted,
                    COALESCE(SUM(CASE WHEN {$poseCond} THEN (
                        SELECT COALESCE(SUM(pr.global_ttc),0) FROM iso_prestations pr
                        WHERE pr.id_project = p.id_project AND pr.date_pose != '0000-00-00'
                    ) ELSE 0 END), 0) AS ca_installed
                FROM iso_projects p
                {$typeWhere['join']}
                WHERE {$whereBase} AND p.id_project IN ({$dedupBase}) {$typeWhere['where']}"
            ) ?? [];
            $bLeads = (int)($base['leads_assigned'] ?? 0);
            $bSigned = (int)($base['quotes_signed'] ?? 0);
            $base['conversion_rate'] = $bLeads > 0 ? round($bSigned / $bLeads * 100, 2) : 0;
            $result['totals_base'] = $base;
        }
        return $result;
    }

    public function getSalesDetails(string $dateStart, string $dateEnd, string $filterId = '', string $typeOpe = '', string $sort = 'delay_desc', string $groupBy = 'commercial', int $page = 1, int $perPage = 50, array $crmTypeIds = [], string $commercialCategory = '', string $sourceCondition = '', string $stage = 'devis_envoye'): array
    {
        $vendorFilter = '';
        $extraWhere = '';
        if ($filterId !== '') {
            if ($groupBy === 'commercial') {
                $extraWhere = " AND p.id_crmuser = '{$this->esc($filterId)}'";
            } elseif ($filterId === '__unassigned__') {
                $extraWhere = $groupBy === 'commercial' ? " AND p.id_crmuser = 0" : " AND p.id_vendor = 0";
            } else {
                $vendorFilter = $filterId;
            }
        }
        if ($groupBy === 'commercial' && $commercialCategory !== '') {
            $extraWhere .= " AND EXISTS (SELECT 1 FROM iso_crmusers cu2 LEFT JOIN iso_teams t2 ON t2.id_team = cu2.id_team WHERE cu2.id_crmuser = p.id_crmuser AND " . str_replace(['t.', 'cu.'], ['t2.', 'cu2.'], self::COMMERCIAL_CATEGORY_EXPR) . " = '{$this->esc($commercialCategory)}')";
        }

        $where = $this->buildFilters($dateStart, $dateEnd, $sourceCondition, $typeOpe, $vendorFilter, $crmTypeIds);
        $dedup = $this->globalDedup($dateStart, $dateEnd, $typeOpe, $vendorFilter, $crmTypeIds);
        $signeCond = self::stageCondition('signe');
        $devisEnvCond = self::stageCondition('devis_envoye');

        $validStages = ['leads_entrants', 'devis_envoye', 'signe'];
        if (!in_array($stage, $validStages, true)) $stage = 'devis_envoye';

        if ($stage === 'leads_entrants') {
            $stageCond = '1=1';
            $joinPr = 'LEFT';
            $prFilter = '';
        } elseif ($stage === 'signe') {
            $stageCond = $signeCond;
            $joinPr = 'INNER';
            $prFilter = "AND pr.date_devis_signed != '0000-00-00 00:00:00'";
        } else {
            $stageCond = $devisEnvCond;
            $joinPr = 'INNER';
            $prFilter = "AND pr.date_devis != '0000-00-00'";
        }

        $countSql = $stage === 'leads_entrants'
            ? "SELECT COUNT(*) AS total FROM iso_projects p WHERE {$where}{$extraWhere} AND p.id_project IN ({$dedup})"
            : "SELECT COUNT(DISTINCT p.id_project) AS total FROM iso_projects p INNER JOIN iso_prestations pr ON pr.id_project = p.id_project WHERE {$stageCond} AND {$where}{$extraWhere} AND p.id_project IN ({$dedup}) {$prFilter}";
        $total = (int)(($this->fetchOne($countSql))['total'] ?? 0);

        $orderBy = match ($sort) {
            'delay_asc' => 'delay_days ASC',
            'ca_desc'   => 'ca DESC',
            'ca_asc'    => 'ca ASC',
            'date_asc'  => 'p.date_create ASC',
            'date_desc' => 'p.date_create DESC',
            default     => $stage === 'leads_entrants' ? 'p.date_create DESC' : 'delay_days DESC',
        };

        $offset = ($page - 1) * $perPage;
        $sql = "SELECT
                    p.id_project AS id,
                    p.name_project AS name,
                    CONCAT(co.first_name, ' ', co.last_name) AS client,
                    v.name_vendor AS vendor,
                    " . self::CRMUSER_NAME_EXPR . " AS commercial,
                    sc.name_status_com AS status,
                    p.date_create AS date_create,
                    MIN(NULLIF(pr.date_devis, '0000-00-00')) AS date_devis,
                    CASE WHEN {$signeCond} THEN MIN(NULLIF(pr.date_devis_signed, '0000-00-00 00:00:00')) ELSE NULL END AS date_signed,
                    COALESCE(SUM(pr.global_ttc), 0) AS ca,
                    CASE
                        WHEN {$signeCond} AND MIN(NULLIF(pr.date_devis_signed, '0000-00-00 00:00:00')) IS NOT NULL
                        THEN DATEDIFF(MIN(pr.date_devis_signed), MIN(NULLIF(pr.date_devis, '0000-00-00')))
                        WHEN MIN(NULLIF(pr.date_devis, '0000-00-00')) IS NOT NULL
                        THEN DATEDIFF(NOW(), MIN(pr.date_devis))
                        ELSE NULL
                    END AS delay_days,
                    CASE WHEN {$signeCond} THEN 'signed' WHEN {$devisEnvCond} THEN 'pending' ELSE 'lead' END AS quote_status
                FROM iso_projects p
                {$joinPr} JOIN iso_prestations pr ON pr.id_project = p.id_project
                LEFT JOIN iso_contacts co ON co.id_contact = p.id_contact
                LEFT JOIN iso_vendors v ON v.id_vendor = p.id_vendor
                LEFT JOIN iso_crmusers cu ON cu.id_crmuser = p.id_crmuser
                LEFT JOIN iso_status_com sc ON sc.id_status_com = p.id_status_com
                WHERE " . ($stage === 'leads_entrants' ? '1=1' : $stageCond) . " AND {$where}{$extraWhere} AND p.id_project IN ({$dedup})
                " . ($stage !== 'leads_entrants' ? $prFilter : '') . "
                GROUP BY p.id_project
                ORDER BY {$orderBy}
                LIMIT {$perPage} OFFSET {$offset}";

        return [
            'total'    => $total,
            'rows'     => $this->fetchAll($sql),
            'page'     => $page,
            'per_page' => $perPage,
        ];
    }

    public function getTreasuryPerformance(string $dateStart, string $dateEnd, string $groupBy = 'commercial'): array
    {
        $ds = $this->esc($dateStart);
        $de = $this->esc($dateEnd);
        $poseCond = self::stageCondition('pose');

        $dateFilter = ($dateStart !== '' && $dateEnd !== '')
            ? "pr.date_pose BETWEEN '{$ds}' AND '{$de}' AND pr.date_pose != '0000-00-00'"
            : "pr.date_pose != '0000-00-00'";

        $isCommercial = $groupBy === 'commercial';
        $joinEntity = $isCommercial
            ? "LEFT JOIN iso_crmusers cu ON cu.id_crmuser = p.id_crmuser"
            : "LEFT JOIN iso_vendors v ON v.id_vendor = p.id_vendor";
        $idCol = $isCommercial ? 'cu.id_crmuser' : 'v.id_vendor';
        $nameCol = $isCommercial ? self::CRMUSER_NAME_EXPR : 'v.name_vendor';

        $monthly = $this->fetchAll(
            "SELECT
                YEAR(pr.date_pose) AS y,
                MONTH(pr.date_pose) AS m,
                COUNT(DISTINCT p.id_project) AS nb_jobs,
                COALESCE(SUM(pr.global_ttc), 0) AS ca_installed,
                ROUND(AVG(pr.global_ttc), 0) AS avg_ca_per_item
             FROM iso_prestations pr
             INNER JOIN iso_projects p ON p.id_project = pr.id_project
             WHERE {$poseCond} AND {$dateFilter}
             GROUP BY YEAR(pr.date_pose), MONTH(pr.date_pose)
             ORDER BY YEAR(pr.date_pose), MONTH(pr.date_pose)"
        );

        $months = ['', 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        foreach ($monthly as &$row) {
            $row['label'] = ($months[(int)$row['m']] ?? '') . ' ' . $row['y'];
        }

        $entities = $this->fetchAll(
            "SELECT
                {$idCol} AS entity_id,
                {$nameCol} AS entity_name,
                COUNT(DISTINCT p.id_project) AS nb_jobs,
                COALESCE(SUM(pr.global_ttc), 0) AS ca_installed
             FROM iso_prestations pr
             INNER JOIN iso_projects p ON p.id_project = pr.id_project
             {$joinEntity}
             WHERE {$poseCond} AND {$dateFilter}
             GROUP BY {$idCol}, {$nameCol}
             ORDER BY ca_installed DESC"
        );

        $totalCa = 0;
        $totalJobs = 0;
        foreach ($monthly as $row) {
            $totalCa   += (float)$row['ca_installed'];
            $totalJobs += (int)$row['nb_jobs'];
        }

        return [
            'monthly'  => $monthly,
            'entities' => $entities,
            'totals'   => ['ca_installed' => $totalCa, 'nb_jobs' => $totalJobs],
            'group_by' => $groupBy,
        ];
    }

    public function getTreasuryDetails(string $dateStart, string $dateEnd, string $filterType = '', string $filterId = '', string $groupBy = 'commercial', string $sort = 'ca_desc', int $page = 1, int $perPage = 50): array
    {
        $ds = $this->esc($dateStart);
        $de = $this->esc($dateEnd);
        $poseCond = self::stageCondition('pose');

        $dateFilter = ($dateStart !== '' && $dateEnd !== '')
            ? "pr.date_pose BETWEEN '{$ds}' AND '{$de}' AND pr.date_pose != '0000-00-00'"
            : "pr.date_pose != '0000-00-00'";

        $extraWhere = '';
        if ($filterType === 'month' && $filterId !== '') {
            $parts = explode('-', $filterId);
            if (count($parts) === 2) {
                $extraWhere = " AND YEAR(pr.date_pose) = " . (int)$parts[0] . " AND MONTH(pr.date_pose) = " . (int)$parts[1];
            }
        } elseif ($filterType === 'entity' && $filterId !== '') {
            $col = $groupBy === 'commercial' ? 'p.id_crmuser' : 'p.id_vendor';
            $extraWhere = " AND {$col} = " . (int)$filterId;
        }

        $total = (int)(($this->fetchOne(
            "SELECT COUNT(DISTINCT p.id_project) AS total
             FROM iso_prestations pr
             INNER JOIN iso_projects p ON p.id_project = pr.id_project
             WHERE {$poseCond} AND {$dateFilter}{$extraWhere}"
        ))['total'] ?? 0);

        $orderBy = match ($sort) {
            'ca_asc'    => 'ca ASC',
            'date_asc'  => 'date_pose ASC',
            'date_desc' => 'date_pose DESC',
            default     => 'ca DESC',
        };

        $offset = ($page - 1) * $perPage;
        $rows = $this->fetchAll(
            "SELECT p.id_project AS id, p.name_project AS name,
                    CONCAT(co.first_name, ' ', co.last_name) AS client,
                    CONCAT(COALESCE(co.post_code,''), ' ', COALESCE(co.city,'')) AS location,
                    v.name_vendor AS vendor,
                    " . self::CRMUSER_NAME_EXPR . " AS commercial,
                    sc.name_status_com AS status,
                    MIN(pr.date_pose) AS date_pose,
                    COALESCE(SUM(pr.global_ttc), 0) AS ca
             FROM iso_prestations pr
             INNER JOIN iso_projects p ON p.id_project = pr.id_project
             LEFT JOIN iso_contacts co ON co.id_contact = p.id_contact
             LEFT JOIN iso_vendors v ON v.id_vendor = p.id_vendor
             LEFT JOIN iso_crmusers cu ON cu.id_crmuser = p.id_crmuser
             LEFT JOIN iso_status_com sc ON sc.id_status_com = p.id_status_com
             WHERE {$poseCond} AND {$dateFilter}{$extraWhere}
             GROUP BY p.id_project
             ORDER BY {$orderBy}
             LIMIT {$perPage} OFFSET {$offset}"
        );
        return ['total' => $total, 'rows' => $rows, 'page' => $page, 'per_page' => $perPage];
    }

    // ── Mappings sources / segments / type-dossier ──────────────────────

    private function injectionSourceFilter(array $sourceIds): string
    {
        if ($sourceIds === []) return '';
        if (in_array(-1, array_map('intval', $sourceIds), true)) return $this->injectionSourceOther();

        $map = [
            1 => "it.utm_source IN ('google','google_ads','Google')",
            2 => "it.utm_source IN ('facebook','facebook_ads','Facebook','Meta','meta','fb','ig')",
            4 => "it.source_page IN ('direct','agency-page','gmb','GMB')",
            6 => "it.source_page IN ('Compleo','MRG')",
            7 => "(it.utm_source IN ('google','google_ads','Google','facebook','facebook_ads','Facebook','Meta','meta','fb','ig','pmax','bing','bing_ads','tiktok','tiktok_ads') OR (it.gclid IS NOT NULL AND it.gclid != '') OR (it.msclkid IS NOT NULL AND it.msclkid != ''))",
        ];
        $conditions = [];
        foreach ($sourceIds as $id) {
            $cond = $map[(int) $id] ?? null;
            if ($cond !== null && !in_array($cond, $conditions, true)) $conditions[] = $cond;
        }
        return $conditions !== [] ? 'AND (' . implode(' OR ', $conditions) . ')' : '';
    }

    private function injectionSourceOther(): string
    {
        $allUtm = ['google','google_ads','Google','facebook','facebook_ads','Facebook','Meta','meta','fb','ig','pmax','bing','bing_ads','tiktok','tiktok_ads'];
        $allSp = ['direct','agency-page','gmb','GMB','Compleo','MRG'];
        $esc = fn(string $v) => "'" . $this->esc($v) . "'";
        return "AND (it.utm_source NOT IN (" . implode(',', array_map($esc, $allUtm)) . ") OR it.utm_source IS NULL OR it.utm_source = '')"
             . " AND (it.gclid IS NULL OR it.gclid = '')"
             . " AND (it.msclkid IS NULL OR it.msclkid = '')"
             . " AND (it.source_page NOT IN (" . implode(',', array_map($esc, $allSp)) . ") OR it.source_page IS NULL OR it.source_page = '')";
    }

    private function sourceConditionMapping(): array
    {
        $sl = $this->sourceLabel();
        return [
            1 => "({$sl} = 'Google Ads')",
            2 => "({$sl} = 'Facebook Ads')",
            4 => "({$sl} IN ('Direct','Page agence','Google My Business'))",
            6 => "({$sl} IN ('Compleo','MRG','Pub TV'))",
            7 => "({$sl} IN ('Google Ads','Facebook Ads','Bing Ads','TikTok Ads'))",
        ];
    }

    private const JARVIS_SEGMENT_MAPPING = [
        4  => [27],
        9  => [13],
        10 => [4],
        11 => [5, 6, 7],
        14 => [1, 2, 3, 4, 10, 22],
        15 => [5, 6, 7, 8, 10, 11],
        16 => [13, 18, 19, 26],
        13 => [1, 2, 3, 4, 5, 6, 7, 8, 10, 11, 13, 18, 19, 22, 26],
    ];

    private const JARVIS_ROOT_SEGMENT_IDS = [4, 13];

    public function resolveSourceIds(array $ids): string
    {
        if (in_array(-1, array_map('intval', $ids), true)) return $this->resolveSourceOther();
        $map = $this->sourceConditionMapping();
        $conditions = [];
        foreach ($ids as $id) {
            $cond = $map[(int) $id] ?? null;
            if ($cond !== null && !in_array($cond, $conditions, true)) $conditions[] = $cond;
        }
        return $conditions !== [] ? '(' . implode(' OR ', $conditions) . ')' : '';
    }

    private function resolveSourceOther(): string
    {
        $sl = $this->sourceLabel();
        $allKnown = ['Google Ads', 'Facebook Ads', 'Bing Ads', 'TikTok Ads', 'Direct', 'Page agence', 'Google My Business', 'Compleo', 'MRG', 'Pub TV'];
        $escaped = array_map(fn(string $v) => "'" . $this->esc($v) . "'", $allKnown);
        return "({$sl} NOT IN (" . implode(',', $escaped) . ") OR {$sl} IS NULL)";
    }

    public function resolveSegmentId(int $segmentId): array
    {
        return self::JARVIS_SEGMENT_MAPPING[$segmentId] ?? [];
    }

    public function resolveOtherSegmentIds(): array
    {
        $all = [];
        foreach (self::JARVIS_ROOT_SEGMENT_IDS as $rootId) {
            foreach (self::JARVIS_SEGMENT_MAPPING[$rootId] ?? [] as $id) $all[$id] = true;
        }
        return array_map('intval', array_keys($all));
    }

    private const SOURCE_MAP = [
        'google'       => 'Google Ads',
        'google_ads'   => 'Google Ads',
        'fb'           => 'Facebook Ads',
        'facebook'     => 'Facebook Ads',
        'facebook_ads' => 'Facebook Ads',
        'bing_ads'     => 'Bing Ads',
        'tiktok_ads'   => 'TikTok Ads',
        'direct'       => 'Direct',
        'agency-page'  => 'Page agence',
        'gmb'          => 'Google My Business',
        'GMB'          => 'Google My Business',
        'mail'         => 'E-mail',
    ];

    private const CAMPAIN_MAP = [
        'Google'                 => 'Google Ads',
        'Facebook'               => 'Facebook Ads',
        'Meta'                   => 'Facebook Ads',
        'Compleo'                => 'Compleo',
        'Appel entrant'          => 'Appel entrant',
        'Call'                   => 'Appel entrant',
        'IN'                     => 'Appel entrant',
        'MRG'                    => 'MRG',
        'Pub TV'                 => 'Pub TV',
        'Clients installés LED'  => 'Clients installés',
        'Clients installés PV'   => 'Clients installés',
    ];

    private function sourceLabel(): string
    {
        $whens = [];
        foreach (self::SOURCE_MAP as $key => $label) {
            $whens[] = "WHEN p.source = '{$key}' THEN '{$label}'";
        }
        foreach (self::CAMPAIN_MAP as $key => $label) {
            $whens[] = "WHEN p.campain = '{$key}' THEN '{$label}'";
        }
        $cases = implode(' ', $whens);
        return "CASE {$cases} WHEN p.source IS NOT NULL AND p.source != '' AND p.source != '0' THEN p.source WHEN p.source_origin IS NOT NULL AND p.source_origin != '' THEN p.source_origin WHEN p.source_canal IS NOT NULL AND p.source_canal != '' THEN p.source_canal ELSE 'Saisie CRM' END";
    }

    private function globalDedup(string $dateStart, string $dateEnd, string $typeOpe, string $vendor, array $crmTypeIds): string
    {
        $whereBase = $this->buildFilters($dateStart, $dateEnd, '', $typeOpe, $vendor, $crmTypeIds);
        $key = md5($whereBase);

        if (!isset($this->dedupCache[$key])) {
            $n = ++$this->dedupCounter;
            $t = "_dedup_{$n}";
            $this->db->query("CREATE TEMPORARY TABLE `{$t}` (id_project INT NOT NULL PRIMARY KEY) ENGINE=MEMORY");
            $this->db->query("INSERT INTO `{$t}`
                SELECT r.id_project FROM (
                    SELECT p.id_project,
                           ROW_NUMBER() OVER (PARTITION BY p.id_contact, p.type_dossier ORDER BY p.id_status_com DESC, p.date_create DESC) AS rn
                    FROM iso_projects p
                    WHERE {$whereBase}
                ) r WHERE r.rn = 1");
            $this->dedupCache[$key] = $t;
        }
        return "SELECT id_project FROM `{$this->dedupCache[$key]}`";
    }

    private function signedDateFilter(string $dateStart, string $dateEnd): string
    {
        if ($dateStart !== '' && $dateEnd !== '') {
            $ds = $this->esc($dateStart);
            $de = $this->esc($dateEnd);
            return "AND pr.date_devis_signed BETWEEN '{$ds}' AND '{$de} 23:59:59' AND pr.date_devis_signed != '0000-00-00 00:00:00'";
        }
        return "AND pr.date_devis_signed != '0000-00-00 00:00:00'";
    }

    private function devisDateFilter(string $dateStart, string $dateEnd): string
    {
        if ($dateStart !== '' && $dateEnd !== '') {
            $ds = $this->esc($dateStart);
            $de = $this->esc($dateEnd);
            return "AND pr.date_devis BETWEEN '{$ds}' AND '{$de}' AND pr.date_devis != '0000-00-00'";
        }
        return "AND pr.date_devis != '0000-00-00'";
    }

    private function poseDateFilter(string $dateStart, string $dateEnd): string
    {
        if ($dateStart !== '' && $dateEnd !== '') {
            $ds = $this->esc($dateStart);
            $de = $this->esc($dateEnd);
            return "AND pr.date_pose BETWEEN '{$ds}' AND '{$de}' AND pr.date_pose != '0000-00-00'";
        }
        return "AND pr.date_pose IS NOT NULL AND pr.date_pose != '0000-00-00'";
    }

    public function buildFilterContext(
        string $dateStart,
        string $dateEnd,
        string $sourceCondition,
        string $typeOpe,
        string $vendor,
        array $crmTypeIds = [],
        array $sourceIds = [],
    ): LegacyFilterContext {
        $where = $this->buildFilters($dateStart, $dateEnd, $sourceCondition, $typeOpe, $vendor, $crmTypeIds);
        $dedup = $this->globalDedup($dateStart, $dateEnd, $typeOpe, $vendor, $crmTypeIds);

        return new LegacyFilterContext(
            $dateStart,
            $dateEnd,
            $where,
            $dedup,
            $this->signedDateFilter($dateStart, $dateEnd),
            $this->devisDateFilter($dateStart, $dateEnd),
            $this->poseDateFilter($dateStart, $dateEnd),
            $this->injectionSourceFilter($sourceIds),
            $this->db,
        );
    }

    private function buildFilters(string $dateStart, string $dateEnd, string $sourceCondition, string $typeOpe, string $vendor, array $crmTypeIds = []): string
    {
        $parts = [];
        if ($dateStart !== '' && $dateEnd !== '') {
            $ds = $this->esc($dateStart);
            $de = $this->esc($dateEnd);
            $parts[] = "p.date_create BETWEEN '{$ds}' AND '{$de} 23:59:59'";
        }
        if ($sourceCondition !== '') $parts[] = $sourceCondition;
        if ($typeOpe !== '') {
            $col = $this->resolveTypeOpeColumn($typeOpe);
            if ($col !== '') $parts[] = "EXISTS (SELECT 1 FROM iso_prestations pr2 WHERE pr2.id_project = p.id_project AND pr2.{$col} > 0)";
        }
        if ($crmTypeIds !== []) $parts[] = $this->buildTypeDossierFilter($crmTypeIds);
        if ($vendor !== '') $parts[] = "p.id_vendor = '{$this->esc($vendor)}'";
        return $parts !== [] ? implode(' AND ', $parts) : '1=1';
    }

    private function buildTypeDossierFilter(array $crmTypeIds): string
    {
        $include = [];
        $exclude = [];
        foreach ($crmTypeIds as $tid) {
            $v = (int) $tid;
            if ($v < 0) { $exclude[] = abs($v); } elseif ($v > 0) { $include[] = $v; }
        }
        $parts = [];
        if ($include !== []) {
            $findParts = [];
            foreach ($include as $tid) $findParts[] = "FIND_IN_SET('{$this->esc((string) $tid)}', p.type_dossier)";
            $parts[] = "(" . implode(' OR ', $findParts) . ")";
        }
        if ($exclude !== []) {
            $notParts = [];
            foreach ($exclude as $tid) $notParts[] = "NOT FIND_IN_SET('{$this->esc((string) $tid)}', p.type_dossier)";
            $parts[] = "(" . implode(' AND ', $notParts) . ")";
        }
        return $parts !== [] ? implode(' AND ', $parts) : '1=1';
    }

    private function typeOpeJoin(string $typeOpe): array
    {
        if ($typeOpe === '') return ['join' => '', 'where' => ''];
        $col = $this->resolveTypeOpeColumn($typeOpe);
        if ($col === '') return ['join' => '', 'where' => ''];
        return [
            'join'  => "INNER JOIN iso_prestations pr ON pr.id_project = p.id_project",
            'where' => " AND pr.{$col} > 0",
        ];
    }

    private function resolveTypeOpeColumn(string $typeOpeId): string
    {
        $id = $this->esc($typeOpeId);
        $r = $this->db->query("SELECT TRIM(name_tot) AS name_tot FROM iso_types_opes WHERE id_type_ope = '{$id}' LIMIT 1");
        if (!$r) return '';
        $row = $r->fetch_assoc();
        $col = (string) ($row['name_tot'] ?? '');
        // Hardened regex: must start with a letter/underscore, then 0-40 of
        // [a-z0-9_]. Lowercased to forbid camelCase that could mask an alias
        // injection ("WHERE OR 1=1" style names slipping through).
        if (!preg_match('/^[a-z_][a-z0-9_]{0,40}$/', $col)) return '';
        if (!in_array($col, $this->getPrestationColumns(), true)) return '';
        // Belt and suspenders: validate as a SQL identifier before returning.
        try {
            return LegacyDb::singleton()->escapeIdentifier($col);
        } catch (\InvalidArgumentException $e) {
            return '';
        }
    }

    private function getPrestationColumns(): array
    {
        if ($this->prestationColumnsCache !== null) return $this->prestationColumnsCache;
        $r = $this->db->query("SHOW COLUMNS FROM iso_prestations");
        $cols = [];
        if ($r) {
            while ($row = $r->fetch_assoc()) $cols[] = $row['Field'];
        }
        return $this->prestationColumnsCache = $cols;
    }

    // ── Search (CRM) ────────────────────────────────────────────────────

    public function searchProjects(array $filters = [], int $limit = 10): array
    {
        $where = ['1=1'];
        $query = trim((string) ($filters['query'] ?? ''));
        $source = trim((string) ($filters['source'] ?? ''));
        $typeOpe = trim((string) ($filters['type_ope'] ?? ''));

        if ($query !== '') {
            $q = $this->esc($query);
            $where[] = "(p.name_project LIKE '%{$q}%' OR co.first_name LIKE '%{$q}%' OR co.last_name LIKE '%{$q}%' OR p.id_project = '{$q}')";
        }
        if ($source !== '')  $where[] = "p.source = '{$this->esc($source)}'";
        if ($typeOpe !== '') $where[] = "p.type_dossier LIKE '%{$this->esc($typeOpe)}%'";

        $lim = max(1, min($limit, 100));
        $w = implode(' AND ', $where);

        return $this->fetchAll(
            "SELECT p.id_project AS id, p.name_project AS reference,
                    CONCAT(co.first_name, ' ', co.last_name) AS name,
                    p.date_create AS date,
                    (SELECT COALESCE(SUM(pr.global_ttc),0) FROM iso_prestations pr WHERE pr.id_project = p.id_project AND pr.date_devis_signed != '0000-00-00 00:00:00') AS value,
                    sc.name_status_com AS status
             FROM iso_projects p
             LEFT JOIN iso_contacts co ON co.id_contact = p.id_contact
             LEFT JOIN iso_status_com sc ON sc.id_status_com = p.id_status_com
             WHERE {$w}
             ORDER BY p.date_create DESC
             LIMIT {$lim}"
        );
    }

    public function searchContacts(array $filters = [], int $limit = 10): array
    {
        $query = trim((string) ($filters['query'] ?? ''));
        $lim = max(1, min($limit, 100));

        $where = '1=1';
        if ($query !== '') {
            $q = $this->esc($query);
            $where = "(first_name LIKE '%{$q}%' OR last_name LIKE '%{$q}%' OR CONCAT(first_name,' ',last_name) LIKE '%{$q}%')";
        }

        return $this->fetchAll(
            "SELECT id_contact AS id, first_name, last_name, adr1 AS address, post_code, city
             FROM iso_contacts
             WHERE {$where}
             ORDER BY id_contact DESC
             LIMIT {$lim}"
        );
    }

    public function getProjectOverview(int $projectId): array
    {
        $id = (int) $projectId;
        return $this->fetchOne(
            "SELECT p.id_project AS id, p.name_project AS reference,
                    CONCAT(co.first_name, ' ', co.last_name) AS contact_name,
                    co.adr1 AS address, co.post_code, co.city,
                    p.date_create AS date,
                    (SELECT COALESCE(SUM(pr.global_ttc),0) FROM iso_prestations pr WHERE pr.id_project = p.id_project AND pr.date_devis_signed != '0000-00-00 00:00:00') AS value,
                    sc.name_status_com AS status,
                    v.name_vendor AS vendor,
                    {$this->sourceLabel()} AS source
             FROM iso_projects p
             LEFT JOIN iso_contacts co ON co.id_contact = p.id_contact
             LEFT JOIN iso_status_com sc ON sc.id_status_com = p.id_status_com
             LEFT JOIN iso_vendors v ON v.id_vendor = p.id_vendor
             WHERE p.id_project = {$id}"
        ) ?? [];
    }

    public function getProjectSections(int $projectId, array $sections = []): array
    {
        $id = (int) $projectId;
        $result = [];
        if ($sections === [] || in_array('prestations', $sections, true)) {
            $result['prestations'] = $this->fetchAll(
                "SELECT id_prestation AS id, name_prestation AS type, global_ttc AS value
                 FROM iso_prestations WHERE id_project = {$id}"
            );
        }
        if ($sections === [] || in_array('comments', $sections, true)) {
            $result['comments'] = $this->fetchAll(
                "SELECT id_comment AS id, comment, date_create AS date
                 FROM iso_comments WHERE id_project = {$id} ORDER BY date_create DESC LIMIT 20"
            );
        }
        return $result;
    }

    // ── Low-level helpers ───────────────────────────────────────────────

    private function esc(string $val): string
    {
        return $this->db->real_escape_string($val);
    }

    private function fetchAll(string $sql): array
    {
        $r = $this->db->query($sql);
        if (!$r) return [];
        $rows = [];
        while ($row = $r->fetch_assoc()) $rows[] = $row;
        $r->free();
        return $rows;
    }

    private function fetchOne(string $sql): ?array
    {
        $r = $this->db->query($sql);
        if (!$r) return null;
        $row = $r->fetch_assoc();
        $r->free();
        return $row ?: null;
    }

    // ── Commission deals (grouped by commercial) ────────────────────────

    public function getCommissionDeals(string $dateStart, string $dateEnd, int $commercialId = 0): array
    {
        // ── Étape 1 : tous les commerciaux actifs (pas de pagination) ──
        $cuWhere = $commercialId > 0 ? "cu.id_crmuser = {$commercialId}" : 'cu.id_crmuser > 0 AND cu.is_inactive = 0';
        $idRows  = $this->fetchAll("SELECT cu.id_crmuser FROM iso_crmusers cu WHERE {$cuWhere} ORDER BY cu.last_name_user ASC, cu.first_name_user ASC");

        if ($idRows === []) {
            return ['data' => [], 'total' => 0, 'page' => 1, 'per_page' => 0, 'pages' => 0];
        }

        $ids = implode(',', array_map(fn($r) => (int) $r['id_crmuser'], $idRows));

        // ── Étape 2 : deals pour ces commerciaux seulement ──────────────
        $prJoin = "pr.id_project = p.id_project AND pr.date_devis_signed != '0000-00-00 00:00:00'";
        if ($dateStart !== '' && $dateEnd !== '') {
            $ds = $this->esc($dateStart);
            $de = $this->esc($dateEnd);
            $prJoin .= " AND pr.date_devis_signed BETWEEN '{$ds}' AND '{$de} 23:59:59'";
        }

        $rows = $this->fetchAll(
            "SELECT p.id_project, p.name_project, p.date_create,
                    NULLIF(MIN(pr.date_devis_signed), '0000-00-00 00:00:00') AS date_signed,
                    COALESCE(SUM(pr.global_ttc), 0) AS ca,
                    cu.id_crmuser                   AS commercial_id,
                    " . self::CRMUSER_NAME_EXPR . " AS commercial_name,
                    cu.email                        AS commercial_email
             FROM iso_projects p
             INNER JOIN iso_crmusers    cu ON cu.id_crmuser = p.id_crmuser
             LEFT JOIN  iso_prestations pr ON {$prJoin}
             WHERE p.id_crmuser IN ({$ids})
             GROUP BY p.id_project
             ORDER BY cu.id_crmuser ASC, date_signed DESC"
        );

        $grouped = [];
        foreach ($rows as $row) {
            $cid = (int) $row['commercial_id'];
            if (!isset($grouped[$cid])) {
                $grouped[$cid] = [
                    'commercial' => ['id' => $cid, 'name' => (string) ($row['commercial_name'] ?? ''), 'email' => (string) ($row['commercial_email'] ?? '')],
                    'deals'      => [],
                    'total_ca'   => 0.0,
                ];
            }
            $ca = (float) ($row['ca'] ?? 0);
            if ($ca <= 0) continue;
            $grouped[$cid]['deals'][] = [
                'project_id'   => (int)    $row['id_project'],
                'project_name' => (string) ($row['name_project'] ?? ''),
                'ca'           => $ca,
                'date_signed'  => (string) ($row['date_signed'] ?? ''),
                'date_create'  => (string) ($row['date_create'] ?? ''),
            ];
            $grouped[$cid]['total_ca'] = round($grouped[$cid]['total_ca'] + $ca, 2);
        }

        $grouped = array_values(array_filter($grouped, fn($c) => $c['total_ca'] > 0));
        $total = count($grouped);
        return [
            'data'     => $grouped,
            'total'    => $total,
            'page'     => 1,
            'per_page' => $total,
            'pages'    => 1,
        ];
    }
}
