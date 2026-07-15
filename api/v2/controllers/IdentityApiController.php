<?php
/**
 * GET /identity — résolution d'identité pour les apps front (ex. fee-manager).
 *
 * Endpoint PUBLIC (bypass l'auth aud=identity du bootstrap) qui fait sa PROPRE
 * vérif : il accepte un token IdP signé d'une app enregistrée (whitelist d'auds),
 * lit l'email du PORTEUR, et renvoie UNIQUEMENT son `id_crmuser` + `id_affiliate`.
 *
 * Sécu : token forcément signé par l'IdP (JWKS) + aud ∈ whitelist + auto-scopé
 * (on ne résout que l'identité du porteur, jamais un email arbitraire). N'élargit
 * PAS l'auth globale du CRM (qui reste aud=identity).
 */

require_once __DIR__ . '/../IdpAuth.php';
require_once __DIR__ . '/../legacy/LegacyDb.php';

class IdentityApiController
{
    // Audiences acceptées : l'identité (cookie id_at) + les apps front enregistrées.
    private const ALLOWED_AUDS = ['identity', 'fees.groupeverlaine.com'];

    public static function resolve(): void
    {
        $token = IdpAuth::bearerToken();
        if ($token === null) {
            Response::unauthorized('Missing bearer token');
            return;
        }

        $claims = IdpAuth::verifyTokenForAudiences($token, self::ALLOWED_AUDS);
        if ($claims === null) {
            Response::unauthorized('Invalid or untrusted token');
            return;
        }

        // email/roles : top-level (token identité) OU sous `properties` (token app).
        $props = is_array($claims['properties'] ?? null) ? $claims['properties'] : [];
        $email = strtolower(trim((string)($claims['email'] ?? $props['email'] ?? '')));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
            Response::unauthorized('No valid email claim');
            return;
        }

        $esc = mysqli_real_escape_string($GLOBALS['db'], $email);
        $row = LegacyDb::singleton()->fetchOne(
            "SELECT cu.id_crmuser, cu.user_name,
                    COALESCE(t.id_affiliate, 0) AS id_affiliate,
                    COALESCE((SELECT ag.id_affiliate FROM iso_affiliates_agencies ag
                              WHERE ag.id_crmuser = cu.id_crmuser LIMIT 1), 0) AS owned_affiliate
             FROM iso_crmusers cu
             LEFT JOIN iso_teams t ON t.id_team = cu.id_team
             WHERE cu.email = '{$esc}' AND cu.is_inactive = 0
             LIMIT 1"
        );
        if (!$row || (int)($row['id_crmuser'] ?? 0) === 0) {
            Response::error(404, 'NO_CRM_USER', 'No active CRM account linked to this identity');
            return;
        }

        $roles = is_array($claims['roles'] ?? null)
            ? $claims['roles']
            : (is_array($props['roles'] ?? null) ? $props['roles'] : []);

        // Périmètre manager : les crmusers gérés par CE porteur (iso_crmusers_managers).
        // Auto-scopé (id_manager = le porteur résolu) → fee-manager s'en sert pour canManage.
        // Best-effort : jamais casser /identity si la table n'existe pas.
        $mid = (int) $row['id_crmuser'];
        $managed = [];
        try {
            $managed = array_values(array_filter(array_map('intval', array_column(
                LegacyDb::singleton()->fetchAll(
                    "SELECT id_crmuser FROM iso_crmusers_managers WHERE id_manager = {$mid}"
                ), 'id_crmuser'
            ))));
        } catch (\Throwable $e) {
            $managed = [];
        }

        Response::ok(['data' => [
            'id_crmuser'         => (int) $row['id_crmuser'],
            'user_name'          => (string) $row['user_name'],
            'email'              => $email,
            'id_affiliate'       => (int) $row['id_affiliate'],
            'owned_affiliate_id' => (int) $row['owned_affiliate'],
            'roles'              => array_values(array_filter((array) $roles, 'is_string')),
            'managed_crmusers'   => $managed,
        ]]);
    }
}
