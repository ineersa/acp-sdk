<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\Transport;

use Amp\ByteStream\ClosedException;
use Amp\ByteStream\ReadableResourceStream;
use Amp\DeferredFuture;
use Amp\Future;
use Ineersa\AcpSdk\Tests\Support\Loop;
use Ineersa\AcpSdk\Transport\StandardOutput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;

use function Amp\async;

/**
 * StandardOutput over a socket that takes a fifth of a mebibyte, standing in for an output nobody reads.
 */
final class StandardOutputTest extends TestCase
{
    protected function setUp(): void
    {
        if ('Windows' === \PHP_OS_FAMILY) {
            $this->markTestSkipped('The sockets are paired the UNIX way.');
        }
    }

    public function testWhatTheOutputHasNoRoomForIsWrittenOnceItTakesIt(): void
    {
        [$waiting, $written, $taken] = Loop::run(static function (): array {
            [$reader, $writer] = self::pair();
            $output = new StandardOutput($writer);
            $source = new ReadableResourceStream($reader);

            $taken = new DeferredFuture();
            async(static function () use ($source, $taken): void {
                $received = '';
                while (!str_ends_with($received, "end\n")) {
                    $chunk = $source->read();
                    if (null === $chunk) {
                        throw new \RuntimeException('The output ended before everything was taken.');
                    }
                    $received .= $chunk;
                }
                $taken->complete(\strlen($received));
            })->ignore();

            /** @var \ArrayObject<string, bool> $done */
            $done = new \ArrayObject(['done' => false]);
            $message = str_repeat('y', 1 << 20)."end\n";
            $writing = async(static function () use ($output, $message, $done): void {
                $output->write($message);
                $done['done'] = true;
            })->ignore();
            Loop::tick();
            $waiting = !$done['done'];

            $takenBytes = $taken->getFuture()->await();
            $writing->await();
            $source->close();
            fclose($writer);

            return [$waiting, $done['done'], $takenBytes];
        });

        $this->assertTrue($waiting, 'The write waited: the output had no room for the whole message.');
        $this->assertTrue($written);
        $this->assertSame((1 << 20) + 4, $taken);
    }

    public function testClosingReleasesAWriteWaitingForTheOutputWithoutClosingTheDescriptor(): void
    {
        [$exception, $open, $told] = Loop::run(static function (): array {
            [$reader, $writer] = self::pair();
            $output = new StandardOutput($writer);

            $told = new DeferredFuture();
            $output->onClose(static function () use ($told): void {
                $told->complete(null);
            });
            /** @var \ArrayObject<string, ClosedException|null> $outcome */
            $outcome = new \ArrayObject(['exception' => null]);
            $writing = async(static function () use ($output, $outcome): void {
                try {
                    $output->write(str_repeat('y', 1 << 20));
                } catch (ClosedException $exception) {
                    $outcome['exception'] = $exception;
                }
            })->ignore();
            Loop::tick();

            $output->close();
            $writing->await();
            $exception = $outcome['exception'];
            $open = \is_resource($writer);
            fclose($reader);
            fclose($writer);

            return [$exception, $open, $told->getFuture()->await()];
        });

        $this->assertInstanceOf(ClosedException::class, $exception);
        $this->assertSame('The stream was closed while a write waited for the output.', $exception->getMessage());
        $this->assertTrue($open, 'The descriptor belongs to the process: it is not closed.');
        $this->assertNull($told, 'What asked to be told of the closing was.');
    }

    public function testAnOutputThatIsGoneRefusesWhatIsWrittenToIt(): void
    {
        [$exception, $closed, $open] = Loop::run(static function (): array {
            [$reader, $writer] = self::pair();
            $output = new StandardOutput($writer);
            fclose($reader);

            $exception = null;
            try {
                $output->write('x');
            } catch (ClosedException $caught) {
                $exception = $caught;
            }
            $closed = $output->isClosed();
            $open = \is_resource($writer);
            fclose($writer);

            return [$exception, $closed, $open];
        });

        $this->assertInstanceOf(ClosedException::class, $exception);
        $this->assertSame('The output cannot be written to anymore.', $exception->getMessage());
        $this->assertTrue($closed);
        $this->assertTrue($open);
    }

