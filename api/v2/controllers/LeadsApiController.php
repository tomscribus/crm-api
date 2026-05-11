<?php
/**
 * LeadsApiController - lecture + injection des leads (`iso_injections_track`).
 *
 * Endpoints :
 *   GET  /leads         (filtres + pagination + tri)
 *   GET  /leads/stats   (compteurs valid/duplicate/fraudulent)
 *   GET  /leads/:id     (détail)
 *   POST /leads/inject  (forward CRM, cap `leads.inject`)
 */

require_once __DIR__ . '/../legacy/LegacyLeadsStore.php';
require_once __DIR__ . '/../legacy/LegacyLeadInjector.php';
require_once __DIR__ . '/../domain/Capabilities.php';
require_once __DIR__ . '/../domain/Webhooks.php';

final class LeadsApiController
{
    public static function index(): void
    {
        Caps::require($GLOBALS['currentCaps'] ?? [], Caps::LEADS_LIST);

        $filters = self::readFilters();
        $store = LegacyLeadsStore::fromGlobals();
        $result = $store->list($filters);
        $payload = ['data' => $result['rows'], 'per_page' => $result['per_page']];
        if ($result['total'] !== null) {
            $payload['total'] = $result['total'];
            $payload['page']  = $result['page'];
            $payload['pages'] = $result['pages'];
        }
        if ($result['next_cursor'] !== null) {
            $payload['next_cursor'] = $result['next_cursor'];
        }
        Response::ok($payload);
    }

    public static function stats(): void
    {
        Caps::require($GLOBALS['currentCaps'] ?? [], Caps::LEADS_LIST);

        $store = LegacyLeadsStore::fromGlobals();
        Response::ok(['data' => $store->stats(self::readFilters(/*paged*/ false))]);
    }

    public static function show(array $params): void
    {
        Caps::require($GLOBALS['currentCaps'] ?? [], Caps::LEADS_LIST);

        $id = (int) ($params['id'] ?? 0);
        if ($id <= 0) Response::invalidField('id', 'Invalid lead id');
        $row = LegacyLeadsStore::fromGlobals()->findById($id);
        if ($row === null) Response::notFound('Lead not found');
        Response::ok(['data' => $row]);
    }

    public static function inject(): void
    {
        Caps::require($GLOBALS['currentCaps'] ?? [], Caps::LEADS_INJECT);

        $payload = Request::json();
        if (!is_array($payload) || $payload === []) {
            Response::badRequest('Empty payload');
        }
        $missing = [];
        foreach (['first_name', 'last_name', 'tel1', 'email'] as $f) {
            if (!isset($payload[$f]) || trim((string) $payload[$f]) === '') $missing[] = $f;
        }
        if ($missing !== []) Response::missingFields($missing);
        if (!filter_var((string) $payload['email'], FILTER_VALIDATE_EMAIL)) {
            Response::invalidField('email', 'Invalid email');
        }

        $injector = LegacyLeadInjector::fromConfig();
        if (!$injector->isConfigured()) {
            Response::serviceUnavailable('Lead injection is not configured');
        }
        $result = $injector->inject($payload);

        // Fire-and-forget webhook : best-effort, never blocks the HTTP reply.
        if ($result['ok']) {
            try {
                Webhooks::fromGlobals()->emit('lead.injected', [
                    'first_name' => (string) $payload['first_name'],
                    'last_name'  => (string) $payload['last_name'],
                    'email'      => (string) $payload['email'],
                    'phone'      => (string) ($payload['tel1'] ?? ''),
                    'signal'     => $result['signal'],
                    'utm'        => [
                        'source'   => (string) ($payload['utm_source']   ?? ''),
                        'medium'   => (string) ($payload['utm_medium']   ?? ''),
                        'campaign' => (string) ($payload['utm_campain']  ?? ''),
                    ],
                ]);
            } catch (\Throwable $e) {
                Logger::error('webhooks.emit_lead_injected_failed', ['error' => $e->getMessage()]);
            }
        }

        Response::send($result['status'], [
            'ok'        => $result['ok'],
            'signal'    => $result['signal'],
            'crm_reply' => $result['body'],
        ]);
    }

    private static function readFilters(bool $paged = true): array
    {
        $g = $_GET;
        $f = [
            'q'          => isset($g['q'])          ? (string) $g['q']          : '',
            'status'     => isset($g['status'])     ? (string) $g['status']     : '',
            'source'     => isset($g['source'])     ? (string) $g['source']     : '',
            'utm_source' => isset($g['utm_source']) ? (string) $g['utm_source'] : '',
            'date_start' => isset($g['date_start']) ? (string) $g['date_start'] : '',
            'date_end'   => isset($g['date_end'])   ? (string) $g['date_end']   : '',
        ];
        if ($paged) {
            $f['per_page'] = isset($g['per_page']) ? (int) $g['per_page'] : 50;
            $f['sort']     = isset($g['sort'])     ? (string) $g['sort']  : 'date_desc';
            // Cursor pagination is opt-in : either pass `cursor=` (empty for the
            // first page, or a value returned in `next_cursor`), or omit it and
            // use the classic `page=` numbering. This keeps both contracts clean
            // without ambiguous defaults.
            if (array_key_exists('cursor', $g)) {
                $f['cursor']   = (string) $g['cursor'];
                $f['use_cursor'] = true;
            } else {
                $f['page']     = isset($g['page']) ? (int) $g['page'] : 1;
            }
        }
        return $f;
    }
}
