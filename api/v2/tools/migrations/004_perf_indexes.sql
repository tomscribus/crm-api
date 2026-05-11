-- 004_perf_indexes.sql
--
-- Adds covering indexes used by the new API v2 reporting / leads endpoints.
-- A `CREATE INDEX` is technically an `ALTER TABLE` but has zero functional
-- impact on the legacy CRM (no schema change, no row layout change, just
-- a B-tree side-table). Decision logged in api-improvements-5-prs plan.
--
-- Apply with:
--   docker exec groupeverlaine_mysql mariadb -uroot -p<pass> crmgroup_db58 < 004_perf_indexes.sql
--
-- Each statement is wrapped in an `IF NOT EXISTS` clause so the script is
-- idempotent (safe to re-run).

-- Leads list cursor pagination (date DESC, id_injection_track DESC).
CREATE INDEX IF NOT EXISTS idx_iso_injections_track_date_id
  ON iso_injections_track (date, id_injection_track);

-- Leads stats / filters by source_page.
CREATE INDEX IF NOT EXISTS idx_iso_injections_track_source_page
  ON iso_injections_track (source_page);

-- Leads stats by utm_source.
CREATE INDEX IF NOT EXISTS idx_iso_injections_track_utm_source
  ON iso_injections_track (utm_source);

-- Funnel uses date_create + id_status_com on iso_projects (very common WHERE).
CREATE INDEX IF NOT EXISTS idx_iso_projects_date_status
  ON iso_projects (date_create, id_status_com);

-- ACL: list by id_crmuser (sales) + date.
CREATE INDEX IF NOT EXISTS idx_iso_projects_user_date
  ON iso_projects (id_crmuser, date_create);

-- iso_prestations is joined on every funnel by `id_project`. There's already
-- one in production but verify by adding IF NOT EXISTS.
CREATE INDEX IF NOT EXISTS idx_iso_prestations_project
  ON iso_prestations (id_project);

-- iso_status_com lookups by `corresp_master_com` (settings list).
CREATE INDEX IF NOT EXISTS idx_iso_status_com_corresp
  ON iso_status_com (corresp_master_com);
