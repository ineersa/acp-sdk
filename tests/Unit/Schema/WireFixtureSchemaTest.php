<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\Schema;

use Ineersa\AcpSdk\Tests\Support\SchemaVerifier;
use Ineersa\AcpSdk\Tests\Support\WireFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every fixture the manifest names a definition for is, or is not, an instance of it as the manifest records. The
 * verdicts the assertions stand on are thus shown for the files as they are kept.
 *
 * @phpstan-import-type Fixture from WireFixtures
 */
final class WireFixtureSchemaTest extends TestCase
{
    private SchemaVerifier $verifier;

    protected function setUp(): void
    {
        $this->verifier = new SchemaVerifier();
    }

    /**
     * @return iterable<string, array{Fixture}>
     */
    #[DataProvider('withADefinition')]
    public static function withADefinition(): iterable
    {
        foreach (WireFixtures::fixtures() as $fixture) {
            if (null !== $fixture['definition']) {
                yield WireFixtures::key($fixture) => [$fixture];
            }
        }
    }

    /** @param Fixture $fixture */
    #[DataProvider('withADefinition')]
    public function testTheSchemaSaysOfAValueWhatTheManifestRecords(array $fixture): void
    {
        $key = WireFixtures::key($fixture);
        $definition = $fixture['definition'];
        $this->assertNotNull($definition, "{$key} is yielded with a definition.");
        $valid = $this->verifier->isValid($definition, WireFixtures::asWritten($fixture, $fixture['pointer']));

        $this->assertSame('valid' === $fixture['schema'], $valid, "{$key} is recorded as {$fixture['schema']} for {$definition}.");
    }

    public function testAFixtureWithoutADefinitionHasNoVerdict(): void
    {
        $without = 0;
        foreach (WireFixtures::fixtures() as $fixture) {
            if (null === $fixture['definition']) {
                ++$without;
                $this->assertNull($fixture['schema'], $fixture['path']);
            }
        }

        $this->assertGreaterThan(0, $without);
    }
}
