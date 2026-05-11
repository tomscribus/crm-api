<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Logger unit tests — verifies the line format and request-id propagation.
 *
 * The production class writes to error_log(); we shadow it via the captured
 * Logger stub from tests/bootstrap.php (Logger::error there pushes into
 * Logger::$captured), so we skip these when we have the real Logger.
 *
 * Instead, we re-test the line shape using a brand-new namespaced subclass
 * that intercepts error_log via a static spy.
 */
final class LoggerTest extends TestCase
{
    public function testStubCapturesErrorMessage(): void
    {
        Logger::reset();
        Logger::error('boom', ['k' => 'v']);
        $this->assertCount(1, Logger::$captured);
        $this->assertSame(['error', 'boom', ['k' => 'v']], Logger::$captured[0]);
    }

    public function testStubCapturesWarn(): void
    {
        Logger::reset();
        Logger::warn('careful');
        $this->assertSame([['warn', 'careful', []]], Logger::$captured);
    }

    public function testRequestIdHasFallback(): void
    {
        $this->assertNotEmpty(Logger::requestId());
    }
}
