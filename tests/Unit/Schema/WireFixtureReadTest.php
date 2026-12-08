<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\Schema;

use Ineersa\AcpSdk\Tests\Support\SchemaVerifier;
use Ineersa\AcpSdk\Tests\Support\WireDifferences;
use Ineersa\AcpSdk\Tests\Support\WireFixtures;
use Ineersa\AcpSdk\Tests\Support\WireReading;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every asserted fixture that is an instance of a definition is read as upstream and the schema say it is: what the
 * schema says valid and upstream does not refuse reads, becomes the class it names and comes back as it went in;
 * everything else is refused. The fixtures the SDK reads differently today are listed with their causes in
 * tests/Support/WireDifferences.php, and must show exactly those.
 *
 * @phpstan-import-type Fixture from WireFixtures
 */
final class WireFixtureReadTest extends TestCase
{
    private SchemaVerifier $verifier;

    protected function setUp(): void
    {
        $this->verifier = new SchemaVerifier();
    }

    /**
     * @return iterable<string, array{Fixture}>
     */
    #[DataProvider('asserted')]
    public static function asserted(): iterable
    {
        foreach (WireFixtures::asserted() as $fixture) {
            yield WireFixtures::key($fixture) => [$fixture];
        }
    }

    /** @param Fixture $fixture */
    #[DataProvider('asserted')]
    public function testAValueIsReadAsUpstreamAndTheSchemaSayItIs(array $fixture): void
    {
        $reading = WireReading::typed($fixture, $this->verifier);
        $key = $reading['key'];
        $causes = WireDifferences::typed($key);
        $expected = 'valid' === $fixture['schema'] && \in_array($fixture['upstream'], [null, 'accepts', 'valid'], true);
        $upstream = $fixture['upstream'] ?? 'says nothing';
        $message = $reading['message'] ?? '';

        if ([] === $causes) {
            $this->assertSame($expected, $reading['accepted'], $expected
                ? "{$key} is refused although the schema says valid and upstream does not: {$message}"
                : "{$key} reads although the schema says {$fixture['schema']} and upstream {$upstream}.");
        } else {
            $this->assertTrue($reading['accepted'], "{$key} is listed as read differently, so it must read: {$message}");
        }
        if (!$reading['accepted']) {
            return;
        }

        if ('valid' === $fixture['schema']) {
            $this->assertTrue($reading['validAgain'], "{$key}: what was written back is not an instance of {$fixture['definition']} again.");
        }
        foreach ($causes as $cause) {
            $this->assertTrue(WireDifferences::holds($cause, $reading), "{$key} is listed with a cause it does not show: {$cause}");
        }
        if (!\in_array(WireDifferences::UNKNOWN_OVER_UNTAGGED, $causes, true)) {
            $this->assertSame($reading['named'], $reading['class'], "{$key} does not become the class it names.");
        }
        foreach ($reading['differences'] as $difference) {
            $explained = array_filter($causes, static fn (string $cause): bool => WireDifferences::accountsFor($cause, $difference, $reading));
            $this->assertNotSame([], $explained, "{$key} differs where no cause of its explains it: {$difference}");
        }
        if ([] === $causes) {
            $this->assertSame([], $reading['differences'], "{$key} does not come back as it went in.");
        }
    }

    public function testEveryFixtureListedWithItsDifferencesIsStillAsserted(): void
    {
        $asserted = array_map(static fn (array $fixture): string => WireFixtures::key($fixture), WireFixtures::asserted());

        $this->assertSame([], array_values(array_diff(WireDifferences::typedKeys(), $asserted)), 'a fixture is listed with its differences and is no longer asserted.');
    }
}
