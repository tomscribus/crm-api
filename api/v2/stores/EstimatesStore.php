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

    // Chantiers posés (statut commande + statut pose), sans plancher de date.
    // NB : le plancher « date_pose >= 2026-04-01 » (bascule, pour ne pas re-payer
    // l'historique déjà réglé via le simulateur manuel) a été retiré. On garde la
    // borne haute CURDATE() pour ne pas commissionner des poses datées dans le futur.
    //
    // Devis RÉEL uniquement : signé OU facturé. Le filtre projet (pose) ne suffit
    // pas — un projet posé peut traîner des devis brouillons / versions remplacées
    // (qui restent non signés ET non facturés) → ils seraient commissionnés à tort.
    // « signé OU facturé » car `date_devis_signed` est mal rempli pour ~232 devis
    // pourtant facturés ; et la facture arrive souvent APRÈS la pose (3379 devis
    // signés pas encore facturés) → on ne peut exiger ni l'un ni l'autre seul.
    // status_pose : 3 et 9 = pose réellement effectuée. Le 2 (pose planifiée mais
    // pas faite) a été retiré — il laissait passer des dossiers non posés (ex. le
    // projet-fantôme 365748 était à status_pose=2 ; les vrais à 3).
    /* Éligibilité au commissionnement, STRICTEMENT PAR ACTIVITÉ :
         – ITE (devis avec >= 1 ligne id_type_ope=4) : accord mairie (status_dpm 2/13)
           ET acompte encaissé (iso_suivi_dossier id_type=11, statuts d'acompte). JAMAIS la pose.
         – PAC/PV/… (devis sans ligne ITE) : pose du PROJET (date projet). JAMAIS la mairie.
       PERF : forme CORRÉLÉE (EXISTS), sargable grâce aux index dédiés :
         iso_prestations_materials(id_type_ope, id_prestation)  [couvrant, op4 index-only]
         iso_projects(status_dpm)                               [accord mairie]
         iso_suivi_dossier(id_type, status_dossier)             [acompte]
         iso_projects(status_pose) + iso_projects(id_affiliate) [déjà présents]
       Vérifié par EXPLAIN : tous les sous-EXISTS en ref/range indexés, zéro full scan.
       (On évite la table dérivée `IN (… UNION …)` qui se faisait fusionner en dependent
       subquery côté API → lente.) fee_status='paid' exclu (anti-double-paiement).
       iso_suivi_dossier est append-only → la date d'acompte survit au passage au solde. */
    private const INSTALLED = "e.id_project IN (
                               SELECT id_project FROM iso_projects
                               WHERE id_status_com IN (11, 23, 33)
                                 AND (fee_status IS NULL OR fee_status <> 'paid')
                             )
                             AND (
                                  (e.date_devis_signed IS NOT NULL
                                   AND e.date_devis_signed NOT IN ('0000-00-00', '0000-00-00 00:00:00'))
                               OR (e.ref_fac IS NOT NULL AND e.ref_fac <> '')
                             )
                             AND (
                                  (
                                    EXISTS (SELECT 1 FROM iso_prestations_materials m
                                             WHERE m.id_prestation = e.id_prestation AND m.id_type_ope = 4)
                                    AND EXISTS (SELECT 1 FROM iso_projects p
                                                 WHERE p.id_project = e.id_project AND p.status_dpm IN (2, 13))
                                    AND EXISTS (SELECT 1 FROM iso_suivi_dossier sd
                                                 WHERE sd.id_project = e.id_project AND sd.id_type = 11
                                                   AND sd.status_dossier IN (7,10,18,19,25,26)
                                                   AND sd.date_dossier <= CURDATE())
                                  )
                                  OR
                                  (
                                    NOT EXISTS (SELECT 1 FROM iso_prestations_materials m
                                                 WHERE m.id_prestation = e.id_prestation AND m.id_type_ope = 4)
                                    AND EXISTS (SELECT 1 FROM iso_projects p
                                                 WHERE p.id_project = e.id_project
                                                   AND p.status_pose IN (3, 9)
                                                   AND p.date_pose NOT IN ('0000-00-00', '0000-00-00 00:00:00')
                                                   AND p.date_pose <= CURDATE())
                                  )
                             )";

    /** Toggle rollback : à false, aucune déduplication (comportement d'avant à l'identique).
     *  À true, on exclut les doublons EXACTS d'un projet (même opération + même montant),
     *  en gardant le meilleur devis. Voir supersededDuplicateIds(). */
    private const DEDUP_DOUBLONS = true;

    /** Plancher COMMISSION du prix/m² TTC des matériaux d'isolation (lignes à marque) pour la
     *  grille ITE. Règle métier : l'isolant ne compte jamais sous 30 €/m² dans le calcul de la
     *  commission, même si le devis CLIENT l'affiche moins cher. N'affecte QUE ite_prix_ttc_m2,
     *  pas le prix client. Vérifié : seules les lignes d'isolation (HIRSCH/POLYPROD) portent une
     *  marque → aucun faux positif (accessoires/MO/crépi/remise sont sans marque). */
    private const ITE_FLOOR_PU_TTC = 30.0;

    /** Cache par requête des ids « perdants » d'un doublon (calcul unique). @var int[]|null */
    private ?array $dupLoserIds = null;

    public function list(array $filters = []): array
    {
        $where        = [self::INSTALLED];
        $commercialId = (int) ($filters['created_by'] ?? 0);

        if (!empty($filters['project_id'])) {
            $where[] = 'e.id_project = ' . (int) $filters['project_id'];
        }
        if (!empty($filters['contact_id'])) {
            $where[] = 'e.id_contact = ' . (int) $filters['contact_id'];
        }
        if ($commercialId > 0) {
            // La commission suit le commercial ASSIGNÉ au projet (proj.id_crmuser),
            // pas le créateur du devis (e.user_create, souvent du back-office).
            // Sous-requête pour rester valable dans le COUNT (qui ne joint pas proj).
            $where[] = 'e.id_project IN (SELECT id_project FROM iso_projects WHERE id_crmuser = ' . $commercialId . ')';
        }
        if ($dedup = $this->dedupClause()) {
            $where[] = $dedup;
        }

        $w       = implode(' AND ', $where);
        $perPage = min(max((int) ($filters['per_page'] ?? 50), 1), 200);
        $page    = max((int) ($filters['page'] ?? 1), 1);
        $offset  = ($page - 1) * $perPage;

        $total = (int) ($this->db->fetchOne("SELECT COUNT(*) AS c FROM iso_prestations e WHERE {$w}")['c'] ?? 0);

        // "self" = le commercial ASSIGNÉ au projet (à qui revient la commission),
        // pas le créateur du devis. Détermine commercial_origin, zone_type, etc.
        $selfJoin = "LEFT JOIN iso_crmusers cu_self ON cu_self.id_crmuser = proj.id_crmuser";

        $affiliationExpr = "CASE
                 WHEN COALESCE(t_creator.id_affiliate, 0) = 0 THEN 'Groupe Verlaine'
                 WHEN t_creator.id_affiliate = t_self.id_affiliate THEN 'Mon agence'
                 ELSE 'Autre agence'
               END";

        $commercialOriginExpr = "CASE
                 WHEN COALESCE(t_self.id_affiliate, 0) = 0 THEN 'Groupe Verlaine'
                 ELSE 'Affilié'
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
                    {$commercialOriginExpr} AS commercial_origin,
                    {$commercialCategoryExpr} AS commercial_category,
                    COALESCE(t_self.id_affiliate, 0) AS commercial_id_affiliate,
                    proj.id_crmuser AS commercial_user_id,
                    aff_com.name_agency AS commercial_affiliation_name,
                    cu_self.first_name_user AS commercial_first_name,
                    cu_self.last_name_user AS commercial_last_name,
                    {$zoneTypeExpr} AS zone_type,
                    (CASE WHEN proj.id_crmuser_creator = proj.id_crmuser THEN 1 ELSE 0 END) AS lead_is_self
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
            $est        += $this->lineAggregates($est['lines'], (float) ($est['total_ttc'] ?? 0));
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
            ? self::INSTALLED . " AND (proj.id_affiliate = {$affiliateId}
                               OR t_creator.id_affiliate = {$affiliateId}
                               OR t_self.id_affiliate = {$affiliateId})"
            : self::INSTALLED;
        if ($dedup = $this->dedupClause()) {
            $affiliateScope .= " AND {$dedup}";
        }

        $total = (int) ($this->db->fetchOne(
            "SELECT COUNT(*) AS c
             FROM iso_prestations e
             LEFT JOIN iso_projects   proj      ON proj.id_project     = e.id_project
             LEFT JOIN iso_crmusers   cu_c      ON cu_c.id_crmuser     = proj.id_crmuser_creator
             LEFT JOIN iso_teams      t_creator ON t_creator.id_team   = cu_c.id_team
             LEFT JOIN iso_crmusers   cu_self   ON cu_self.id_crmuser  = proj.id_crmuser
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
                    proj.id_crmuser AS commercial_user_id,
                    aff_com.name_agency AS commercial_affiliation_name,
                    cu_self.first_name_user AS commercial_first_name,
                    cu_self.last_name_user AS commercial_last_name,
                    {$zoneTypeExpr} AS zone_type,
                    (CASE WHEN proj.id_crmuser_creator = proj.id_crmuser THEN 1 ELSE 0 END) AS lead_is_self
             FROM iso_prestations e
             LEFT JOIN iso_projects              proj      ON proj.id_project     = e.id_project
             LEFT JOIN iso_crmusers              cu_c      ON cu_c.id_crmuser     = proj.id_crmuser_creator
             LEFT JOIN iso_teams                 t_creator ON t_creator.id_team   = cu_c.id_team
             LEFT JOIN iso_crmusers              cu_self   ON cu_self.id_crmuser  = proj.id_crmuser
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
            $est        += $this->lineAggregates($est['lines'], (float) ($est['total_ttc'] ?? 0));
        }

        return [
            'data'     => $estimates,
            'total'    => $total,
            'page'     => $page,
            'pages'    => (int) ceil($total / $perPage),
            'per_page' => $perPage,
        ];
    }

    // Liste des crmusers susceptibles d'avoir un relevé — pour que « Générer tous »
    // n'itère QUE sur eux (au lieu des ~581) :
    //   - internes (team sans affiliate) ayant ≥1 devis installé qui leur est assigné ;
    //   - propriétaires d'agence dont une zone possède ≥1 devis installé (par zone
    //     du projet OU par l'équipe du vendeur/créateur, comme le feed affilié).
    /** IDs des devis « perdants » d'un doublon, calculés UNE fois sur le set installé
     *  (CTE `inst` ; même esprit perf que installedCrmusers ; frères installés par
     *  construction ; 1 projet = 1 commercial → calcul global valable partout).
     *  Deux couches (union) :
     *   - A : doublon EXACT (même projet + op + montant) → garde le meilleur
     *         (facture payée > facturée non annulée > devis validé > plus petit id).
     *         Nécessaire pour deux devis identiques tous deux validés.
     *   - B : devis NON validé (valid_devis=0) alors qu'un frère VALIDÉ (valid_devis=1)
     *         existe dans le même (projet, op) → version superseded, même à montant
     *         différent (ex. PAC 9001 vs 10000 « deux factures »). Épargne les avenants
     *         (deux devis validés distincts restent tous les deux).
     *  Requiert MariaDB 10.2+ / MySQL 8 (CTE + window). @return int[] */
    private function supersededDuplicateIds(): array
    {
        if ($this->dupLoserIds !== null) {
            return $this->dupLoserIds;
        }
        $inst = self::INSTALLED;
        $rows = $this->db->fetchAll(
            "WITH inst AS (
               SELECT e.id_prestation, e.id_project, e.global_ttc, e.valid_devis,
                      e.invoice_status_pennylane, e.ref_fac,
                      (e.tot_pac_ttc <> 0) AS is_pac, (e.tot_pv_ttc <> 0) AS is_pv,
                      (e.tot_ite_ttc <> 0) AS is_ite, (e.tot_iso_ttc <> 0) AS is_iso,
                      (e.tot_bt_ttc  <> 0) AS is_bt,  (e.tot_bs_ttc  <> 0) AS is_bs
               FROM iso_prestations e
               WHERE {$inst}
             )
             SELECT id_prestation FROM (
               SELECT id_prestation,
                      ROW_NUMBER() OVER (
                        PARTITION BY id_project, global_ttc, is_pac, is_pv, is_ite, is_iso, is_bt, is_bs
                        ORDER BY IF(invoice_status_pennylane = 'paid', 3,
                                 IF(ref_fac IS NOT NULL AND ref_fac <> ''
                                    AND (invoice_status_pennylane IS NULL
                                         OR invoice_status_pennylane <> 'cancelled'), 2,
                                 IF(valid_devis = 1, 1, 0))) DESC,
                                 id_prestation ASC
                      ) AS rn
               FROM inst
             ) a
             WHERE a.rn > 1
             UNION
             SELECT i.id_prestation FROM inst i
             WHERE i.valid_devis = 0
               AND EXISTS (SELECT 1 FROM inst s
                           WHERE s.id_project = i.id_project
                             AND s.id_prestation <> i.id_prestation
                             AND s.valid_devis = 1
                             AND s.is_pac = i.is_pac AND s.is_pv  = i.is_pv  AND s.is_ite = i.is_ite
                             AND s.is_iso = i.is_iso AND s.is_bt  = i.is_bt  AND s.is_bs  = i.is_bs)"
        );
        return $this->dupLoserIds = array_map(static fn ($r) => (int) $r['id_prestation'], $rows);
    }

    /** Fragment WHERE excluant les doublons superseded (chaîne vide si aucun / désactivé). */
    private function dedupClause(): string
    {
        if (!self::DEDUP_DOUBLONS) {
            return '';
        }
        $ids = $this->supersededDuplicateIds();
        return $ids ? 'e.id_prestation NOT IN (' . implode(',', $ids) . ')' : '';
    }

    public function installedCrmusers(): array
    {
        $inst = self::INSTALLED;

        // PERF : le filtre INSTALLED est lourd et non-sargable. On le matérialise UNE SEULE
        // fois (au lieu des 3 scans de iso_prestations d'avant), puis on dérive tout le reste
        // sur des ensembles déjà réduits. Logique inchangée : commerciaux assignés des devis
        // installés + propriétaires d'agence des affiliés "touchés" (affilié du projet OU
        // équipe du vendeur/créateur).
        $installed = $this->db->fetchAll(
            "SELECT DISTINCT proj.id_crmuser, proj.id_crmuser_creator, proj.id_affiliate
             FROM iso_prestations e
             JOIN iso_projects proj ON proj.id_project = e.id_project
             WHERE {$inst}"
        );

        $crmusers   = [];   // commerciaux assignés (résultat direct, dédup par clé)
        $userIds    = [];   // assignés + créateurs (pour l'affilié via équipe)
        $affiliates = [];   // affiliés directs des projets installés (touchés)
        foreach ($installed as $r) {
            $u  = (int) ($r['id_crmuser'] ?? 0);
            $uc = (int) ($r['id_crmuser_creator'] ?? 0);
            $af = (int) ($r['id_affiliate'] ?? 0);
            if ($u  > 0) { $crmusers[$u] = true; $userIds[$u]  = true; }
            if ($uc > 0) {                       $userIds[$uc] = true; }
            if ($af > 0) { $affiliates[$af] = true; }
        }

        // Affiliés touchés via l'équipe du vendeur OU du créateur (sur le petit set d'users).
        if ($userIds) {
            $ids = implode(',', array_keys($userIds));
            foreach ($this->db->fetchAll(
                "SELECT DISTINCT t.id_affiliate AS a
                 FROM iso_crmusers cu
                 JOIN iso_teams    t ON t.id_team = cu.id_team
                 WHERE cu.id_crmuser IN ({$ids}) AND COALESCE(t.id_affiliate, 0) > 0"
            ) as $r) {
                $affiliates[(int) $r['a']] = true;
            }
        }

        // Propriétaires des agences possédant un affilié touché.
        if ($affiliates) {
            $aff = implode(',', array_keys($affiliates));
            foreach ($this->db->fetchAll(
                "SELECT ag.id_crmuser AS id
                 FROM iso_affiliates_agencies ag
                 WHERE ag.id_affiliate IN ({$aff})"
            ) as $r) {
                $id = (int) $r['id'];
                if ($id > 0) { $crmusers[$id] = true; }
            }
        }

        return array_keys($crmusers);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Résolution unifiée par crmuser : c'est CE point d'entrée que fee-manager
    // utilise (un seul feed, une seule clé). Le CRM décide de la population.
    //   - propriétaire d'agence  → devis de TOUTES ses zones      (feed_scope = affiliate)
    //   - membre d'une agence     → vide (déjà couvert par l'agence)
    //   - interne                 → ses ventes (commercial assigné) (feed_scope = internal)
    public function listForCrmuser(int $crmuserId, array $filters = []): array
    {
        if ($this->ownsAnyAgency($crmuserId)) {
            return $this->tagScope($this->listForOwner($crmuserId, $filters), 'affiliate');
        }
        if ($this->teamAffiliate($crmuserId) > 0) {
            return $this->emptyResult($filters);
        }
        return $this->tagScope($this->list(array_merge($filters, ['created_by' => $crmuserId])), 'internal');
    }

    // Relevé d'un propriétaire = l'union des devis de toutes les zones qu'il possède.
    public function listForOwner(int $ownerCrmuserId, array $filters = []): array
    {
        // array_filter (callback par défaut) retire les 0 ; array_map intval normalise.
        $zones = array_values(array_unique(array_filter(array_map(
            'intval',
            array_column(
                $this->db->fetchAll(
                    "SELECT id_affiliate FROM iso_affiliates_agencies WHERE id_crmuser = " . (int) $ownerCrmuserId
                ),
                'id_affiliate'
            )
        ))));

        return $zones ? $this->listByZones($zones, $filters) : $this->emptyResult($filters);
    }

    private function ownsAnyAgency(int $crmuserId): bool
    {
        return (int) ($this->db->fetchOne(
            "SELECT COUNT(*) AS c FROM iso_affiliates_agencies WHERE id_crmuser = " . (int) $crmuserId
        )['c'] ?? 0) > 0;
    }

    private function teamAffiliate(int $crmuserId): int
    {
        return (int) ($this->db->fetchOne(
            "SELECT COALESCE(t.id_affiliate, 0) AS a
             FROM iso_crmusers cu LEFT JOIN iso_teams t ON t.id_team = cu.id_team
             WHERE cu.id_crmuser = " . (int) $crmuserId
        )['a'] ?? 0);
    }

    /** @param array<int,array<string,mixed>> $result['data'] */
    private function tagScope(array $result, string $scope): array
    {
        foreach ($result['data'] as &$est) {
            $est['feed_scope'] = $scope;
        }
        unset($est);
        return $result;
    }

    private function emptyResult(array $filters): array
    {
        $perPage = min(max((int) ($filters['per_page'] ?? 50), 1), 200);
        return ['data' => [], 'total' => 0, 'page' => 1, 'pages' => 0, 'per_page' => $perPage];
    }

    // Comme listForAffiliate, mais sur un ENSEMBLE de zones (un propriétaire en
    // possède souvent plusieurs). $zoneIds est non vide.
    private function listByZones(array $zoneIds, array $filters = []): array
    {
        $perPage = min(max((int) ($filters['per_page'] ?? 50), 1), 200);
        $page    = max((int) ($filters['page'] ?? 1), 1);
        $offset  = ($page - 1) * $perPage;

        $inZones = implode(',', array_map('intval', $zoneIds));

        $scope = self::INSTALLED . " AND (proj.id_affiliate IN ({$inZones})
                           OR t_creator.id_affiliate IN ({$inZones})
                           OR t_self.id_affiliate IN ({$inZones}))";
        if ($dedup = $this->dedupClause()) {
            $scope .= " AND {$dedup}";
        }

        $total = (int) ($this->db->fetchOne(
            "SELECT COUNT(*) AS c
             FROM iso_prestations e
             LEFT JOIN iso_projects   proj      ON proj.id_project     = e.id_project
             LEFT JOIN iso_crmusers   cu_c      ON cu_c.id_crmuser     = proj.id_crmuser_creator
             LEFT JOIN iso_teams      t_creator ON t_creator.id_team   = cu_c.id_team
             LEFT JOIN iso_crmusers   cu_self   ON cu_self.id_crmuser  = proj.id_crmuser
             LEFT JOIN iso_teams      t_self    ON t_self.id_team      = cu_self.id_team
             WHERE {$scope}"
        )['c'] ?? 0);

        $affiliationExpr = "CASE
                 WHEN COALESCE(t_creator.id_affiliate, 0) = 0 THEN 'Groupe Verlaine'
                 WHEN t_creator.id_affiliate IN ({$inZones}) THEN 'Mon agence'
                 ELSE 'Autre agence'
               END";

        $commercialOriginExpr = "CASE
                 WHEN COALESCE(t_self.id_affiliate, 0) = 0 THEN 'Groupe Verlaine'
                 WHEN t_self.id_affiliate IN ({$inZones}) THEN 'Mon agence'
                 ELSE 'Autre agence'
               END";

        $commercialCategoryExpr = "CASE
                 WHEN COALESCE(t_self.is_big_account, 0) > 0 THEN 'grand_compte'
                 WHEN COALESCE(t_self.id_affiliate, 0) > 0 THEN 'affilie'
                 ELSE 'interne'
               END";

        $zoneTypeExpr = "CASE
                 WHEN COALESCE(proj.id_affiliate, 0) = 0 THEN 'zone_libre'
                 WHEN proj.id_affiliate IN ({$inZones}) AND t_self.id_affiliate IN ({$inZones}) THEN 'zone_exclusive'
                 WHEN proj.id_affiliate IN ({$inZones}) THEN 'ma_zone_autre_affilie'
                 ELSE 'zone_autre_affilie'
               END";

        $rows = $this->db->fetchAll(
            "SELECT {$this->cols()},
                    {$affiliationExpr} AS affiliation_lead,
                    {$commercialOriginExpr} AS commercial_origin,
                    {$commercialCategoryExpr} AS commercial_category,
                    COALESCE(t_self.id_affiliate, 0) AS commercial_id_affiliate,
                    proj.id_crmuser AS commercial_user_id,
                    aff_com.name_agency AS commercial_affiliation_name,
                    cu_self.first_name_user AS commercial_first_name,
                    cu_self.last_name_user AS commercial_last_name,
                    {$zoneTypeExpr} AS zone_type,
                    (CASE WHEN proj.id_crmuser_creator = proj.id_crmuser THEN 1 ELSE 0 END) AS lead_is_self
             FROM iso_prestations e
             LEFT JOIN iso_projects              proj      ON proj.id_project     = e.id_project
             LEFT JOIN iso_crmusers              cu_c      ON cu_c.id_crmuser     = proj.id_crmuser_creator
             LEFT JOIN iso_teams                 t_creator ON t_creator.id_team   = cu_c.id_team
             LEFT JOIN iso_crmusers              cu_self   ON cu_self.id_crmuser  = proj.id_crmuser
             LEFT JOIN iso_teams                 t_self    ON t_self.id_team      = cu_self.id_team
             LEFT JOIN iso_affiliates_agencies   aff_com   ON aff_com.id_affiliate = t_self.id_affiliate
             WHERE {$scope}
             ORDER BY e.date_create DESC LIMIT {$perPage} OFFSET {$offset}"
        );

        $estimates   = array_map([$this, 'serialize'], $rows);
        $estimateIds = array_column($estimates, 'id');
        $linesMap    = $this->fetchLinesMap($estimateIds);

        foreach ($estimates as &$est) {
            $est['lines'] = $linesMap[$est['id']] ?? [];
            $est        += $this->lineAggregates($est['lines'], (float) ($est['total_ttc'] ?? 0));
        }
        unset($est);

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
                    proj.id_crmuser AS commercial_user_id,
                    aff_com.name_agency AS commercial_affiliation_name,
                    cu_com.first_name_user AS commercial_first_name,
                    cu_com.last_name_user AS commercial_last_name,
                    {$zoneTypeExpr} AS zone_type,
                    (CASE WHEN proj.id_crmuser_creator = proj.id_crmuser THEN 1 ELSE 0 END) AS lead_is_self
             FROM iso_prestations e
             LEFT JOIN iso_projects            proj    ON proj.id_project     = e.id_project
             LEFT JOIN iso_crmusers            cu_com  ON cu_com.id_crmuser   = proj.id_crmuser
             LEFT JOIN iso_teams               t_com   ON t_com.id_team       = cu_com.id_team
             LEFT JOIN iso_affiliates_agencies aff_com ON aff_com.id_affiliate = t_com.id_affiliate
             WHERE e.id_prestation = {$id}"
        );

        if (!$row) return null;

        $est          = $this->serialize($row);
        $linesMap     = $this->fetchLinesMap([$id]);
        $est['lines'] = $linesMap[$id] ?? [];
        $est         += $this->lineAggregates($est['lines'], (float) ($est['total_ttc'] ?? 0));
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
            // Id matériel RÉSOLU (même clé que la jointure) + is_pose : servent au calcul de la
            // remise commerciale (identification des remises Verlaine, et séparation de la ligne
            // MATÉRIEL de la ligne POSE — un même matériel est éclaté en deux lignes, la 1re
            // tarifée par price_material, la 2e par price_pose).
            'COALESCE(NULLIF(i.id_material_pac, 0), i.id_material) AS material_id',
            'i.is_pose',
            'i.desc_material',
            'i.qty',
            'i.qty_material',
            'i.pu_ht',
            'i.pu',
            'i.ht',
            'i.ttc',
            'ot.name_type_ope',
            'mat.name_material',
            'mat.brand_material',
            'mat.cat_material',
            'mat.power_kw',
            'mat.thick',
            'mat.price_material',
            'mat.price_pose',
            'mat.price_deee',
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
            8  => 'PAC',      // ballon (thermodynamique) rattaché à PAC
            11 => 'POELE',
            17 => 'BORNE',
        ];

        $map = [];
        foreach ($rows as $r) {
            $opTypeId = (int) $r['id_type_ope'];
            $map[(int) $r['id_prestation']][] = [
                'id'                  => (int)    $r['id_prestation_material'],
                'material_id'         => (int)    ($r['material_id'] ?? 0),
                'is_pose'             => ((int)   ($r['is_pose'] ?? 0)) === 1,
                'operation_type_id'   => $opTypeId,
                'operation_type_name' => (string) ($r['name_type_ope'] ?? ''),
                'operation_category'  => $operationCategories[$opTypeId] ?? null,
                'material_name'       => (string) ($r['name_material'] ?? ''),
                'material_brand'      => (string) ($r['brand_material'] ?? ''),
                'material_category'   => (string) ($r['cat_material'] ?? ''),

                'description'         => (string) ($r['desc_material'] ?? ''),
                'quantity'            => (float)  $r['qty'],
                'quantity_estimate'   => (float)  $r['qty_material'],
                'unit_price_ht'       => (float)  $r['pu_ht'],
                'unit_price_ttc'      => (float)  $r['pu'],
                'total_ht'            => (float)  $r['ht'],
                'total_ttc'           => (float)  $r['ttc'],
                'power_kwc'          => (float) ($r['power_kw'] ?? 0),
                'thickness_mm'       => (float) ($r['thick'] ?? 0),
                'price_material'     => (float) ($r['price_material'] ?? 0),
                'price_pose'         => (float) ($r['price_pose'] ?? 0),
                'price_deee'         => (float) ($r['price_deee'] ?? 0),
            ];
        }
        return $map;
    }

    /**
     * Agrégats ITE dérivés des lignes : surface isolée et prix TTC au m² (net).
     *
     * La commission ITE est `grille(prix/m²) × surface`, mais le prix/m² est la
     * SOMME des composants au m² (matériau + accessoires + MO − remises pleine
     * surface) ; le moteur de règles travaille ligne par ligne et ne peut pas
     * sommer, donc on l'expose ici.
     *
     *  - surface  = Σ des m² des lignes matériau (à marque : HIRSCH, POLYPROD…),
     *               ce qui gère les bundles éclatés (138+3 = 141, 109+25 = 134).
     *  - prix/m²  = Σ(total_ttc des lignes « cœur ») / surface. Les lignes cœur
     *               sont le matériau plus les lignes libres dont les m² valent un
     *               bundle ou la surface totale (capte accessoires, MO et remises
     *               pleine surface ; exclut crépi/gonds/forfaits, à une autre qty).
     *  - crépi    = lignes « Crépi simple » : m² = somme des qty ; prix/m² = pu max
     *               (sert au gate ≥ 90 ; la commission crépi est un forfait m² × 3).
     */
    private function iteAggregates(array $lines): array
    {
        $none = [
            'ite_surface_m2'        => null,
            'ite_prix_ttc_m2'       => null,
            'ite_epaisseur_mm'      => null,
            'ite_crepi_m2'          => null,
            'ite_crepi_prix_ttc_m2' => null,
        ];

        $ite = array_filter($lines, fn($l) => ($l['operation_category'] ?? null) === 'ITE');
        if (!$ite) return $none;

        // Crépi : indépendant de l'isolation (calculé même sans matériau).
        $crepiM2 = 0.0;
        $crepiPu = null;
        foreach ($ite as $l) {
            $name = mb_strtolower($l['material_name'] ?? '');
            if (mb_strpos($name, 'crépi') === false && mb_strpos($name, 'crepi') === false) continue;
            $q = (float) ($l['quantity_estimate'] ?? 0);
            if ($q <= 0) continue;
            $crepiM2 += $q;
            $pu = (float) ($l['unit_price_ttc'] ?? 0);
            if ($crepiPu === null || $pu > $crepiPu) $crepiPu = $pu;
        }
        $crepi = [
            'ite_crepi_m2'          => $crepiM2 > 0 ? $crepiM2 : null,
            'ite_crepi_prix_ttc_m2' => $crepiPu,
        ];

        $bundleQtys = [];
        $surface    = 0.0;
        $thickness  = null;   // épaisseur (mm) : colonne dédiée mat.thick, repli sur le nom
        foreach ($ite as $l) {
            if (($l['material_brand'] ?? '') === '') continue;      // matériau = ligne à marque
            $q = (float) ($l['quantity_estimate'] ?? 0);
            if ($q <= 0) continue;
            $bundleQtys[(string) $q] = true;
            $surface += $q;
            // Source fiable = mat.thick ; repli sur le nombre devant « mm » dans le nom
            // (« …Epaisseur 140mm » → 140) si la colonne est vide. On garde la plus épaisse.
            $t = (int) ($l['thickness_mm'] ?? 0);
            if ($t <= 0 && preg_match('/(\d{2,3})\s*mm/i', $l['material_name'] ?? '', $m)) {
                $t = (int) $m[1];
            }
            if ($t > 0) $thickness = $thickness === null ? $t : max($thickness, $t);
        }
        if ($surface <= 0) return ['ite_surface_m2' => null, 'ite_prix_ttc_m2' => null, 'ite_epaisseur_mm' => null] + $crepi;

        $included = $bundleQtys + [(string) $surface => true];
        $coreTtc  = 0.0;
        foreach ($ite as $l) {
            $hasBrand = ($l['material_brand'] ?? '') !== '';
            $q        = (string) (float) ($l['quantity_estimate'] ?? 0);
            if ($hasBrand || isset($included[$q])) {
                if ($hasBrand) {
                    // Ligne d'isolation (à marque) : on PLANCHE son prix/m² à ITE_FLOOR_PU_TTC
                    // pour la commission (le prix client reste celui du devis). max(pu, 30) × qty
                    // au lieu du total_ttc → un isolant sous-facturé ne fait pas chuter la grille.
                    $coreTtc += max((float) ($l['unit_price_ttc'] ?? 0), self::ITE_FLOOR_PU_TTC)
                              * (float) ($l['quantity_estimate'] ?? 0);
                } else {
                    $coreTtc += (float) ($l['total_ttc'] ?? 0);
                }
            }
        }

        return [
            'ite_surface_m2'   => $surface,
            'ite_prix_ttc_m2'  => round($coreTtc / $surface, 2),
            'ite_epaisseur_mm' => $thickness,
        ] + $crepi;
    }

    /**
     * Matériels de remise VERLAINE (offres officielles) — LISTE D'EXCLUSION. Une ligne négative
     * portant l'un de ces matériels est une remise maison (Consuel, F&F, promos saisonnières,
     * primes…), PAS un geste du commercial → déduite de l'écart au tarif. Liste CONTRÔLÉE : à
     * compléter quand une nouvelle offre officielle est créée côté CRM.
     * (Ids résolus — COALESCE(id_material_pac, id_material) — vérifiés sur la base 09/2026.)
     */
    private const VERLAINE_REMISE_MATERIALS = [
        1655,             // Remise CONSUEL
        1658, 1657, 1572, // Remise F&F / Friends & Family (AGENCE)
        1659, 1896,       // Remise fin de mois (+ 28/02)
        1948, 1947,       // Black Friday (+ OFFRE 2026)
        1977,             // Offre de Noël 2026
        2027,             // Offre – Prime Verlaine
        1548,             // MaPrimeVerlaine
        3206,             // Remise Alerte Canicule
        1666,             // Thermostat offert
        1645,             // Offre TRIO
        1604, 3240,       // Offre rentrée 2026 / borne offerte
    ];

    /**
     * SURCHARGE du tarif de référence d'une offre PV, par id matériel. Par défaut la référence
     * est `price_material + price_pose` DU MATÉRIEL POSÉ SUR LE DEVIS — vérifié sur 2 mois : elle
     * tombe exactement sur le total le plus fréquent (GV 3/6/9 kWc → 6 990 / 10 490 / 13 490).
     * Cette table ne sert qu'à corriger un tarif catalogue erroné sans toucher au CRM
     * (ex. « GV 3 kWc à 7 390 » : 15 devis, aucun vendu à ce prix → entrée suspecte).
     * Format : id_material => prix TTC de référence (matériel + pose).
     */
    private const PV_OFFER_REFERENCE_OVERRIDE = [
        // 1234 => 6990,
    ];

    /**
     * Remise COMMERCIALE d'un devis PV = ce que le commercial a consenti de sa poche.
     *
     * Principe (validé sur données réelles, PV pur août 2026) : on ne cherche PLUS à classer
     * chaque ligne de remise (impossible — un même matériel porte des remises commerciales ET
     * des campagnes Verlaine, et beaucoup de campagnes sont saisies en texte libre). On compare
     * le devis à son TARIF DE RÉFÉRENCE, puis on retranche les remises maison reconnues :
     *
     *   1. référence = price_material + price_pose de l'offre PV posée sur le devis
     *   2. écart     = référence − total TTC du devis     (≤ 0 → aucune remise : devis au tarif
     *                  ou au-dessus, c.-à-d. avec options → hors périmètre, décision métier)
     *   3. verlaine  = Σ |lignes négatives ∈ liste d'exclusion|
     *   4. remise    = max(0, écart − verlaine)
     *
     * Limite assumée : une campagne Verlaine saisie en LIGNE LIBRE (sans matériel dédié) n'est
     * pas reconnue → comptée comme commerciale (~12 % des devis sous le tarif, mesuré). Le champ
     * CRM « type de remise » demandé par ailleurs ramènera ce taux à zéro.
     *
     * Renvoie 0 pour tout devis sans offre PV identifiable (PAC, ITE…) : la règle de malus
     * « Malus remise commerciale (-200) » ne vit que dans le groupe PV.
     */
    private function remiseCommerciale(array $lines, float $globalTtc): float
    {
        // 1. Tarif de référence = celui du matériel d'offre RÉELLEMENT posé (plusieurs matériels
        //    coexistent pour un même couple offre/puissance : variantes, révisions tarifaires).
        //    On prend le plus élevé si le devis porte plusieurs lignes d'offre.
        $reference = 0.0;
        foreach ($lines as $l) {
            if (!empty($l['is_pose'])) continue;                                   // ligne MATÉRIEL only
            if (stripos((string) ($l['material_brand'] ?? ''), 'OFFRE') !== 0) continue;
            $priceMaterial = (float) ($l['price_material'] ?? 0);
            if ($priceMaterial <= 0) continue;
            $candidate = self::PV_OFFER_REFERENCE_OVERRIDE[(int) ($l['material_id'] ?? 0)]
                      ?? ($priceMaterial + (float) ($l['price_pose'] ?? 0));
            if ($candidate > $reference) $reference = (float) $candidate;
        }
        if ($reference <= 0) return 0.0;                 // pas d'offre PV → hors périmètre

        // 2. Écart au tarif. Devis vendu au tarif ou au-dessus (options) → rien à signaler.
        $ecart = $reference - $globalTtc;
        if ($ecart <= 0) return 0.0;

        // 3. Remises Verlaine officielles présentes sur le devis (à leur montant SAISI : si le
        //    commercial gonfle un F&F, l'excédent reste dans l'écart et sera donc compté).
        $verlaine = 0.0;
        foreach ($lines as $l) {
            $ttc = (float) ($l['total_ttc'] ?? 0);
            if ($ttc >= 0) continue;
            if (in_array((int) ($l['material_id'] ?? 0), self::VERLAINE_REMISE_MATERIALS, true)) {
                $verlaine += -$ttc;
            }
        }

        // 4. Ce qui reste inexpliqué = le geste commercial.
        return round(max(0.0, $ecart - $verlaine), 2);
    }

    /** Agrégats dérivés des lignes, fusionnés dans le devis (ITE + remise commerciale).
     *  `$globalTtc` = total TTC du devis : la remise commerciale se mesure par l'écart au tarif
     *  de référence de l'offre, donc au niveau DEVIS et pas ligne à ligne. */
    private function lineAggregates(array $lines, float $globalTtc = 0.0): array
    {
        return $this->iteAggregates($lines)
             + ['remise_commerciale' => $this->remiseCommerciale($lines, $globalTtc)];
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
            // Date de pose effective = celle du PROJET (où la pose est réellement saisie),
            // le champ devis e.date_pose étant vide ~50% du temps. Repli sur le devis si le
            // projet n'a rien. Sous-requête corrélée → indépendante des jointures.
            "COALESCE(NULLIF(NULLIF((SELECT p.date_pose FROM iso_projects p WHERE p.id_project = e.id_project),'0000-00-00'),'0000-00-00 00:00:00'), NULLIF(NULLIF(e.date_pose,'0000-00-00'),'0000-00-00 00:00:00')) AS pose_effective",
            'e.global_ht',
            'e.global_ttc',
            // Reste à charge = prix TTC − aides (prime CEE + MaPrimeRénov). Niveau devis.
            "(e.global_ttc - COALESCE(e.global_contrib,0) - COALESCE(e.global_anah,0)) AS reste_a_charge",
            // Flag CRM (créé 17/09/2026) : PAC à 1 euro (1 oui / 0 non / NULL non renseigné). Source
            // FIABLE (saisie au devis), remplace l'ancienne heuristique reste_a_charge=1.
            'e.is_pac_1euro',
            // Montant de commission fixe imposé au niveau du PROJET (0 = non défini). Sert
            // à un groupe de règles EXCLUSIF qui remplace la commission calculée.
            "COALESCE(proj.fee_fixed_amount, 0) AS fee_fixed_amount",
            // ── Éligibilité ITE (spéc clôture mensuelle) : accord mairie + acompte ──
            // Accord mairie = statut terminal du dossier mairie (2 « Accord mairie »,
            // 13 « … avec prescription »). date_dpm = date de l'accord (statut terminal → stable).
            'proj.status_dpm',
            'proj.date_dpm',
            'proj.status_paiement',
            'proj.date_paiement',   // paiement COURANT (référence ; écrasé au solde)
            // Date du 1er ACOMPTE encaissé, depuis l'historique de suivi iso_suivi_dossier :
            // id_type=11 (paiement), statuts d'acompte 7/10/18/19/25/26 → MIN(date_dossier) = date réelle.
            // Table INDEXÉE sur id_project (EXPLAIN: ref, ~13 lignes/projet) → rapide, et append-only
            // donc la date SURVIT au passage au solde (contrairement à proj.date_paiement).
            // NULLIF(...,'0000-00-00') : la ligne « Acompte reçu » (statut 10) est souvent saisie SANS
            // date (0000-00-00), la vraie date arrivant sur la ligne « Acompte payé par chèque/virement »
            // (18/19). Sans le NULLIF, MIN attraperait la ligne vide (0000 = plus petite valeur) au lieu
            // de la date réelle. On ignore donc les dates nulles.
            // date_dossier <= CURDATE() : un acompte daté dans le FUTUR (chèque post-daté / faute de
            // saisie) n'est pas encore reçu → on l'ignore (comme la pose, cf. INSTALLED).
            "(SELECT MIN(NULLIF(sd.date_dossier, '0000-00-00')) FROM iso_suivi_dossier sd
               WHERE sd.id_project = e.id_project AND sd.id_type = 11
                 AND sd.status_dossier IN (7,10,18,19,25,26)
                 AND sd.date_dossier <= CURDATE()) AS acompte_date",
            // acompte_paye = existence d'une ligne d'acompte encaissé (INDÉPENDANT de la date exacte : un
            // acompte reçu mais saisi sans date reste « payé »). Même garde anti-futur que l'éligibilité.
            "(SELECT COUNT(*) FROM iso_suivi_dossier sd
               WHERE sd.id_project = e.id_project AND sd.id_type = 11
                 AND sd.status_dossier IN (7,10,18,19,25,26)
                 AND sd.date_dossier <= CURDATE()) AS acompte_count",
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
            'installation_date' => $this->date($r['pose_effective']),   // pose PROJET en priorité (devis en repli)
            // ── Éligibilité ITE (accord mairie + acompte) — voir spéc clôture mensuelle ──
            'permit_status'     => (int) ($r['status_dpm'] ?? 0),
            'permit_date'       => $this->date($r['date_dpm'] ?? null),          // date de l'accord mairie (statut terminal)
            'accord_mairie'     => in_array((int) ($r['status_dpm'] ?? 0), [2, 13], true),
            'payment_status'    => (int) ($r['status_paiement'] ?? 0),
            'payment_date'      => $this->date($r['date_paiement'] ?? null),     // paiement COURANT (peut être le solde)
            // Acompte : date RÉELLE du 1er acompte (iso_suivi_dossier) → survit au solde, exacte.
            'acompte_date'      => $this->date($r['acompte_date'] ?? null),
            'acompte_paye'      => ((int) ($r['acompte_count'] ?? 0)) > 0,
            'total_ht'          => (float)  $r['global_ht'],
            'total_ttc'         => (float)  $r['global_ttc'],
            'reste_a_charge'    => (float)  $r['reste_a_charge'],
            'pac_1euro'         => ((int) ($r['is_pac_1euro'] ?? 0)) === 1,   // PAC à 1 euro (flag CRM devis)
            'fee_fixed_amount'  => (float)  $r['fee_fixed_amount'],
            'created_at'        => $r['date_create'] ?: null,
            'affiliation_lead'   => $r['affiliation_lead'] ?? null,
            'commercial_origin'  => $r['commercial_origin'] ?? null,
            'commercial'        => [
                'id'           => (int) ($r['commercial_user_id'] ?? $r['user_create']),
                'first_name'   => (string) ($r['commercial_first_name'] ?? ''),
                'last_name'    => (string) ($r['commercial_last_name'] ?? ''),
                'category'     => $r['commercial_category'] ?? null,
                'id_affiliate' => $idAffiliate > 0 ? $idAffiliate : null,
                'affiliation'  => $idAffiliate > 0 ? ($r['commercial_affiliation_name'] ?? null) : null,
            ],
            'zone_type'         => $r['zone_type'] ?? null,
            // Le commercial ASSIGNÉ est-il aussi le CRÉATEUR du lead ? (bonus « lead perso »)
            'lead_is_self'      => (bool) ($r['lead_is_self'] ?? 0),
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
