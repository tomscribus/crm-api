<?php
/**
 * LegacyLeadInjector - port direct de jarvis-bridge-verlaine
 * `App\Http\Controller\LeadInjectionController`.
 *
 * Forward d'un lead vers l'endpoint legacy CRM
 * (https://crm.groupeverlaine.net/inject-lead-site.php?key=...).
 *
 * Vit dans `legacy/` car (a) couplé à un endpoint legacy spécifique Verlaine
 * et (b) le format de réponse parse des chaînes magiques ("FRAUDULEUSE",
 * "DOUBLON", "Veuillez renseigner") qui disparaîtront en phase 2.
 */

require_once __DIR__ . '/../Logger.php';

final class LegacyLeadInjector
{
    public function __construct(
        private readonly string $crmUrl,
        private readonly string $crmKey,
        private readonly string $defaultSourcePage,
    ) {}

    public static function fromConfig(): self
    {
        return new self(
            (string) Config::get('CRM_INJECTION_URL', ''),
            (string) Config::get('CRM_INJECTION_KEY', ''),
            (string) Config::get('CRM_INJECTION_SOURCEPAGE', 'inject-lead-provider'),
        );
    }

    public function isConfigured(): bool
    {
        return $this->crmUrl !== '' && $this->crmKey !== '';
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{ok:bool, status:int, body:string, signal:string}
     */
    public function inject(array $payload): array
    {
        if (!$this->isConfigured()) {
            return ['ok' => false, 'status' => 503, 'body' => '', 'signal' => 'NOT_CONFIGURED'];
        }
        if (!isset($payload['sourcepage']) || $payload['sourcepage'] === '') {
            $payload['sourcepage'] = $this->defaultSourcePage;
        }

        $url = rtrim($this->crmUrl, '/') . '?key=' . urlencode($this->crmKey);

        $headers = [];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query($payload),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
            CURLOPT_HEADERFUNCTION => function ($_ch, string $line) use (&$headers): int {
                $trim = trim($line);
                if ($trim !== '' && str_contains($trim, ':')) {
                    [$k, $v] = explode(':', $trim, 2);
                    $headers[strtolower(trim($k))] = trim($v);
                }
                return strlen($line);
            },
        ]);
        $result = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($result === false || $err !== '') {
            Logger::error('lead_injector.curl_failed', ['error' => $err]);
            return ['ok' => false, 'status' => 502, 'body' => '', 'signal' => 'UPSTREAM_UNREACHABLE'];
        }

        $text = is_string($result) ? trim($result) : '';

        // Defense in depth: prefer the explicit `X-Inject-Signal` HTTP header
        // (added to the legacy CRM in tandem with this client). Fall back to
        // string-matching on the HTML body for older CRM builds that don't
        // emit the header yet — once every CRM instance is updated, the
        // string-matching branch can be removed in phase 2.
        $signalFromHeader = strtoupper((string) ($headers['x-inject-signal'] ?? ''));
        $allowed = ['OK', 'DUPLICATE', 'FRAUDULENT', 'REJECTED', 'UPSTREAM_ERROR'];
        if (in_array($signalFromHeader, $allowed, true)) {
            $signal = $signalFromHeader;
        } else {
            $isFraud   = str_contains($text, 'FRAUDULEUSE');
            $isReject  = str_contains($text, 'Veuillez renseigner');
            $isDoublon = str_contains($text, 'DOUBLON');
            $isError   = str_contains($text, 'ERREUR') || $httpCode >= 400;
            $signal = match (true) {
                $isFraud   => 'FRAUDULENT',
                $isReject  => 'REJECTED',
                $isError   => 'UPSTREAM_ERROR',
                $isDoublon => 'DUPLICATE',
                default    => 'OK',
            };
        }

        $status = match ($signal) {
            'OK', 'DUPLICATE'        => 200,
            'FRAUDULENT', 'REJECTED' => 422,
            'UPSTREAM_ERROR'         => 502,
            default                  => 502,
        };
        return [
            'ok'     => ($signal === 'OK' || $signal === 'DUPLICATE'),
            'status' => $status,
            'body'   => $text,
            'signal' => $signal,
        ];
    }
}
