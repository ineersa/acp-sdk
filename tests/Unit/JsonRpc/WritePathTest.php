<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\JsonRpc;

use Ineersa\AcpSdk\Tests\Support\WritePath as Path;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The write path over the product of the state of a line, its kind, and what happens to it.
 */
final class WritePathTest extends TestCase
{
    protected function setUp(): void
    {
        if ('Windows' === \PHP_OS_FAMILY) {
            $this->markTestSkipped('The sockets are paired the UNIX way.');
        }
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function cells(): iterable
    {
        $impossible = Path::impossible();
        foreach (Path::STATES as $state) {
            foreach (Path::KINDS as $kind) {
                foreach (Path::EVENTS as $event) {
                    // The cells that cannot occur are listed, with why, by testEveryCellIsPlayedOrListedWithItsReason.
                    if (!isset($impossible[Path::name($state, $kind, $event)])) {
                        yield Path::name($state, $kind, $event) => [$state, $kind, $event];
                    }
                }
            }
        }
    }

    /**
     * The cells in which what was still to be written when the input ended waits for the peer to read.
     *
     * @return iterable<string, array{string, string, string}>
     */
    public static function cellsThePeerReadsAfterTheEndOfTheInput(): iterable
    {
        /** @var array{string, string, string} $cell */
        foreach (self::cells() as $name => $cell) {
            [$state, $kind, $event] = $cell;
            [$waiting] = Path::expected($state, $kind, $event);
            if (Path::EOF === $event && Path::PENDING === $waiting) {
                yield $name => $cell;
            }
        }
    }

    #[DataProvider('cells')]
    public function testALineEndsWellWhateverHappensToIt(string $state, string $kind, string $event): void
    {
        $this->assertCell((new Path($state, $kind, $event))->play(), $state, $kind, $event);
    }

    /**
     * Finding 1 of the external review: the end of the input left run() waiting for a request that failed already.
     */
    public function testARequestStillWrittenWhenTheInputEndsIsNotWaitedFor(): void
    {
        foreach ([Path::BEING_WRITTEN, Path::QUEUED] as $state) {
            $this->assertCell((new Path($state, Path::REQUEST, Path::EOF))->play(), $state, Path::REQUEST, Path::EOF);
        }
    }

    /**
     * Finding 2 of the external review: a write under way held the connection, which dropping it did not destroy.
     */
    public function testAConnectionDroppedWhileAWriteWaitsForThePeerIsDestroyedAndReleasesIt(): void
    {
        foreach ([Path::BEING_WRITTEN, Path::QUEUED] as $state) {
            $this->assertCell((new Path($state, Path::REQUEST, Path::DROP))->play(), $state, Path::REQUEST, Path::DROP);
        }
    }

    #[DataProvider('cellsThePeerReadsAfterTheEndOfTheInput')]
    public function testWhatWasStillToBeWrittenWhenTheInputEndedGoesOutOnceThePeerReads(string $state, string $kind, string $event): void
    {
        $seen = (new Path($state, $kind, $event, peerReads: true))->play();
        $cell = Path::name($state, $kind, $event);

        $this->assertSame(
            [Path::NOTIFICATION === $kind ? Path::RESOLVED : Path::ANSWERED, Path::RETURNED],
            [$seen['then the caller'], $seen['then run()']],
            "$cell, once the peer reads: what it comes to.",
        );
        $this->assertNothingIsLeft($seen, $cell);
    }

    public function testEveryCellIsPlayedOrListedWithItsReason(): void
    {
        $every = [];
        foreach (Path::STATES as $state) {
            foreach (Path::KINDS as $kind) {
                foreach (Path::EVENTS as $event) {
                    $every[] = Path::name($state, $kind, $event);
                }
            }
        }
        $played = array_keys(iterator_to_array(self::cells(), true));
        $listed = Path::impossible();

        $this->assertSame([], array_values(array_diff($every, [...$played, ...array_keys($listed)])), 'Every cell is played or listed.');
        $this->assertSame([], array_values(array_intersect($played, array_keys($listed))), 'No cell is both played and listed.');
        $this->assertSame([], array_values(array_diff(array_keys($listed), $every)), 'No listed cell is outside the product.');
        foreach ($listed as $cell => $why) {
            $this->assertNotSame('', $why, "$cell: why it cannot occur.");
        }
    }

    /**
     * @param array<string, mixed> $seen what the cell came to
     */
    private function assertCell(array $seen, string $state, string $kind, string $event): void
    {
        $cell = Path::name($state, $kind, $event);
        $expected = Path::expected($state, $kind, $event);
        [, , $then] = $expected;

        $this->assertSame(Path::lineIs($state), $seen['the line is'], "$cell: the line is not in the state the cell is about.");
        $this->assertSame([$expected[0], $expected[1]], [$seen['the caller'], $seen['run()']], "$cell: what it comes to.");
        $this->assertSame(Path::afterwards($expected, $kind), [$seen['then the caller'], $seen['then run()']], "$cell, once $then: what it comes to.");
        if (Path::THEN_PROBE === $then) {
            $this->assertSame(Path::FAILED, $seen['the request given afterwards'], "$cell: a request given afterwards fails, the connection being closed.");
        }

        $this->assertNothingIsLeft($seen, $cell);
    }

    /**
     * @param array<string, mixed> $seen what the cell came to
     */
    private function assertNothingIsLeft(array $seen, string $cell): void
    {
        $this->assertTrue($seen['the transport is closed'], "$cell: the transport is closed.");
        $this->assertFalse($seen['the connection is alive'], "$cell: nothing keeps the connection alive.");
        $this->assertSame(0, $seen['written after the close'], "$cell: nothing is written after the close.");
    }
}
