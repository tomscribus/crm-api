<?php
/**
 * EstimatesStore - read access to iso_prestations.
 *
 * Exposes a clean, renamed API shape. Only the agreed subset of columns
 * is selected; no legacy calculation fields are forwarded.
 */

require_once __DIR__ . '/../legacy/LegacyDb.php';

final class EstimatesStore
{
    private LegacyDb $db;

    public function __construct(?LegacyDb $db = null)
    {
        $this->db = $db ?? LegacyDb::singleton();
    }

    private const SIGNED = "e.date_devis_signed IS NOT NULL
                           AND e.date_devis_signed != ''
                           AND e.date_devis_signed NOT IN ('0000-00-00', '0000-00-00 00:00:00')";

    public function list(array $filters = []): array
    {
        $where        = [self::SIGNED];
        $commercialId = (int) ($filters['created_by'] ?? 0);

        if (!empty($filters['project_id'])) {
            $where[] = 'e.id_project = ' . (int) $filters['project_id'];
        }
        if (!empty($filters['contact_id'])) {
            $where[] = 'e.id_contact = ' . (int) $filters['contact_id'];
        }
        if ($commercialId > 0) {
            $where[] = 'e.user_create = ' . $commercialId;
        }

        $w       = implode(' AND ', $where);
        $perPage = min(max((int) ($filters['per_page'] ?? 50), 1), 200);
        $page    = max((int) ($filters['page'] ?? 1), 1);
        $offset  = ($page - 1) * $perPage;

        $total = (int) ($this->db->fetchOne("SELECT COUNT(*) AS c FROM iso_prestations e WHERE {$w}")['c'] ?? 0);

        // When commercial_id is absent (e.g. value discovery), fall back to the estimate's own commercial
        $selfJoin = $commercialId > 0
            ? "LEFT JOIN iso_crmusers cu_self ON cu_self.id_crmuser = {$commercialId}"
            : "LEFT JOIN iso_crmusers cu_self ON cu_self.id_crmuser = e.user_create";

        $affiliationExpr = "CASE
                 WHEN COALESCE(t_creator.id_affiliate, 0) = 0 THEN 'Groupe Verlaine'
                 WHEN t_creator.id_affiliate = t_self.id_affiliate THEN 'Mon agence'
                 ELSE 'Autre agence'
               END";

        $commercialCategoryExpr = "CASE
                 WHEN COALESCE(t_self.is_big_account, 0) > 0 THEN 'grand_compte'
                 WHEN COALESCE(t_self.id_affiliate, 0) > 0 THEN 'affilie'
                 ELSE 'interne'
               END";

        $zoneTypeExpr = "CASE
                 WHEN COALESCE(proj.id_affiliate, 0) = 0 THEN NULL
                 WHEN proj.id_affiliate = t_self.id_affiliate THEN 'interne'
                 ELSE 'externe'
               END";

        $rows = $this->db->fetchAll(
            "SELECT {$this->cols()},
                    {$affiliationExpr} AS affiliation_lead,
                    {$commercialCategoryExpr} AS commercial_category,
                    COALESCE(t_self.id_affiliate, 0) AS commercial_id_affiliate,
                    aff_com.name_agency AS commercial_affiliation_name,
                    cu_self.first_name_user AS commercial_first_name,
                    cu_self.last_name_user AS commercial_last_name,
                    {$zoneTypeExpr} AS zone_type
             FROM iso_prestations e
             LEFT JOIN iso_projects              proj    ON proj.id_project   = e.id_project
             LEFT JOIN iso_crmusers              cu_c    ON cu_c.id_crmuser   = proj.id_crmuser_creator
             LEFT JOIN iso_teams                 t_creator ON t_creator.id_team = cu_c.id_team
             {$selfJoin}
             LEFT JOIN iso_teams                 t_self  ON t_self.id_team    = cu_self.id_team
             LEFT JOIN iso_affiliates_agencies   aff_com ON aff_com.id_affiliate = t_self.id_affiliate
             WHERE {$w} ORDER BY e.date_create DESC LIMIT {$perPage} OFFSET {$offset}"
        );

        $estimates   = array_map([$this, 'serialize'], $rows);
        $estimateIds = array_column($estimates, 'id');
        $linesMap    = $this->fetchLinesMap($estimateIds);

        foreach ($estimates as &$est) {
            $est['lines'] = $linesMap[$est['id']] ?? [];
        }

        return [
            'data'     => $estimates,
            'total'    => $total,
            'page'     => $page,
            'pages'    => (int) ceil($total / $perPage),
            'per_page' => $perPage,
        ];
    }