    public function testAStreamClosedElsewhereRefusesWhatIsWrittenToItInsteadOfWaitingForEver(): void
    {
        [$exception, $closed] = Loop::run(static function (): array {
            [$reader, $writer] = self::pair();
            $output = new StandardOutput($writer);
            // Both ends are closed underneath the stream, which is told nothing of it.
            fclose($reader);
            fclose($writer);

            $exception = null;
            try {
                $output->write('x');
            } catch (ClosedException $caught) {
                $exception = $caught;
            }

            return [$exception, $output->isClosed()];
        });

        $this->assertInstanceOf(ClosedException::class, $exception, 'A write to a stream closed elsewhere fails instead of waiting for ever.');
        $this->assertSame('The output cannot be written to anymore.', $exception->getMessage());
        $this->assertTrue($closed);
    }

    public function testEndingWaitsForWhatIsWrittenAndClosesTheStreamButNotTheDescriptor(): void
    {
        [$writable, $waiting, $ended, $closed, $open, $told] = Loop::run(static function (): array {
            [$reader, $writer] = self::pair();
            $output = new StandardOutput($writer);
            $writable = $output->isWritable();
            $writing = async($output->write(...), str_repeat('y', 1 << 20))->ignore();
            // Started first, the write waits for the output by now.
            Loop::tick();

            $told = new DeferredFuture();
            $output->onClose(static function () use ($told): void {
                $told->complete(null);
            });
            /** @var \ArrayObject<string, bool> $over */
            $over = new \ArrayObject(['ended' => false]);
            $ending = async(static function () use ($output, $over): void {
                $output->end();
                $over['ended'] = true;
            })->ignore();
            Loop::tick();
            $waiting = !$over['ended'];

            $source = new ReadableResourceStream($reader);
            async(static function () use ($source): void {
                $taken = 0;
                while ((1 << 20) > $taken) {
                    $chunk = $source->read();
                    if (null === $chunk) {
                        throw new \RuntimeException('The output ended before everything was taken.');
                    }
                    $taken += \strlen($chunk);
                }
            })->ignore();
            $ending->await();
            $writing->await();
            $result = [$over['ended'], $output->isClosed(), \is_resource($writer), $told->getFuture()->await()];
            $source->close();
            fclose($reader);
            fclose($writer);

            return [$writable, $waiting, ...$result];
        });

        $this->assertTrue($writable, 'The stream is writable until it is ended.');
        $this->assertTrue($waiting, 'Ending waited for the write that waited for the output.');
        $this->assertTrue($ended, 'Ending is over once that write is.');
        $this->assertTrue($closed, 'The stream is closed once ended.');
        $this->assertTrue($open, 'The descriptor belongs to the process: it is not closed.');
        $this->assertNull($told, 'What asked to be told of the closing was.');
    }

    public function testWhatIsGivenWhileTheStreamEndsIsWrittenBeforeItIsClosed(): void
    {
        [$taken, $waiting, $ended, $closed] = Loop::run(static function (): array {
            [$reader, $writer] = self::pair();
            $output = new StandardOutput($writer);
            $writing = async($output->write(...), str_repeat('y', 1 << 20))->ignore();
            // Started first, the write waits for the output by now.
            Loop::tick();
            /** @var \ArrayObject<string, bool> $over */
            $over = new \ArrayObject(['ended' => false]);
            $ending = async(static function () use ($output, $over): void {
                $output->end();
                $over['ended'] = true;
            })->ignore();
            Loop::tick();
            // Given while the stream ends, which waits for what was given before: too much for the output to take at
            // once, so it is still waiting once what was given before is written.
            $tail = async($output->write(...), str_repeat('t', 1 << 20));
            Loop::tick();
            $waiting = !$over['ended'];

            /** @var DeferredFuture<int> $received */
            $received = new DeferredFuture();
            async(static function () use ($reader, $received): void {
                $source = new ReadableResourceStream($reader);
                $taken = 0;
                while ((2 << 20) > $taken) {
                    $chunk = $source->read();
                    if (null === $chunk) {
                        throw new \RuntimeException('The output ended before everything was taken.');
                    }
                    $taken += \strlen($chunk);
                }
                $received->complete($taken);
            })->ignore();
            $tail->await();
            $ending->await();
            $writing->await();
            $result = [$received->getFuture()->await(), $waiting, $over['ended'], $output->isClosed()];
            fclose($reader);
            fclose($writer);

            return $result;
        });

        $this->assertTrue($waiting, 'The stream ends only once what was given is written.');
        $this->assertSame(2 << 20, $taken, 'What was given while the stream ended was written before it was closed.');
        $this->assertTrue($ended);
        $this->assertTrue($closed);
    }

