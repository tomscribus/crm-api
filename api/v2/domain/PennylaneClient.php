<?php
/**
 * PennylaneClient - client HTTP pour l'API externe Pennylane
 * (https://app.pennylane.com/api/external/v2).
 *
 * Stable : aucune dépendance au schéma Verlaine. Lit le token via
 * `iso_mandators.pennylane_token` (fallback transitoire — sera porté en
 * `sales_mandators` ou en setting tenant en phase 3).
 *
 * Cache (`sales_pennylane_*`) : tables sales-only (préfixe `sales_`)
 * créées à la volée. Portables D1.
 */

require_once __DIR__ . '/../legacy/LegacyDb.php';
require_once __DIR__ . '/../Logger.php';

final class PennylaneClient
{
    private const BASE_URL              = 'https://app.pennylane.com/api/external/v2';
    private const CACHE_TTL_TOKEN       = 600;
    private const CUSTOMER_BATCH        = 8;
    private const CUSTOMER_CACHE_TABLE  = 'sales_pennylane_customer_cache';
    private const CUSTOMER_CACHE_TTL    = 30 * 86400;
    private const PAYMENT_BATCH         = 8;
    private const PAYMENT_CACHE_TABLE   = 'sales_pennylane_invoice_payment_cache';
    private const PAYMENT_CACHE_TTL     = 30 * 86400;

    private static array $tokenCache = [];
    private static bool $cacheTableEnsured = false;
    private static bool $paymentCacheTableEnsured = false;

    /** @var array<int,string> */
    private array $customerNameCache = [];
    /** @var array<int,array{method:string,label:string}> */
    private array $paymentMethodCache = [];

    public function __construct(private readonly mysqli $db) {}

    public static function fromGlobals(): self
    {
        return new self(LegacyDb::singleton()->raw());
    }

    public function getToken(int $idMandator = 1): string
    {
        $key = (string) $idMandator;
        $now = time();
        if (isset(self::$tokenCache[$key]) && self::$tokenCache[$key]['exp'] > $now) {
            return self::$tokenCache[$key]['token'];
        }

        $stmt = $this->db->prepare('SELECT pennylane_token FROM iso_mandators WHERE id_mandator = ? LIMIT 1');
        if ($stmt === false) throw new RuntimeException('Unable to query mandator token');
        $stmt->bind_param('i', $idMandator);
        $stmt->execute();
        $stmt->bind_result($token);
        $stmt->fetch();
        $stmt->close();

        $token = trim((string) $token);
        if ($token === '') throw new RuntimeException("Pennylane token not configured for mandator {$idMandator}");

        self::$tokenCache[$key] = ['token' => $token, 'exp' => $now + self::CACHE_TTL_TOKEN];
        return $token;
    }

    public function listInvoicesPage(string $dateStart, string $dateEnd, int $idMandator, string $cursor, int $limit): array
    {
        $filters = self::buildDateFilters($dateStart, $dateEnd);
        $token = $this->getToken($idMandator);
        $params = ['limit' => max(10, min(100, $limit)), 'sort' => '-date'];
        if ($filters !== []) $params['filter'] = json_encode($filters);
        if ($cursor !== '')  $params['cursor'] = $cursor;

        $res = $this->httpGet('/customer_invoices?' . http_build_query($params), $token);
        $items = self::asArray($res['items'] ?? []);
        $this->hydrateCustomerNames($items, $idMandator);

        return [
            'invoices'    => $items,
            'has_more'    => (bool) ($res['has_more'] ?? false),
            'next_cursor' => (string) ($res['next_cursor'] ?? ''),
        ];
    }

