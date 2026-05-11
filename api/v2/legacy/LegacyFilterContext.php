<?php
/**
 * LegacyFilterContext - port direct de jarvis-bridge-verlaine
 * `App\CRM\FunnelProvider\FilterContext`.
 *
 * Conteneur immuable des filtres SQL + accès mysqli pour les providers
 * du funnel-builder. Vit dans `legacy/` car couplé au schéma `iso_*`.
 */

final class LegacyFilterContext
{
    public function __construct(
        private readonly string $dateStart,
        private readonly string $dateEnd,
        private readonly string $whereClause,
        private readonly string $dedupSubquery,
        private readonly string $signedDateFilter,
        private readonly string $devisDateFilter,
        private readonly string $poseDateFilter,
        private readonly string $injectionSourceFilter,
        private readonly mysqli $db,
    ) {}

    public function getDateStart(): string             { return $this->dateStart; }
    public function getDateEnd(): string               { return $this->dateEnd; }
    public function getWhereClause(): string           { return $this->whereClause; }
    public function getDedupSubquery(): string         { return $this->dedupSubquery; }
    public function getSignedDateFilter(): string      { return $this->signedDateFilter; }
    public function getDevisDateFilter(): string       { return $this->devisDateFilter; }
    public function getPoseDateFilter(): string        { return $this->poseDateFilter; }
    public function getInjectionSourceFilter(): string { return $this->injectionSourceFilter; }
    public function getDb(): mysqli                    { return $this->db; }

    public function fetchOne(string $sql): ?array
    {
        $r = $this->db->query($sql);
        if (!$r) return null;
        $row = $r->fetch_assoc();
        $r->free();
        return $row ?: null;
    }

    public function fetchAll(string $sql): array
    {
        $r = $this->db->query($sql);
        if (!$r) return [];
        $rows = [];
        while ($row = $r->fetch_assoc()) $rows[] = $row;
        $r->free();
        return $rows;
    }

    public function esc(string $val): string
    {
        return $this->db->real_escape_string($val);
    }
}