    public function listForAffiliate(?int $affiliateId, array $filters = []): array
    {
        $perPage = min(max((int) ($filters['per_page'] ?? 50), 1), 200);
        $page    = max((int) ($filters['page'] ?? 1), 1);
        $offset  = ($page - 1) * $perPage;

        $affiliateScope = $affiliateId !== null
            ? self::SIGNED . " AND (proj.id_affiliate = {$affiliateId}
                               OR t_creator.id_affiliate = {$affiliateId}
                               OR t_self.id_affiliate = {$affiliateId})"
            : self::SIGNED;

        $total = (int) ($this->db->fetchOne(
            "SELECT COUNT(*) AS c
             FROM iso_prestations e
             LEFT JOIN iso_projects   proj      ON proj.id_project     = e.id_project
             LEFT JOIN iso_crmusers   cu_c      ON cu_c.id_crmuser     = proj.id_crmuser_creator
             LEFT JOIN iso_teams      t_creator ON t_creator.id_team   = cu_c.id_team
             LEFT JOIN iso_crmusers   cu_self   ON cu_self.id_crmuser  = e.user_create
             LEFT JOIN iso_teams      t_self    ON t_self.id_team      = cu_self.id_team
             WHERE {$affiliateScope}"
        )['c'] ?? 0);

        $affId = $affiliateId ?? 0;

        $affiliationExpr = "CASE
                 WHEN COALESCE(t_creator.id_affiliate, 0) = 0 THEN 'Groupe Verlaine'
                 WHEN t_creator.id_affiliate = {$affId} THEN 'Mon agence'
                 ELSE 'Autre agence'
               END";

        $commercialOriginExpr = "CASE
                 WHEN COALESCE(t_self.id_affiliate, 0) = 0 THEN 'Groupe Verlaine'
                 WHEN t_self.id_affiliate = {$affId} THEN 'Mon agence'
                 ELSE 'Autre agence'
               END";

        $commercialCategoryExpr = "CASE
                 WHEN COALESCE(t_self.is_big_account, 0) > 0 THEN 'grand_compte'
                 WHEN COALESCE(t_self.id_affiliate, 0) > 0 THEN 'affilie'
                 ELSE 'interne'
               END";

        $zoneTypeExpr = "CASE
                 WHEN COALESCE(proj.id_affiliate, 0) = 0 THEN 'zone_libre'
                 WHEN proj.id_affiliate = {$affId} AND COALESCE(t_self.id_affiliate, 0) = {$affId} THEN 'zone_exclusive'
                 WHEN proj.id_affiliate = {$affId} THEN 'ma_zone_autre_affilie'
                 ELSE 'zone_autre_affilie'
               END";

        $rows = $this->db->fetchAll(
            "SELECT {$this->cols()},
                    {$affiliationExpr} AS affiliation_lead,
                    {$commercialOriginExpr} AS commercial_origin,
                    {$commercialCategoryExpr} AS commercial_category,
                    COALESCE(t_self.id_affiliate, 0) AS commercial_id_affiliate,
                    aff_com.name_agency AS commercial_affiliation_name,
                    cu_self.first_name_user AS commercial_first_name,
                    cu_self.last_name_user AS commercial_last_name,
                    {$zoneTypeExpr} AS zone_type
             FROM iso_prestations e
             LEFT JOIN iso_projects              proj      ON proj.id_project     = e.id_project
             LEFT JOIN iso_crmusers              cu_c      ON cu_c.id_crmuser     = proj.id_crmuser_creator
             LEFT JOIN iso_teams                 t_creator ON t_creator.id_team   = cu_c.id_team
             LEFT JOIN iso_crmusers              cu_self   ON cu_self.id_crmuser  = e.user_create
             LEFT JOIN iso_teams                 t_self    ON t_self.id_team      = cu_self.id_team
             LEFT JOIN iso_affiliates_agencies   aff_com   ON aff_com.id_affiliate = t_self.id_affiliate
             WHERE {$affiliateScope}
             ORDER BY e.date_create DESC LIMIT {$perPage} OFFSET {$offset}"
        );

