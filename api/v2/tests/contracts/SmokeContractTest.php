<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * End-to-end smoke contract tests.
 *
 * Skipped unless API_BASE (and ideally API_TOKEN) are set in the environment:
 *
 *   API_BASE=https://api.groupeverlaine.com  \
 *   API_TOKEN=gvk_xxx                        \
 *     ./tests/vendor/bin/phpunit --testsuite contracts
 */
final class SmokeContractTest extends TestCase
{
    private string $base = '';

    protected function setUp(): void
    {
        $base = (string) (getenv('API_BASE') ?: '');
        if ($base === '') {
            $this->markTestSkipped('API_BASE not set; skipping contract tests.');
        }
        $this->base = rtrim($base, '/');
    }

    public function testHealthOk(): void
    {
        [$status, $headers, $body] = $this->get('/health');
        $this->assertSame(200, $status);
        $this->assertArrayHasKey('content-type', $headers);
        $this->assertStringContainsString('application/json', $headers['content-type']);
        $this->assertSame(true, $body['ok'] ?? null);
        $this->assertSame('api', $body['service'] ?? null);
    }

    public function testRequestIdHeaderEmittedOnHealth(): void
    {
        [$status, $headers] = $this->get('/health');
        $this->assertSame(200, $status);
        $this->assertArrayHasKey('x-request-id', $headers, 'X-Request-Id should be emitted on every response');
        $this->assertMatchesRegularExpression('#^[a-f0-9]{12}$#', $headers['x-request-id']);
    }

    public function testUnauthenticatedMeReturns401WithEnglishMessage(): void
    {
        [$status, $headers, $body] = $this->get('/me');
        $this->assertSame(401, $status);
        $this->assertSame('LOGIN_REQUIRED', $body['code'] ?? null);
        $this->assertIsString($body['message'] ?? null);
        $this->assertStringContainsString('Authentication required', $body['message'] ?? '');
        $this->assertArrayHasKey('x-request-id', $headers);
    }

    public function testUnknownRouteReturns404(): void
    {
        [$status, , $body] = $this->get('/this-route-does-not-exist');
        $this->assertSame(404, $status);
        $this->assertSame('NOT_FOUND', $body['code'] ?? null);
    }

    public function testDocsHtmlIsServed(): void
    {
        [$status, $headers, $raw] = $this->raw('/docs');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('text/html', $headers['content-type'] ?? '');
        $this->assertStringContainsString('<title>Groupe Verlaine API', $raw);
    }

    public function testOpenApiJsonIsServed(): void
    {
        [$status, $headers, $body] = $this->get('/openapi.json');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('application/json', $headers['content-type'] ?? '');
        $this->assertSame('Groupe Verlaine API', $body['info']['title'] ?? null);
        $this->assertNotEmpty($body['paths'] ?? []);
    }

    /**
     * @return array{0:int, 1:array<string,string>, 2:array<mixed>}
     */
    private function get(string $path): array
    {
        [$status, $headers, $raw] = $this->raw($path);
        $decoded = json_decode($raw, true);
        return [$status, $headers, is_array($decoded) ? $decoded : []];
    }

    /**
     * @return array{0:int, 1:array<string,string>, 2:string}
     */
    private function raw(string $path): array
    {
        $url = $this->base . '/api/v2/index.php?_path=' . rawurlencode($path);
        $ch  = curl_init($url);
        $headers = [];
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_HTTPHEADER     => array_filter([
                'Accept: application/json',
                getenv('API_TOKEN') ? 'Authorization: Bearer ' . getenv('API_TOKEN') : null,
            ]),
            CURLOPT_HEADERFUNCTION => function ($_ch, $line) use (&$headers) {
                $line = trim($line);
                if ($line !== '' && str_contains($line, ':')) {
                    [$k, $v] = explode(':', $line, 2);
                    $headers[strtolower(trim($k))] = trim($v);
                }
                return strlen($line) + 2;
            },
        ]);
        $body = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return [$status, $headers, $body];
    }
}
