<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Pure unit tests for the validation rules of `Idempotency::readKey()` and
 * `isProtected()`. Use reflection to call the private methods so we don't
 * depend on a live MariaDB.
 */
final class IdempotencyKeyValidationTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../Idempotency.php';
    }

    protected function setUp(): void
    {
        unset($_SERVER['HTTP_IDEMPOTENCY_KEY']);
    }

    /**
     * @dataProvider validKeys
     */
    public function testReadKeyAcceptsValidKey(string $raw): void
    {
        $_SERVER['HTTP_IDEMPOTENCY_KEY'] = $raw;
        $this->assertSame(trim($raw), $this->callPrivate('readKey'));
    }

    public static function validKeys(): array
    {
        return [
            ['9f0c3a2b-imp-2026-05-05'],
            ['simple_key_42'],
            ['ABC.def:123-xyz'],
            [str_repeat('a', 80)],
        ];
    }

    /**
     * @dataProvider invalidKeys
     */
    public function testReadKeyRejectsInvalidKey(string $raw): void
    {
        $_SERVER['HTTP_IDEMPOTENCY_KEY'] = $raw;
        $this->assertNull($this->callPrivate('readKey'));
    }

    public static function invalidKeys(): array
    {
        return [
            'empty'       => [''],
            'too_long'    => [str_repeat('a', 81)],
            'whitespace'  => ['   '],
            'unicode'     => ['café'],
            'space'       => ['hello world'],
            'sql_quote'   => ["a'OR 1=1"],
            'newline'     => ["abc\nxyz"],
        ];
    }

    /**
     * @dataProvider protectedRoutes
     */
    public function testIsProtectedFlagsWhitelistedRoutes(string $path, bool $expected): void
    {
        $this->assertSame($expected, $this->callPrivate('isProtected', $path));
    }

    public static function protectedRoutes(): array
    {
        return [
            ['/leads/inject',                  true],
            ['/projects/import/process',       true],
            ['/projects/bulk/status-com',      true],
            ['/projects/12345',                true],
            ['/projects/12345/status-com',     true],
            ['/me',                            false],
            ['/sales/users',                   false],
            ['/reporting/funnel',              false],
            ['/admin/role-capabilities',       false],
        ];
    }

    private function callPrivate(string $method, ...$args)
    {
        $rc = new ReflectionClass(\Idempotency::class);
        $rm = $rc->getMethod($method);
        $rm->setAccessible(true);
        return $rm->invokeArgs(null, $args);
    }
}