        $estimates   = array_map([$this, 'serialize'], $rows);
        $estimateIds = array_column($estimates, 'id');
        $linesMap    = $this->fetchLinesMap($estimateIds);

        foreach ($estimates as &$est) {
            $est['lines'] = $linesMap[$est['id']] ?? [];
        }

        return [
            'data'     => $estimates,
            'total'    => $total,
            'page'     => $page,
            'pages'    => (int) ceil($total / $perPage),
            'per_page' => $perPage,
        ];
    }

    public function findById(int $id): ?array
    {
        $commercialCategoryExpr = "CASE
                 WHEN COALESCE(t_com.is_big_account, 0) > 0 THEN 'grand_compte'
                 WHEN COALESCE(t_com.id_affiliate, 0) > 0 THEN 'affilie'
                 ELSE 'interne'
               END";

        $zoneTypeExpr = "CASE
                 WHEN COALESCE(proj.id_affiliate, 0) = 0 THEN NULL
                 WHEN proj.id_affiliate = t_com.id_affiliate THEN 'interne'
                 ELSE 'externe'
               END";

        $row = $this->db->fetchOne(
            "SELECT {$this->cols()},
                    NULL AS affiliation_lead,
                    {$commercialCategoryExpr} AS commercial_category,
                    COALESCE(t_com.id_affiliate, 0) AS commercial_id_affiliate,
                    aff_com.name_agency AS commercial_affiliation_name,
                    cu_com.first_name_user AS commercial_first_name,
                    cu_com.last_name_user AS commercial_last_name,
                    {$zoneTypeExpr} AS zone_type
             FROM iso_prestations e
             LEFT JOIN iso_projects            proj    ON proj.id_project     = e.id_project
             LEFT JOIN iso_crmusers            cu_com  ON cu_com.id_crmuser   = e.user_create
             LEFT JOIN iso_teams               t_com   ON t_com.id_team       = cu_com.id_team
             LEFT JOIN iso_affiliates_agencies aff_com ON aff_com.id_affiliate = t_com.id_affiliate
             WHERE e.id_prestation = {$id}"
        );

        if (!$row) return null;

        $est          = $this->serialize($row);
        $linesMap     = $this->fetchLinesMap([$id]);
        $est['lines'] = $linesMap[$id] ?? [];
        return $est;
    }

    private function fetchLinesMap(array $estimateIds): array
    {
        if (empty($estimateIds)) return [];

        $ids  = implode(',', array_map('intval', $estimateIds));
        $cols = implode(', ', [
            'i.id_prestation_material',
            'i.id_prestation',
            'i.id_type_ope',
            'i.desc_material',
            'i.qty',
            'i.qty_material',
            'i.pu_ht',
            'i.ht',
            'i.ttc',
            'ot.name_type_ope',
            'mat.name_material',
            'mat.power_kw',
        ]);

        $rows = $this->db->fetchAll(
            "SELECT {$cols}
             FROM iso_prestations_materials i
             LEFT JOIN iso_types_opes ot  ON ot.id_type_ope     = i.id_type_ope
             LEFT JOIN iso_materials  mat ON mat.id_material_pac = COALESCE(NULLIF(i.id_material_pac, 0), i.id_material)
             WHERE i.id_prestation IN ({$ids})
             ORDER BY i.id_prestation ASC, i.id_prestation_material ASC"
        );

        $operationCategories = [
            5  => 'PAC',   6  => 'PAC',   7  => 'PAC',
            13 => 'PV',    18 => 'PV',    19 => 'PV',   23 => 'PV',  26 => 'PV',
            4  => 'ITE',
            1  => 'ITI',   2  => 'ITI',   3  => 'ITI',  22 => 'ITI',
            10 => 'VMC',   20 => 'VMC',
            8  => 'BALLON',
            11 => 'POELE',
            17 => 'BORNE',
        ];

        $map = [];
        foreach ($rows as $r) {
            $opTypeId = (int) $r['id_type_ope'];
            $map[(int) $r['id_prestation']][] = [
                'id'                  => (int)    $r['id_prestation_material'],
                'operation_type_id'   => $opTypeId,
                'operation_type_name' => (string) ($r['name_type_ope'] ?? ''),
                'operation_category'  => $operationCategories[$opTypeId] ?? null,
                'material_name'       => (string) ($r['name_material'] ?? ''),
                'description'         => (string) ($r['desc_material'] ?? ''),
                'quantity'            => (float)  $r['qty'],
                'quantity_estimate'   => (float)  $r['qty_material'],
                'unit_price_ht'       => (float)  $r['pu_ht'],
                'total_ht'            => (float)  $r['ht'],
                'total_ttc'           => (float)  $r['ttc'],
                'power_kwc'          => (float) ($r['power_kw'] ?? 0),
            ];
        }
        return $map;
    }

    private function cols(): string
    {
        return implode(', ', [
            'e.id_prestation',
            'e.id_project',
            'e.id_contact',
            'e.name_prestation',
            'e.ref_devis',
            'e.ref_fac',
            'e.date_devis',
            'e.date_devis_signed',
            'e.date_invoice',
            'e.date_prev',
            'e.date_pose',
            'e.global_ht',
            'e.global_ttc',
            'e.date_create',
            'e.user_create',
        ]);
    }

    private function serialize(array $r): array
    {
        $idAffiliate = (int) ($r['commercial_id_affiliate'] ?? 0);
        return [
            'id'                => (int)    $r['id_prestation'],
            'project_id'        => (int)    $r['id_project'],
            'contact_id'        => (int)    $r['id_contact'],
            'name'              => (string) $r['name_prestation'],
            'quote_ref'         => (string) $r['ref_devis'],
            'invoice_ref'       => (string) $r['ref_fac'],
            'quote_date'        => $this->date($r['date_devis']),
            'signed'            => $this->isSigned($r['date_devis_signed']),
            'invoice_date'      => $this->date($r['date_invoice']),
            'scheduled_date'    => $this->date($r['date_prev']),
            'installation_date' => $this->date($r['date_pose']),
            'total_ht'          => (float)  $r['global_ht'],
            'total_ttc'         => (float)  $r['global_ttc'],
            'created_at'        => $r['date_create'] ?: null,
            'affiliation_lead'  => $r['affiliation_lead'] ?? null,
            'commercial'        => [
                'id'           => (int) $r['user_create'],
                'first_name'   => (string) ($r['commercial_first_name'] ?? ''),
                'last_name'    => (string) ($r['commercial_last_name'] ?? ''),
                'category'     => $r['commercial_category'] ?? null,
                'id_affiliate' => $idAffiliate > 0 ? $idAffiliate : null,
                'affiliation'  => $idAffiliate > 0 ? ($r['commercial_affiliation_name'] ?? null) : null,
            ],
            'zone_type'         => $r['zone_type'] ?? null,
        ];
    }

    private function isSigned(?string $v): bool
    {
        return $v !== null
            && $v !== ''
            && $v !== '0000-00-00 00:00:00'
            && $v !== '0000-00-00';
    }

    private function date(?string $v): ?string
    {
        if ($v === null || $v === '' || $v === '0000-00-00' || $v === '0000-00-00 00:00:00') {
            return null;
        }
        return $v;
    }
}