    public function listPayments(string $dateStart, string $dateEnd, int $idMandator = 1, int $lookbackDays = 90): array
    {
        $startWindow = $dateStart !== ''
            ? (new DateTimeImmutable($dateStart))->modify('-' . max(15, $lookbackDays) . ' days')->format('Y-m-d')
            : '';

        $filters = self::buildDateFilters($startWindow, $dateEnd);
        $invoices = $this->fetchAllInvoices($filters, $idMandator, 200);

        $payments = [];
        foreach ($invoices as $inv) {
            if (empty($inv['paid'])) continue;
            $updated = substr((string) ($inv['updated_at'] ?? ''), 0, 10);
            if ($updated === '' || !self::dateInRange($updated, $dateStart, $dateEnd)) continue;
            $payments[] = $inv;
        }

        $this->hydrateCustomerNames($payments, $idMandator);
        $this->hydratePaymentMethods($payments, $idMandator);

        $out = [];
        foreach ($payments as $inv) {
            $updated = substr((string) ($inv['updated_at'] ?? ''), 0, 10);
            $out[] = [
                'id'             => $inv['id'] ?? null,
                'date'           => $updated,
                'amount'         => round((float) ($inv['amount'] ?? 0), 2),
                'currency'       => (string) ($inv['currency'] ?? 'EUR'),
                'reference'      => (string) ($inv['_payment_label'] ?? ''),
                'payment_method' => (string) ($inv['_payment_method'] ?? 'unknown'),
                'payment_label'  => (string) ($inv['_payment_label'] ?? ''),
                'invoice_id'     => $inv['id'] ?? null,
                'invoice_number' => (string) ($inv['invoice_number'] ?? ''),
                'invoice_date'   => (string) ($inv['date'] ?? ''),
                'invoice_amount' => round((float) ($inv['amount'] ?? 0), 2),
                'customer_id'    => $inv['customer']['id'] ?? null,
                'customer_name'  => (string) ($inv['_customer_name'] ?? ''),
            ];
        }
        usort($out, fn($a, $b) => strcmp($b['date'], $a['date']));
        return $out;
    }

    public function summarizeInvoices(array $invoices): array
    {
        $rows = [];
        $total = 0.0;
        $paid = 0.0;
        foreach ($invoices as $inv) {
            $amount = (float) ($inv['amount'] ?? 0);
            $total += $amount;
            $isPaid = (bool) ($inv['paid'] ?? false);
            if ($isPaid) $paid += $amount;

            $rows[] = [
                'id'             => $inv['id'] ?? null,
                'invoice_number' => (string) ($inv['invoice_number'] ?? ''),
                'date'           => (string) ($inv['date'] ?? ''),
                'deadline'       => (string) ($inv['deadline'] ?? ''),
                'currency'       => (string) ($inv['currency'] ?? 'EUR'),
                'amount'         => round($amount, 2),
                'amount_due'     => round((float) ($inv['remaining_amount_with_tax'] ?? 0), 2),
                'is_paid'        => $isPaid,
                'is_draft'       => (bool) ($inv['draft'] ?? false),
                'is_credit_note' => self::isCreditNote($inv),
                'status'         => self::computeStatus($inv),
                'pdf_url'        => (string) ($inv['public_file_url'] ?? ''),
                'customer_id'    => $inv['customer']['id'] ?? null,
                'customer_name'  => (string) ($inv['_customer_name'] ?? ''),
            ];
        }
        return [
            'rows'   => $rows,
            'totals' => [
                'count'      => count($rows),
                'total'      => round($total, 2),
                'total_paid' => round($paid, 2),
                'total_due'  => round($total - $paid, 2),
            ],
        ];
    }

    public function summarizePayments(array $payments): array
    {
        $total = 0.0;
        foreach ($payments as $p) $total += (float) ($p['amount'] ?? 0);
        return [
            'rows'   => $payments,
            'totals' => ['count' => count($payments), 'total' => round($total, 2)],
        ];
    }

    private function fetchAllInvoices(array $filters, int $idMandator, int $maxPages): array
    {
        $token = $this->getToken($idMandator);
        $cursor = '';
        $all = [];
        for ($i = 0; $i < $maxPages; $i++) {
            $params = ['limit' => 100, 'sort' => '-date'];
            if ($filters !== []) $params['filter'] = json_encode($filters);
            if ($cursor !== '') $params['cursor'] = $cursor;

            $res = $this->httpGet('/customer_invoices?' . http_build_query($params), $token);
            $items = self::asArray($res['items'] ?? []);
            if ($items === []) break;
            foreach ($items as $it) $all[] = $it;
            if (empty($res['has_more'])) break;
            $cursor = (string) ($res['next_cursor'] ?? '');
            if ($cursor === '') break;
        }
        return $all;
    }

