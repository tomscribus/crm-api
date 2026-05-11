<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Caps registry — ensures the catalog is consistent, no duplicates, and that
 * the new capabilities (leads, sales, reporting, integrations) are listed.
 */
final class CapabilitiesTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../domain/Capabilities.php';
    }

    public function testAllCapsIncludeReportingAndLeads(): void
    {
        $all = Caps::all();
        $this->assertContains(Caps::LEADS_LIST,    $all);
        $this->assertContains(Caps::LEADS_INJECT,  $all);
        $this->assertContains(Caps::SALES_READ,    $all);
        $this->assertContains(Caps::SALES_READ_ALL, $all);
        $this->assertContains(Caps::REPORTING_READ, $all);
        $this->assertContains(Caps::INTEGRATIONS_PENNYLANE, $all);
    }

    public function testNoDuplicateCaps(): void
    {
        $all = Caps::all();
        $this->assertSame(count($all), count(array_unique($all)));
    }

    public function testEveryCapUsesDottedNotation(): void
    {
        foreach (Caps::all() as $cap) {
            $this->assertMatchesRegularExpression(
                '#^[a-z]+(\.[a-z_]+)+$#',
                $cap,
                "Capability `{$cap}` does not follow dotted notation"
            );
        }
    }
}