    /**
     * Finding 3 of the external review of PR #6: what was still to be written was copied at each piece the output
     * took, a write of n bytes costing n²/CHUNK bytes of copying.
     */
    public function testWhatIsStillToBeWrittenIsNotCopiedAsTheOutputTakesIt(): void
    {
        // What writing costs beyond the bytes themselves, for a small write and for a large one.
        $small = self::costOfWriting(2 << 20);
        $large = self::costOfWriting(8 << 20);

        $this->assertLessThan(1 << 20, $large, 'What is still to be written is held once: writing it costs no second copy of it.');
        $this->assertLessThan(1 << 20, $large - $small, 'What writing costs does not grow with what is written: a piece the output takes costs the piece, not what is left.');
    }

    /**
     * The bytes the peak memory grew by while the given number of bytes was written to an output read as fast as it
     * is written, from once the bytes exist.
     */
    private static function costOfWriting(int $bytes): int
    {
        return Loop::run(static function () use ($bytes): int {
            [$reader, $writer] = self::pair();
            stream_set_blocking($reader, false);
            // A reader that takes everything as it comes, in small pieces, and keeps nothing: only what the writing
            // itself holds counts.
            $draining = EventLoop::onReadable($reader, static function () use ($reader): void {
                while ('' !== (string) @fread($reader, 8192)) {
                }
            });
            $output = new StandardOutput($writer);
            $given = str_repeat('x', $bytes);
            memory_reset_peak_usage();
            $before = memory_get_peak_usage();
            $output->write($given);
            $grown = memory_get_peak_usage() - $before;
            EventLoop::cancel($draining);
            fclose($reader);
            fclose($writer);

            return $grown;
        });
    }

    /**
     * The cells that cannot occur through the stream, with why: it never closes the descriptor, so only the process
     * closing it underneath the loop gets there, and what is parked then is beyond the stream. On StreamSelectDriver
     * the loop throws a TypeError from stream_select() at its next tick, on UvDriver the descriptor is never
     * reported again, and no callback of the stream runs before either.
     */
    private const BEYOND_THE_STREAM = [
        'a write under way, the descriptor closed elsewhere' => 'Only the process closing the descriptor underneath the loop gets there, and that breaks the loop itself before the stream is told.',
        'a write queued behind one under way, the descriptor closed elsewhere' => 'Only the process closing the descriptor underneath the loop gets there, and that breaks the loop itself before the stream is told.',
    ];

    /**
     * Every cell that can occur: a write under way or queued behind one, against what ends it.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function endings(): iterable
    {
        foreach (['a write under way', 'a write queued behind one under way'] as $state) {
            foreach (['end()', 'close()', 'a failed write'] as $event) {
                yield "$state, $event" => [$state, $event];
            }
        }
    }

    public function testEveryCellIsPlayedOrListedWithWhy(): void
    {
        $played = [];
        foreach (self::endings() as $name => $_) {
            $played[$name] = true;
        }

        $cells = [];
        foreach (['a write under way', 'a write queued behind one under way'] as $state) {
            foreach (['end()', 'close()', 'a failed write', 'the descriptor closed elsewhere'] as $event) {
                $cells["$state, $event"] = true;
            }
        }

        $this->assertSame([], array_diff_key($cells, $played + self::BEYOND_THE_STREAM), 'Every cell is played or listed.');
        $this->assertSame([], array_intersect_key($played, self::BEYOND_THE_STREAM), 'No cell is both played and listed.');
        foreach (self::BEYOND_THE_STREAM as $cell => $why) {
            $this->assertNotSame('', $why, "$cell: why it cannot occur.");
        }
    }

    #[DataProvider('endings')]
    public function testEveryWriteEndsOnceTheStreamIsEndedOrLost(string $state, string $event): void
    {
        [$underWay, $queued, $ending, $closed, $told, $watching, $afterwards] = Loop::run(static function () use ($state, $event): array {
            [$reader, $writer] = self::pair();
            stream_set_blocking($reader, false);
            $output = new StandardOutput($writer);
            /** @var \ArrayObject<string, int> $told */
            $told = new \ArrayObject(['times' => 0]);
            $output->onClose(static function () use ($told): void {
                ++$told['times'];
            });
            /** @var \ArrayObject<string, string> $ended */
            $ended = new \ArrayObject();
            $watch = static function (string $name, Future $future) use ($ended): void {
                $future
                    ->map(static fn (mixed $value): string => 'written')
                    ->catch(static fn (\Throwable $exception): string => $exception->getMessage())
                    ->map(static function (string $how) use ($ended, $name): void {
                        $ended[$name] = $how;
                    })
                    ->ignore();
            };
            $watch('under way', async($output->write(...), str_repeat('y', 1 << 20)));
            Loop::turn();
            $queued = 'a write queued behind one under way' === $state;
            if ($queued) {
                $watch('queued', async($output->write(...), str_repeat('z', 1 << 20)));
                Loop::turn();
            }

