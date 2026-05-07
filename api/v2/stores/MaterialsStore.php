<?php
/**
 * MaterialsStore - read access to iso_materials.
 */

require_once __DIR__ . '/../legacy/LegacyDb.php';

final class MaterialsStore
{
    private LegacyDb $db;

    public function __construct(?LegacyDb $db = null)
    {
        $this->db = $db ?? LegacyDb::singleton();
    }

    public function list(array $filters = []): array
    {
        $where = ['1=1'];

        if (!empty($filters['operation_type_id'])) {
            $where[] = 'm.id_type_ope = ' . (int) $filters['operation_type_id'];
        }
        if (!empty($filters['category'])) {
            $where[] = "m.cat_material = '" . $this->db->escape($filters['category']) . "'";
        }
        if (!empty($filters['brand'])) {
            $where[] = "m.brand_material = '" . $this->db->escape($filters['brand']) . "'";
        }
        if (isset($filters['is_hidden'])) {
            $where[] = 'm.to_hide = ' . ($filters['is_hidden'] ? 1 : 0);
        }

        $w       = implode(' AND ', $where);
        $perPage = min(max((int) ($filters['per_page'] ?? 50), 1), 200);
        $page    = max((int) ($filters['page'] ?? 1), 1);
        $offset  = ($page - 1) * $perPage;

        $total = (int) ($this->db->fetchOne("SELECT COUNT(*) AS c FROM iso_materials m WHERE {$w}")['c'] ?? 0);

        $rows = $this->db->fetchAll(
            "SELECT {$this->cols()} FROM iso_materials m WHERE {$w} ORDER BY m.position ASC, m.id_material_pac ASC LIMIT {$perPage} OFFSET {$offset}"
        );

        return [
            'data'     => array_map([$this, 'serialize'], $rows),
            'total'    => $total,
            'page'     => $page,
            'pages'    => (int) ceil($total / $perPage),
            'per_page' => $perPage,
        ];
    }

    public function findById(int $id): ?array
    {
        $row = $this->db->fetchOne(
            "SELECT {$this->cols()} FROM iso_materials m WHERE m.id_material_pac = {$id}"
        );
        return $row ? $this->serialize($row) : null;
    }

    private function cols(): string
    {
        return implode(', ', [
            'm.id_material_pac',
            'm.id_type_ope',
            'm.name_material',
            'm.ref_material',
            'm.desc_material',
            'm.brand_material',
            'm.cat_material',
            'm.class',
            'm.unit',
            'm.price_material',
            'm.min_price_sale',
            'm.max_price_sale',
            'm.fixed_price',
            'm.txtva',
            'm.price_deee',
            'm.price_pose',
            'm.with_pose',
            'm.ref_pennylane',
            'm.plan_item_pennylane',
            'm.ref_pennylane_pose',
            'm.plan_item_pennylane_pose',
            'm.type_pac',
            'm.scop',
            'm.etas',
            'm.etas_low',
            'm.power_kw',
            'm.power_watt',
            'm.nb_panneaux',
            'm.thick',
            'm.resistance',
            'm.ratio',
            'm.acermi',
            'm.type_vmc',
            'm.lumens_per_watt',
            'm.irc',
            'm.r9',
            'm.led_power_factor',
            'm.led_lifetime_hours',
            'm.tx_led_harmonic_distortion',
            'm.led_impact_protection_ik',
            'm.is_matsup',
            'm.is_ecs',
            'm.is_mat_renov',
            'm.is_mat_pro',
            'm.is_mat_entretien',
            'm.is_mat_depannage',
            'm.fixed_tva',
            'm.default_mat',
            'm.to_hide',
            'm.desc_pose',
            'm.doc',
            'm.position',
            'm.infosup',
        ]);
    }

    private function serialize(array $r): array
    {
        return [
            'id'                           => (int)    $r['id_material_pac'],
            'operation_type_id'            => (int)    $r['id_type_ope'],
            'name'                         => (string) $r['name_material'],
            'ref'                          => (string) $r['ref_material'],
            'description'                  => (string) $r['desc_material'],
            'brand'                        => (string) $r['brand_material'],
            'category'                     => (string) $r['cat_material'],
            'class'                        => (string) $r['class'],
            'unit'                         => (string) $r['unit'],
            'price'                        => (float)  $r['price_material'],
            'min_sale_price'               => (float)  $r['min_price_sale'],
            'max_sale_price'               => (float)  $r['max_price_sale'],
            'is_fixed_price'               => (bool)   $r['fixed_price'],
            'vat_rate'                     => (float)  $r['txtva'],
            'deee_price'                   => (float)  $r['price_deee'],
            'installation_price'           => (float)  $r['price_pose'],
            'includes_installation'        => (bool)   $r['with_pose'],
            'pennylane_ref'                => (string) $r['ref_pennylane'],
            'pennylane_account'            => (string) $r['plan_item_pennylane'],
            'pennylane_installation_ref'   => (string) $r['ref_pennylane_pose'],
            'pennylane_installation_account' => (string) $r['plan_item_pennylane_pose'],
            'pac_type'                     => (int)    $r['type_pac'],
            'scop'                         => (float)  $r['scop'],
            'etas'                         => (string) $r['etas'],
            'etas_low_temp'                => (float)  $r['etas_low'],
            'power_kw'                     => (float)  $r['power_kw'],
            'power_watt'                   => (float)  $r['power_watt'],
            'panel_count'                  => (int)    $r['nb_panneaux'],
            'thickness'                    => (float)  $r['thick'],
            'resistance'                   => (float)  $r['resistance'],
            'ratio'                        => (float)  $r['ratio'],
            'acermi_ref'                   => (string) $r['acermi'],
            'vmc_type'                     => (int)    $r['type_vmc'],
            'lumens_per_watt'              => (int)    $r['lumens_per_watt'],
            'color_rendering_index'        => (int)    $r['irc'],
            'r9'                           => (float)  $r['r9'],
            'power_factor'                 => (float)  $r['led_power_factor'],
            'lifetime_hours'               => (int)    $r['led_lifetime_hours'],
            'harmonic_distortion'          => (int)    $r['tx_led_harmonic_distortion'],
            'impact_protection_ik'         => (float)  $r['led_impact_protection_ik'],
            'is_accessory'                 => (bool)   $r['is_matsup'],
            'is_hot_water'                 => (bool)   $r['is_ecs'],
            'is_renovation'                => (bool)   $r['is_mat_renov'],
            'is_professional'              => (bool)   $r['is_mat_pro'],
            'is_maintenance'               => (bool)   $r['is_mat_entretien'],
            'is_repair'                    => (bool)   $r['is_mat_depannage'],
            'is_fixed_vat'                 => (bool)   $r['fixed_tva'],
            'is_default'                   => (bool)   $r['default_mat'],
            'is_hidden'                    => (bool)   $r['to_hide'],
            'installation_description'     => (string) $r['desc_pose'],
            'document_url'                 => (string) $r['doc'],
            'position'                     => (float)  $r['position'],
            'extra_info'                   => (string) $r['infosup'],
        ];
    }
}