    private function hydrateCustomerNames(array &$invoices, int $idMandator): void
    {
        if ($invoices === []) return;
        $token = $this->getToken($idMandator);
        $this->ensureCustomerCacheTable();

        $allIds = [];
        foreach ($invoices as $inv) {
            $cid = (int) ($inv['customer']['id'] ?? 0);
            if ($cid > 0) $allIds[$cid] = true;
        }
        $allIds = array_keys($allIds);
        if ($allIds === []) return;

        $this->loadCustomerCache($allIds);

        $missing = [];
        foreach ($allIds as $cid) {
            if (!isset($this->customerNameCache[$cid])) $missing[] = $cid;
        }

        foreach (array_chunk($missing, self::CUSTOMER_BATCH) as $chunkIdx => $chunk) {
            if ($chunkIdx > 0) usleep(250_000);
            $results = $this->httpGetManyWithRetry(array_map(fn($id) => '/customers/' . $id, $chunk), $token);
            $insertRows = [];
            foreach ($chunk as $i => $cid) {
                $name = self::resolveCustomerName($results[$i] ?? []);
                $this->customerNameCache[$cid] = $name;
                $insertRows[] = [$cid, $name];
            }
            $this->persistCustomerNames($insertRows);
        }

        foreach ($invoices as &$inv) {
            $cid = (int) ($inv['customer']['id'] ?? 0);
            $inv['_customer_name'] = $this->customerNameCache[$cid] ?? '';
        }
        unset($inv);
    }

    private function hydratePaymentMethods(array &$invoices, int $idMandator): void
    {
        if ($invoices === []) return;
        $token = $this->getToken($idMandator);
        $this->ensurePaymentCacheTable();

        $allIds = [];
        foreach ($invoices as $inv) {
            $iid = (int) ($inv['id'] ?? 0);
            if ($iid > 0) $allIds[$iid] = true;
        }
        $allIds = array_keys($allIds);
        if ($allIds === []) return;

        $this->loadPaymentMethodCache($allIds);

        $missing = [];
        foreach ($allIds as $iid) {
            if (!isset($this->paymentMethodCache[$iid])) $missing[] = $iid;
        }

        foreach (array_chunk($missing, self::PAYMENT_BATCH) as $chunkIdx => $chunk) {
            if ($chunkIdx > 0) usleep(250_000);
            $paths = array_map(fn($id) => '/customer_invoices/' . $id . '/matched_transactions', $chunk);
            $results = $this->httpGetManyWithRetry($paths, $token);
            $insertRows = [];
            foreach ($chunk as $i => $iid) {
                $items = self::asArray($results[$i]['items'] ?? []);
                $label = '';
                foreach ($items as $tx) {
                    $l = trim((string) ($tx['label'] ?? ''));
                    if ($l !== '') { $label = $l; break; }
                }
                $method = self::inferPaymentMethod($label);
                $this->paymentMethodCache[$iid] = ['method' => $method, 'label' => $label];
                $insertRows[] = [$iid, $method, $label];
            }
            $this->persistPaymentMethods($insertRows);
        }

        foreach ($invoices as &$inv) {
            $iid = (int) ($inv['id'] ?? 0);
            $entry = $this->paymentMethodCache[$iid] ?? ['method' => 'unknown', 'label' => ''];
            $inv['_payment_method'] = $entry['method'];
            $inv['_payment_label']  = $entry['label'];
        }
        unset($inv);
    }

