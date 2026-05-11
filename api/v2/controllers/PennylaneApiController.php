<?php
/**
 * PennylaneApiController - intégration Pennylane (lecture seule).
 *
 * Endpoints :
 *   GET /integrations/pennylane/invoices
 *   GET /integrations/pennylane/payments
 */

require_once __DIR__ . '/../domain/PennylaneClient.php';
require_once __DIR__ . '/../domain/Capabilities.php';
require_once __DIR__ . '/../Logger.php';

final class PennylaneApiController
{
    public static function invoices(): void
    {
        Caps::require($GLOBALS['currentCaps'] ?? [], Caps::INTEGRATIONS_PENNYLANE);
        $idMandator = max(1, (int) ($_GET['id_mandator'] ?? 1));
        $cursor = (string) ($_GET['cursor'] ?? '');
        $limit  = (int) ($_GET['limit'] ?? 100);

        try {
            $page = PennylaneClient::fromGlobals()->listInvoicesPage(
                (string) ($_GET['date_start'] ?? ''),
                (string) ($_GET['date_end'] ?? ''),
                $idMandator,
                $cursor,
                $limit,
            );
            $summary = PennylaneClient::fromGlobals()->summarizeInvoices($page['invoices']);
            Response::ok([
                'data'        => $summary['rows'],
                'totals'      => $summary['totals'],
                'has_more'    => $page['has_more'],
                'next_cursor' => $page['next_cursor'],
            ]);
        } catch (Throwable $e) {
            Logger::error('pennylane.invoices_failed', ['error' => $e->getMessage()]);
            Response::upstreamError('Pennylane invoices unavailable');
        }
    }

    public static function payments(): void
    {
        Caps::require($GLOBALS['currentCaps'] ?? [], Caps::INTEGRATIONS_PENNYLANE);
        $idMandator = max(1, (int) ($_GET['id_mandator'] ?? 1));
        try {
            $payments = PennylaneClient::fromGlobals()->listPayments(
                (string) ($_GET['date_start'] ?? ''),
                (string) ($_GET['date_end'] ?? ''),
                $idMandator,
            );
            $summary = PennylaneClient::fromGlobals()->summarizePayments($payments);
            Response::ok(['data' => $summary['rows'], 'totals' => $summary['totals']]);
        } catch (Throwable $e) {
            Logger::error('pennylane.payments_failed', ['error' => $e->getMessage()]);
            Response::upstreamError('Pennylane payments unavailable');
        }
    }
}
