<?php
/**
 * ProjectsStore - read access to iso_projects.
 */

require_once __DIR__ . '/../legacy/LegacyDb.php';

final class ProjectsStore
{
    private LegacyDb $db;

    public function __construct(?LegacyDb $db = null)
    {
        $this->db = $db ?? LegacyDb::singleton();
    }

    public function list(array $filters = []): array
    {
        $where = ['1=1'];

        if (!empty($filters['contact_id'])) {
            $where[] = 'p.id_contact = ' . (int) $filters['contact_id'];
        }
        if (!empty($filters['sales_user_id'])) {
            $where[] = 'p.id_crmuser = ' . (int) $filters['sales_user_id'];
        }
        if (!empty($filters['status_com_id'])) {
            $where[] = 'p.id_status_com = ' . (int) $filters['status_com_id'];
        }
        if (!empty($filters['vendor_id'])) {
            $where[] = 'p.id_vendor = ' . (int) $filters['vendor_id'];
        }
        if (!empty($filters['date_start'])) {
            $where[] = "p.date_create >= '" . $this->db->escape($filters['date_start']) . "'";
        }
        if (!empty($filters['date_end'])) {
            $where[] = "p.date_create <= '" . $this->db->escape($filters['date_end']) . " 23:59:59'";
        }

        $w       = implode(' AND ', $where);
        $perPage = min(max((int) ($filters['per_page'] ?? 50), 1), 200);
        $page    = max((int) ($filters['page'] ?? 1), 1);
        $offset  = ($page - 1) * $perPage;

        $total = (int) ($this->db->fetchOne("SELECT COUNT(*) AS c FROM iso_projects p WHERE {$w}")['c'] ?? 0);

        $rows = $this->db->fetchAll(
            "SELECT {$this->cols()} FROM iso_projects p WHERE {$w} ORDER BY p.date_create DESC LIMIT {$perPage} OFFSET {$offset}"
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
            "SELECT {$this->cols()} FROM iso_projects p WHERE p.id_project = {$id}"
        );
        return $row ? $this->serialize($row) : null;
    }

    private function cols(): string
    {
        return implode(', ', [
            'p.id_project',
            'p.id_contact',
            'p.name_project',
            'p.type_dossier',
            'p.date_create',
            'p.date_update',
            'p.date_dispatch',
            'p.id_crmuser',
            'p.id_crmuser_assist',
            'p.id_crmuser_creator',
            'p.id_vendor',
            'p.id_affiliate',
            'p.id_mandator',
            'p.id_contributor',
            'p.id_installator',
            'p.id_status_com',
            'p.id_status_conf',
            'p.status_cee',
            'p.status_mpr',
            'p.status_pose',
            'p.status_dpm',
            'p.status_financement',
            'p.status_consuel',
            'p.status_enedis',
            'p.status_paiement',
            'p.status_conformite',
            'p.status_controle',
            'p.source',
            'p.source_url',
            'p.source_page',
            'p.campain',
            'p.utm_source',
            'p.utm_medium',
            'p.utm_campain',
            'p.utm_content',
            'p.utm_term',
            'p.gclid',
            'p.msclkid',
            'p.liv_adr1',
            'p.liv_adr2',
            'p.liv_post_code',
            'p.liv_city',
            'p.liv_code_insee',
            'p.liv_geolng',
            'p.liv_geolat',
            'p.liv_cadastre',
            'p.revenu_fiscal',
            'p.nb_foyer',
            'p.nb_person',
            'p.type_preca',
            'p.precampr',
            'p.occupation',
            'p.type_bien',
            'p.zone',
            'p.tot_m2',
            'p.id_secteur_activite',
            'p.global_ttc',
            'p.global_ht',
            'p.global_contrib',
            'p.global_anah',
            'p.global_cumac',
            'p.tot_remise_ttc',
            'p.date_pose',
            'p.date_prev',
            'p.date_next_recall',
            'p.date_cee',
            'p.date_mpr',
            'p.date_paiement',
            'p.date_financement',
            'p.date_consuel',
            'p.date_enedis',
            'p.date_dpm',
            'p.fw_achats_order_status',
            'p.fw_achats_order_shippingdate',
            'p.comment',
            'p.metadata',
            'p.numero_mpr',
            'p.tot_powerkw',
            'p.project_potential_score',
        ]);
    }

