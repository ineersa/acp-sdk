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
use Ineersa\AcpSdk\Tests\Support\Loop;
use Ineersa\AcpSdk\Transport\StandardOutput;
use PHPUnit\Framework\TestCase;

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
