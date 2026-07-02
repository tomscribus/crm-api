<?php
/**
 * POST /api/v2/projects/fee-status  — marque des projets comme « commission payée »
 * (iso_projects.fee_status = 'paid' ; le champ est un VARCHAR, défaut 'unpaid').
 * Body : {"ids":[...]} = ids de DEVIS (id_prestation) → on remonte au projet en interne.
 *
 * Appelé machine-à-machine par fee-manager au moment où un relevé passe « payé »
 * (le flag remplace/complète le plancher de date anti-double-paiement du feed).
 * Idempotent : pose juste `= 'paid'`, donc rejouable sans risque (le DAF peut re-cliquer
 * « Payer » si l'appel a échoué). Auth : bootstrap global (comme le feed /estimates),
 * pas de capability dédiée — c'est un flag non destructif posé par le PAT de service.
 */

require_once __DIR__ . '/../legacy/LegacyDb.php';

class ProjectsFeeStatusApiController
{
    public static function markPaid(): void
    {
        $body = Request::json();
        Request::require($body, ['ids']);

        $ids = self::cleanIds($body['ids']);
        if (!$ids) {
            Response::invalidField('ids', 'No project selected');
        }

        // ⚠️ Les `ids` reçus sont des ids de DEVIS (fee-manager stocke `dealProjectId =
        // id_prestation`, un nom trompeur). On remonte donc au PROJET via iso_prestations
        // avant de flaguer. Que des (int) positifs → interpolation sûre (pas de prepared
        // stmt ici). 'paid' est un littéral constant (varchar : défaut 'unpaid' → 'paid').
        $in = implode(',', $ids);
        LegacyDb::singleton()->exec(
            "UPDATE iso_projects SET fee_status = 'paid'
             WHERE id_project IN (SELECT id_project FROM iso_prestations WHERE id_prestation IN ({$in}))"
        );

        Response::ok(['updated' => count($ids)]);
    }

    /** @return int[] entiers positifs, dédupliqués */
    private static function cleanIds($raw): array
    {
        if (!is_array($raw)) return [];
        $ids = [];
        foreach ($raw as $v) {
            $n = (int) $v;
            if ($n > 0) $ids[$n] = $n;   // clé = valeur → dédup
        }
        return array_values($ids);
    }
}
