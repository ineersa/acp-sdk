<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\Agent;

use Ineersa\AcpSdk\Agent\ProtocolVersion;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProtocolVersionTest extends TestCase
{
    public function testTheLatestVersionIsTheStableProtocolVersion1(): void
    {
        $this->assertSame(1, ProtocolVersion::LATEST);
    }

    #[DataProvider('requests')]
    public function testTheClientKeepsItsVersionWhenItIsSupportedAndGetsTheLatestOtherwise(int $requested, int $expected): void
    {
        $this->assertSame($expected, ProtocolVersion::negotiate($requested));
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function requests(): iterable
    {
        yield 'the stable version' => [1, 1];

        yield 'a newer version' => [7, 1];

        yield 'a version that never existed' => [0, 1];

        yield 'a negative number' => [-1, 1];
    }
}
