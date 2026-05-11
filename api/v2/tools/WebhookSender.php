<?php
/**
 * WebhookSender - blocking HTTP POST with HMAC signature.
 *
 * Output is small (status + truncated response body) — never fork the request,
 * never throw. Errors are surfaced as `ok=false` with a `code` of 0 when the
 * connection itself failed.
 */

final class WebhookSender
{
    /** Hard cap on the response body kept in `last_response_body`. */
    public const RESPONSE_KEEP_BYTES = 2000;

    /**
     * @return array{ok:bool, code:int, body:string, duration_ms:int, signature:string}
     */
    public static function send(string $url, string $secret, string $event, string $body): array
    {
        $ts = time();
        $sigPayload = $ts . '.' . $body;
        $sig = hash_hmac('sha256', $sigPayload, $secret);
        $signatureHeader = 't=' . $ts . ',v1=' . $sig;

        $start = microtime(true);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'Accept: application/json',
                'User-Agent: GroupeVerlaine-Webhooks/1.0',
                'X-GVK-Signature: ' . $signatureHeader,
                'X-GVK-Event: ' . $event,
                'X-GVK-Timestamp: ' . $ts,
            ],
        ]);
        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
        $durationMs = (int) round((microtime(true) - $start) * 1000);

        if ($resp === false) {
            return [
                'ok'          => false,
                'code'        => 0,
                'body'        => substr('connection error: ' . $err, 0, self::RESPONSE_KEEP_BYTES),
                'duration_ms' => $durationMs,
                'signature'   => $signatureHeader,
            ];
        }
        $bodyOut = substr((string) $resp, 0, self::RESPONSE_KEEP_BYTES);

        return [
            'ok'          => $code >= 200 && $code < 300,
            'code'        => $code,
            'body'        => $bodyOut,
            'duration_ms' => $durationMs,
            'signature'   => $signatureHeader,
        ];
    }
}