    private function ensurePaymentCacheTable(): void
    {
        if (self::$paymentCacheTableEnsured) return;
        $this->db->query('CREATE TABLE IF NOT EXISTS ' . self::PAYMENT_CACHE_TABLE . ' (
            id_invoice BIGINT UNSIGNED NOT NULL PRIMARY KEY,
            method VARCHAR(32) NOT NULL DEFAULT "unknown",
            label VARCHAR(512) NOT NULL DEFAULT "",
            updated_at INT UNSIGNED NOT NULL,
            INDEX idx_method (method)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        self::$paymentCacheTableEnsured = true;
    }

    private function loadPaymentMethodCache(array $ids): void
    {
        if ($ids === []) return;
        $minTs = time() - self::PAYMENT_CACHE_TTL;
        $list = implode(',', array_map('intval', $ids));
        $res = $this->db->query('SELECT id_invoice, method, label FROM ' . self::PAYMENT_CACHE_TABLE . ' WHERE id_invoice IN (' . $list . ') AND updated_at >= ' . $minTs);
        if (!$res) return;
        while ($row = $res->fetch_assoc()) {
            $this->paymentMethodCache[(int) $row['id_invoice']] = [
                'method' => (string) $row['method'],
                'label'  => (string) $row['label'],
            ];
        }
        $res->close();
    }

    private function persistPaymentMethods(array $rows): void
    {
        if ($rows === []) return;
        $now = time();
        $stmt = $this->db->prepare('REPLACE INTO ' . self::PAYMENT_CACHE_TABLE . ' (id_invoice, method, label, updated_at) VALUES (?, ?, ?, ?)');
        if ($stmt === false) return;
        foreach ($rows as [$iid, $method, $label]) {
            $stmt->bind_param('issi', $iid, $method, $label, $now);
            $stmt->execute();
        }
        $stmt->close();
    }

    private static function inferPaymentMethod(string $label): string
    {
        $l = strtolower($label);
        if ($l === '') return 'unknown';
        if (preg_match('/(cheque|cheq|cheq\.|chq|remise cheque)/u', $l)) return 'cheque';
        if (preg_match('/(prelevement|prélèvement|sepa|sdd|gocardless|stripe sepa)/u', $l)) return 'prelevement';
        if (preg_match('/(virement|sct|vir\\.|vir cb|sepa credit transfer|wire)/u', $l)) return 'virement';
        if (preg_match('/(carte|cb|stripe(?! sepa)|paypal|apple pay|google pay|payplug|adyen|sumup)/u', $l)) return 'cb';
        if (preg_match('/(especes|espèces|cash)/u', $l)) return 'especes';
        if (preg_match('/(traite|lcr|effet)/u', $l)) return 'lcr';
        return 'autre';
    }

    private function ensureCustomerCacheTable(): void
    {
        if (self::$cacheTableEnsured) return;
        $this->db->query('CREATE TABLE IF NOT EXISTS ' . self::CUSTOMER_CACHE_TABLE . ' (
            id_customer BIGINT UNSIGNED NOT NULL PRIMARY KEY,
            name VARCHAR(255) NOT NULL DEFAULT "",
            updated_at INT UNSIGNED NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        self::$cacheTableEnsured = true;
    }

    private function loadCustomerCache(array $ids): void
    {
        if ($ids === []) return;
        $minTs = time() - self::CUSTOMER_CACHE_TTL;
        $list = implode(',', array_map('intval', $ids));
        $res = $this->db->query('SELECT id_customer, name FROM ' . self::CUSTOMER_CACHE_TABLE . ' WHERE id_customer IN (' . $list . ') AND updated_at >= ' . $minTs);
        if (!$res) return;
        while ($row = $res->fetch_assoc()) {
            $this->customerNameCache[(int) $row['id_customer']] = (string) $row['name'];
        }
        $res->close();
    }

    private function persistCustomerNames(array $rows): void
    {
        if ($rows === []) return;
        $now = time();
        $stmt = $this->db->prepare('REPLACE INTO ' . self::CUSTOMER_CACHE_TABLE . ' (id_customer, name, updated_at) VALUES (?, ?, ?)');
        if ($stmt === false) return;
        foreach ($rows as [$cid, $name]) {
            $stmt->bind_param('isi', $cid, $name, $now);
            $stmt->execute();
        }
        $stmt->close();
    }

    private function httpGetManyWithRetry(array $paths, string $token): array
    {
        $remaining = $paths;
        $results = [];
        $maxRounds = 4;
        for ($round = 0; $round < $maxRounds && $remaining !== []; $round++) {
            $batch = $this->httpGetMany($remaining, $token, $retryAfter);
            $newRemaining = [];
            foreach ($remaining as $i => $path) {
                $entry = $batch[$i] ?? [];
                if (isset($entry['__rate_limited'])) {
                    $newRemaining[] = $path;
                } else {
                    $results[] = $entry;
                }
            }
            $remaining = $newRemaining;
            if ($remaining !== []) {
                $delay = max(1, $retryAfter ?: ($round + 1));
                sleep($delay);
            }
        }
        foreach ($remaining as $_) $results[] = [];
        return $results;
    }

    private function httpGetMany(array $paths, string $token, ?int &$retryAfter = null): array
    {
        $retryAfter = 0;
        if ($paths === []) return [];
        $mh = curl_multi_init();
        $handles = [];
        foreach ($paths as $i => $p) {
            $ch = curl_init(self::BASE_URL . $p);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 25,
                CURLOPT_HTTPHEADER     => ['Accept: application/json', 'Authorization: Bearer ' . $token],
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[$i] = $ch;
        }

        $running = null;
        do {
            $status = curl_multi_exec($mh, $running);
            if ($running) curl_multi_select($mh, 1.0);
        } while ($running > 0 && $status === CURLM_OK);

        $out = [];
        foreach ($handles as $i => $ch) {
            $body = curl_multi_getcontent($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);

            if ($code === 429) {
                if (preg_match('/retry in (\d+)/i', (string) $body, $m)) {
                    $retryAfter = max($retryAfter, (int) $m[1]);
                }
                $out[$i] = ['__rate_limited' => true];
                continue;
            }
            if ($code >= 400 || $body === false) {
                Logger::error('pennylane.customer_fetch_failed', ['code' => $code, 'path' => $paths[$i] ?? '']);
                $out[$i] = [];
                continue;
            }
            $decoded = json_decode((string) $body, true);
            $out[$i] = is_array($decoded) ? $decoded : [];
        }
        curl_multi_close($mh);
        return $out;
    }

    private function httpGet(string $path, string $token): array
    {
        $url = self::BASE_URL . $path;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 25,
            CURLOPT_HTTPHEADER     => ['Accept: application/json', 'Authorization: Bearer ' . $token],
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);

        if ($body === false) throw new RuntimeException('Pennylane HTTP error: ' . $err);
        if ($code === 429) {
            $wait = 1;
            if (preg_match('/retry in (\d+)/i', (string) $body, $m)) $wait = max(1, (int) $m[1]);
            sleep(min(5, $wait));
            return $this->httpGet($path, $token);
        }
        if ($code >= 400) {
            Logger::error('pennylane.http_error', ['code' => $code, 'url' => $url, 'body_excerpt' => substr((string) $body, 0, 500)]);
            throw new RuntimeException('Pennylane HTTP ' . $code . ' : ' . substr((string) $body, 0, 240));
        }
        $decoded = json_decode((string) $body, true);
        return is_array($decoded) ? $decoded : [];
    }

    private static function buildDateFilters(string $dateStart, string $dateEnd): array
    {
        $filters = [];
        if ($dateStart !== '') $filters[] = ['field' => 'date', 'operator' => 'gteq', 'value' => $dateStart];
        if ($dateEnd !== '')   $filters[] = ['field' => 'date', 'operator' => 'lteq', 'value' => $dateEnd];
        return $filters;
    }

    private static function asArray(mixed $val): array
    {
        if (is_array($val)) return $val;
        if (is_object($val)) return (array) $val;
        return [];
    }

    private static function resolveCustomerName(array $payload): string
    {
        $c = $payload['customer'] ?? $payload;
        if (!is_array($c)) return '';
        if (!empty($c['name'])) return (string) $c['name'];
        $first = trim((string) ($c['first_name'] ?? ''));
        $last  = trim((string) ($c['last_name'] ?? ''));
        $full  = trim($first . ' ' . $last);
        if ($full !== '') return $full;
        $emails = $c['emails'] ?? [];
        if (is_array($emails) && $emails !== []) return (string) $emails[0];
        return (string) ($c['email'] ?? '');
    }

    private static function isCreditNote(array $inv): bool
    {
        if (!empty($inv['credit_note'])) return true;
        $status = strtolower((string) ($inv['status'] ?? ''));
        return $status === 'credit_note' || $status === 'cancelled';
    }

    private static function computeStatus(array $inv): string
    {
        if (self::isCreditNote($inv)) return 'credit_note';
        if (!empty($inv['draft']))    return 'draft';
        if (!empty($inv['paid']))     return 'paid';
        $deadline = (string) ($inv['deadline'] ?? '');
        if ($deadline !== '' && $deadline < date('Y-m-d')) return 'overdue';
        return 'pending';
    }

    private static function dateInRange(string $date, string $start, string $end): bool
    {
        if ($start !== '' && $date < $start) return false;
        if ($end !== '' && $date > $end)   return false;
        return true;
    }
}