    private function serialize(array $r): array
    {
        return [
            'id'                          => (int)    $r['id_project'],
            'contact_id'                  => (int)    $r['id_contact'],
            'name'                        => (string) $r['name_project'],
            'operation_types'             => $this->parseTypeDossier($r['type_dossier']),
            'created_at'                  => $r['date_create']   ?: null,
            'updated_at'                  => $r['date_update']   ?: null,
            'dispatched_at'               => $r['date_dispatch'] ?: null,
            'sales_user_id'               => (int)    $r['id_crmuser'],
            'assistant_user_id'           => (int)    $r['id_crmuser_assist'],
            'creator_user_id'             => (int)    $r['id_crmuser_creator'],
            'vendor_id'                   => (int)    $r['id_vendor'],
            'agency_id'                   => (int)    $r['id_affiliate'],
            'mandator_id'                 => (int)    $r['id_mandator'],
            'contributor_id'              => (int)    $r['id_contributor'],
            'installer_id'                => (int)    $r['id_installator'],
            'status_com_id'               => (int)    $r['id_status_com'],
            'status_conf_id'              => (int)    $r['id_status_conf'],
            'status_cee_id'               => (int)    $r['status_cee'],
            'status_mpr_id'               => (int)    $r['status_mpr'],
            'status_installation_id'      => (int)    $r['status_pose'],
            'status_permit_id'            => (int)    $r['status_dpm'],
            'status_financing_id'         => (int)    $r['status_financement'],
            'status_consuel_id'           => (int)    $r['status_consuel'],
            'status_enedis_id'            => (int)    $r['status_enedis'],
            'status_payment_id'           => (int)    $r['status_paiement'],
            'status_compliance_id'        => (int)    $r['status_conformite'],
            'status_inspection_id'        => (int)    $r['status_controle'],
            'source'                      => (string) $r['source'],
            'source_url'                  => (string) $r['source_url'],
            'source_page'                 => (string) $r['source_page'],
            'campaign'                    => (string) $r['campain'],
            'utm_source'                  => (string) $r['utm_source'],
            'utm_medium'                  => (string) $r['utm_medium'],
            'utm_campaign'                => (string) $r['utm_campain'],
            'utm_content'                 => (string) $r['utm_content'],
            'utm_term'                    => (string) $r['utm_term'],
            'gclid'                       => $r['gclid']   !== '' ? (string) $r['gclid']   : null,
            'msclkid'                     => $r['msclkid'] !== '' ? (string) $r['msclkid'] : null,
            'site_address'                => (string) $r['liv_adr1'],
            'site_address2'               => (string) $r['liv_adr2'],
            'site_zip'                    => (string) $r['liv_post_code'],
            'site_city'                   => (string) $r['liv_city'],
            'site_insee_code'             => (string) $r['liv_code_insee'],
            'site_lng'                    => (float)  $r['liv_geolng'],
            'site_lat'                    => (float)  $r['liv_geolat'],
            'site_cadastre'               => (string) $r['liv_cadastre'],
            'fiscal_income'               => (float)  $r['revenu_fiscal'],
            'household_size'              => (int)    $r['nb_foyer'],
            'occupant_count'              => (int)    $r['nb_person'],
            'precarity_type'              => (int)    $r['type_preca'],
            'mpr_precarity'               => (int)    $r['precampr'],
            'occupation_type'             => (string) $r['occupation'],
            'property_type'               => (int)    $r['type_bien'],
            'climate_zone'                => (string) $r['zone'],
            'total_m2'                    => (float)  $r['tot_m2'],
            'activity_sector_id'          => (int)    $r['id_secteur_activite'],
            'total_ttc'                   => (float)  $r['global_ttc'],
            'total_ht'                    => (float)  $r['global_ht'],
            'total_contribution'          => (float)  $r['global_contrib'],
            'total_anah'                  => (float)  $r['global_anah'],
            'total_cumac'                 => (float)  $r['global_cumac'],
            'total_discount_ttc'          => (float)  $r['tot_remise_ttc'],
            'installation_date'           => $this->date($r['date_pose']),
            'scheduled_date'              => $this->date($r['date_prev']),
            'next_recall_at'              => $r['date_next_recall'] !== '0000-00-00 00:00:00' ? $r['date_next_recall'] : null,
            'cee_date'                    => $this->date($r['date_cee']),
            'mpr_date'                    => $this->date($r['date_mpr']),
            'payment_date'                => $this->date($r['date_paiement']),
            'financing_date'              => $this->date($r['date_financement']),
            'consuel_date'                => $this->date($r['date_consuel']),
            'enedis_date'                 => $this->date($r['date_enedis']),
            'permit_date'                 => $this->date($r['date_dpm']),
            'purchase_order_status'       => $r['fw_achats_order_status'] ?: null,
            'purchase_order_shipping_date'=> $this->date($r['fw_achats_order_shippingdate']),
            'comment'                     => (string) $r['comment'],
            'metadata'                    => $r['metadata'] ? json_decode($r['metadata'], true) : null,
            'mpr_number'                  => (string) $r['numero_mpr'],
            'total_kw'                    => (float)  $r['tot_powerkw'],
            'potential_score'             => (float)  $r['project_potential_score'],
        ];
    }

    private function parseTypeDossier(?string $csv): array
    {
        if ($csv === null || $csv === '') return [];
        return array_values(array_filter(array_map('intval', explode(',', $csv))));
    }

    private function date(?string $v): ?string
    {
        if ($v === null || $v === '' || $v === '0000-00-00' || $v === '0000-00-00 00:00:00') {
            return null;
        }
        return $v;
    }
}
