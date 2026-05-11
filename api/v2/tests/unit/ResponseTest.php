<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Contract tests for the Response stub used by the rest of the suite.
 *
 * (The real Response.php uses `exit` + `http_response_code`, untestable in
 * pure PHPUnit. The stub mirrors its public contract; production parity is
 * verified via end-to-end smoke tests in tests/e2e.)
 */
final class ResponseTest extends TestCase
{
    public function testOkSends200WithPayload(): void
    {
        try {
            Response::ok(['data' => [1, 2, 3]]);
            $this->fail('Expected ResponseExitException');
        } catch (ResponseExitException $e) {
            $this->assertSame(200, $e->status);
            $this->assertSame(['data' => [1, 2, 3]], $e->payload);
        }
    }

    public function testCreatedSends201(): void
    {
        try {
            Response::created(['id' => 42]);
            $this->fail();
        } catch (ResponseExitException $e) {
            $this->assertSame(201, $e->status);
            $this->assertSame(['id' => 42], $e->payload);
        }
    }

    public function testErrorBuildsStandardEnvelope(): void
    {
        try {
            Response::error(418, 'I_AM_A_TEAPOT', 'Short and stout', ['hint' => 'tea']);
            $this->fail();
        } catch (ResponseExitException $e) {
            $this->assertSame(418, $e->status);
            $this->assertSame([
                'code'    => 'I_AM_A_TEAPOT',
                'message' => 'Short and stout',
                'hint'    => 'tea',
            ], $e->payload);
        }
    }

    public function testInvalidFieldNamesField(): void
    {
        try {
            Response::invalidField('email', 'Email is invalid');
            $this->fail();
        } catch (ResponseExitException $e) {
            $this->assertSame(400, $e->status);
            $this->assertSame('INVALID_FIELD', $e->payload['code']);
            $this->assertSame('email', $e->payload['field']);
        }
    }

    public function testMissingFieldsListsFields(): void
    {
        try {
            Response::missingFields(['name', 'email']);
            $this->fail();
        } catch (ResponseExitException $e) {
            $this->assertSame(400, $e->status);
            $this->assertSame('MISSING_FIELDS', $e->payload['code']);
            $this->assertSame(['name', 'email'], $e->payload['fields']);
        }
    }

    public function testUnauthorizedDefaultsToLoginRequired(): void
    {
        try {
            Response::unauthorized();
            $this->fail();
        } catch (ResponseExitException $e) {
            $this->assertSame(401, $e->status);
            $this->assertSame('LOGIN_REQUIRED', $e->payload['code']);
        }
    }

    public function testForbiddenDefaultsToInsufficientPermissions(): void
    {
        try {
            Response::forbidden();
            $this->fail();
        } catch (ResponseExitException $e) {
            $this->assertSame(403, $e->status);
            $this->assertSame('FORBIDDEN', $e->payload['code']);
        }
    }

    public function testNotFoundCarriesExtras(): void
    {
        try {
            Response::notFound('Unknown route', ['method' => 'GET', 'path' => '/x']);
            $this->fail();
        } catch (ResponseExitException $e) {
            $this->assertSame(404, $e->status);
            $this->assertSame('NOT_FOUND', $e->payload['code']);
            $this->assertSame('GET', $e->payload['method']);
            $this->assertSame('/x',  $e->payload['path']);
        }
    }

    public function testTooManyRequestsAttachesRetryAfter(): void
    {
        try {
            Response::tooManyRequests('Slow down', 12);
            $this->fail();
        } catch (ResponseExitException $e) {
            $this->assertSame(429, $e->status);
            $this->assertSame('TOO_MANY_REQUESTS', $e->payload['code']);
            $this->assertSame(12, $e->payload['retry_after']);
        }
    }
}
