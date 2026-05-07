<?php
/**
 * EstimateItemsStore - read access to iso_prestations_materials.
 */

require_once __DIR__ . '/../legacy/LegacyDb.php';

final class EstimateItemsStore
{
    private LegacyDb $db;

    public function __construct(?LegacyDb $db = null)
    {
        $this->db = $db ?? LegacyDb::singleton();
    }

    public function list(array $filters = []): array
    {
        $where = ['1=1'];

        if (!empty($filters['estimate_id'])) {
            $where[] = 'i.id_prestation = ' . (int) $filters['estimate_id'];
        }
        if (!empty($filters['material_id'])) {
            $where[] = 'i.id_material = ' . (int) $filters['material_id'];
        }
        if (!empty($filters['operation_type_id'])) {
            $where[] = 'i.id_type_ope = ' . (int) $filters['operation_type_id'];
        }

        $w       = implode(' AND ', $where);
        $perPage = min(max((int) ($filters['per_page'] ?? 50), 1), 200);
        $page    = max((int) ($filters['page'] ?? 1), 1);
        $offset  = ($page - 1) * $perPage;

        $total = (int) ($this->db->fetchOne("SELECT COUNT(*) AS c FROM iso_prestations_materials i WHERE {$w}")['c'] ?? 0);

        $rows = $this->db->fetchAll(
            "SELECT {$this->cols()} FROM iso_prestations_materials i {$this->joins()} WHERE {$w} ORDER BY i.id_prestation_material ASC LIMIT {$perPage} OFFSET {$offset}"
        );

        $items = $this->mergeByMaterial(array_map([$this, 'serialize'], $rows));

        return [
            'data'     => $items,
            'total'    => $total,
            'page'     => $page,
            'pages'    => (int) ceil($total / $perPage),
            'per_page' => $perPage,
        ];
    }

    public function findById(int $id): ?array
    {
        $row = $this->db->fetchOne(
            "SELECT {$this->cols()} FROM iso_prestations_materials i {$this->joins()} WHERE i.id_prestation_material = {$id}"
        );
        return $row ? $this->serialize($row) : null;
    }

    private function cols(): string
    {
        return implode(', ', [
            'i.id_prestation_material',
            'i.id_prestation',
            'i.id_material',
            'i.id_material_pac',
            'i.id_type_ope',
            'i.desc_material',
            'i.unit_material',
            'i.qty',
            'i.qty_material',
            'i.qty_material_fac',
            'i.qty_materials_ordered',
            'i.pu',
            'i.pu_ht',
            'i.txtva',
            'i.ht',
            'i.mttva',
            'i.ttc',
            'ot.name_type_ope',
            'mat.name_material',
            'mat.power_kw',
        ]);
    }

    private function joins(): string
    {
        return 'LEFT JOIN iso_types_opes ot  ON ot.id_type_ope     = i.id_type_ope
                LEFT JOIN iso_materials  mat ON mat.id_material_pac = COALESCE(NULLIF(i.id_material_pac, 0), i.id_material)';
    }

    private const OPERATION_CATEGORIES = [
        5  => 'PAC',   6  => 'PAC',   7  => 'PAC',
        13 => 'PV',    18 => 'PV',    19 => 'PV',   23 => 'PV',  26 => 'PV',
        4  => 'ITE',
        1  => 'ITI',   2  => 'ITI',   3  => 'ITI',  22 => 'ITI',
        10 => 'VMC',   20 => 'VMC',
        8  => 'BALLON',
        11 => 'POELE',
        17 => 'BORNE',
    ];

    private function mergeByMaterial(array $items): array
    {
        $grouped = [];
        foreach ($items as $item) {
            // Items without material_id are not merged (remises libres, etc.)
            $key = $item['material_id'] > 0
                ? $item['estimate_id'] . '_' . $item['material_id']
                : 'uniq_' . $item['id'];

            if (!isset($grouped[$key])) {
                $grouped[$key] = $item;
            } else {
                $grouped[$key]['total_ht']          += $item['total_ht'];
                $grouped[$key]['total_vat']         += $item['total_vat'];
                $grouped[$key]['total_ttc']         += $item['total_ttc'];
                $grouped[$key]['quantity']          += $item['quantity'];
                $grouped[$key]['quantity_estimate'] += $item['quantity_estimate'];
                $grouped[$key]['quantity_invoiced'] += $item['quantity_invoiced'];
            }
        }
        return array_values($grouped);
    }

    private function serialize(array $r): array
    {
        $opTypeId = (int) $r['id_type_ope'];
        return [
            'id'                 => (int)    $r['id_prestation_material'],
            'estimate_id'        => (int)    $r['id_prestation'],
            'material_id'        => (int)    $r['id_material'],
            'material_pac_id'    => (int)    $r['id_material_pac'],
            'operation_type_id'  => (int)    $r['id_type_ope'],
            'description'        => (string) $r['desc_material'],
            'unit'               => (string) $r['unit_material'],
            'quantity'           => (float)  $r['qty'],
            'quantity_estimate'  => (float)  $r['qty_material'],
            'quantity_invoiced'  => (float)  $r['qty_material_fac'],
            'quantity_ordered'   => (int)    $r['qty_materials_ordered'],
            'unit_price_ttc'     => (float)  $r['pu'],
            'unit_price_ht'      => (float)  $r['pu_ht'],
            'vat_rate'           => (float)  $r['txtva'],
            'total_ht'           => (float)  $r['ht'],
            'total_vat'          => (float)  $r['mttva'],
            'total_ttc'          => (float)  $r['ttc'],
            'operation_type_name'     => (string) ($r['name_type_ope'] ?? ''),
            'operation_category'      => self::OPERATION_CATEGORIES[$opTypeId] ?? null,
            'material_name'           => (string) ($r['name_material'] ?? ''),
            'power_kwc'               => (float) ($r['power_kw'] ?? 0),
        ];
    }
}