            $received = 0;
            $draining = EventLoop::onReadable($reader, static function () use ($reader, &$received): void {
                while ('' !== ($chunk = (string) @fread($reader, 1 << 20))) {
                    $received += \strlen($chunk);
                }
            });
            if ('end()' === $event) {
                $watch('ending', async($output->end(...)));
            } elseif ('close()' === $event) {
                $output->close();
            } else {
                // The reader is gone: the next piece written fails.
                EventLoop::cancel($draining);
                fclose($reader);
            }
            for ($left = 0; 'end()' === $event && 512 > $left && (!isset($ended['under way'], $ended['ending']) || ($queued && !isset($ended['queued']))); ++$left) {
                Loop::turn();
            }
            for ($left = 0; 4 > $left; ++$left) {
                Loop::turn();
            }
            // The reader takes the rest: what it gets now was written after the stream closed.
            EventLoop::cancel($draining);
            $atClose = $received;
            while (\is_resource($reader) && '' !== ($chunk = (string) @fread($reader, 1 << 20))) {
                $received += \strlen($chunk);
            }
            $seen = [$ended['under way'] ?? 'pending', $ended['queued'] ?? null, $ended['ending'] ?? null, $output->isClosed(), $told['times'], \count(Loop::watchedBy($output)), $received - $atClose];

            // What the cell left waiting is released here, so that it fails on what it left instead of hanging.
            $output->close();
            for ($left = 0; 2 > $left; ++$left) {
                Loop::turn();
            }
            if (\is_resource($reader)) {
                fclose($reader);
            }
            if (\is_resource($writer)) {
                fclose($writer);
            }

            return $seen;
        });

        // Kept apart from what was seen: an expectation written over an observation compares it with itself.
        $released = 'The stream was closed while a write waited for the output.';
        $gone = 'The output cannot be written to anymore.';
        [$expectedWrites, $expectedEnding] = match ($event) {
            'end()' => [['written', 'written'], 'written'],
            'close()' => [[$released, $released], null],
            default => [[$gone, $gone], null], // A failed write.
        };
        $expectedQueued = 'a write queued behind one under way' === $state ? $expectedWrites[1] : null;

        $this->assertSame([$expectedWrites[0], $expectedQueued, $expectedEnding], [$underWay, $queued, $ending], "$state, $event: how each write ended.");
        $this->assertTrue($closed, "$state, $event: the stream is closed.");
        $this->assertSame(1, $told, "$state, $event: what asked to be told of the closing was told, once.");
        $this->assertSame(0, $watching, "$state, $event: the stream watches nothing anymore.");
        $this->assertSame(0, $afterwards, "$state, $event: nothing is written after the stream closed.");
    }

    /**
     * A pair of connected sockets: what is written to the second can be read from the first.
     *
     * @return array{resource, resource}
     */
    private static function pair(): array
    {
        $pair = stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, 0);
        if (false === $pair) {
            throw new \RuntimeException('Two sockets could not be paired.');
        }

        [$reader, $writer] = $pair;

        return [$reader, $writer];
    }
}
