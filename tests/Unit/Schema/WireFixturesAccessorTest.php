<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\Schema;

use Ineersa\AcpSdk\Tests\Support\WireFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What tests/Support/WireFixtures.php refuses: no fixture today has a manifest entry that points at a member its
 * file does not have, and one that appeared at a re-pin must stop the tests, not be read as null.
 */
final class WireFixturesAccessorTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    #[DataProvider('readings')]
    public static function readings(): iterable
    {
        yield 'as arrays' => ['as arrays'];

        yield 'as it was written' => ['as it was written'];
    }

    #[DataProvider('readings')]
    public function testAMemberThatIsNotThereIsRefusedAndNotReadAsNull(string $reading): void
    {
        $fixture = ['pointer' => 'nope'] + WireFixtures::fixtures(['docs'])[0];

        try {
            'as arrays' === $reading ? WireFixtures::payload($fixture) : WireFixtures::asWritten($fixture, $fixture['pointer']);
        } catch (\RuntimeException $e) {
            $this->assertSame("{$fixture['path']} has no nope member, although its manifest entry points at it.", $e->getMessage());

            return;
        }

        $this->fail("A member that is not there was read {$reading}.");
    }
}
