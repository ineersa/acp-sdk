<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\JsonRpc;

use Amp\ByteStream\ClosedException;
use Amp\ByteStream\Pipe;
use Amp\ByteStream\WritableBuffer;
use Amp\CancelledException;
use Amp\DeferredCancellation;
use Amp\DeferredFuture;
use Amp\Future;
use Ineersa\AcpSdk\JsonRpc\Connection;
use Ineersa\AcpSdk\JsonRpc\ConnectionClosedException;
use Ineersa\AcpSdk\JsonRpc\OutboundQueue;
use Ineersa\AcpSdk\Tests\Support\Loop;
use Ineersa\AcpSdk\Tests\Support\MemoryTransport;
use Ineersa\AcpSdk\Tests\Support\ObservedStream;
use Ineersa\AcpSdk\Transport\StreamTransport;
use Ineersa\AcpSdk\Transport\Transport;
use PHPUnit\Framework\TestCase;

use function Amp\async;
use function Amp\Future\await;

/**
 * How what a connection sends reaches the transport: in the order it was given, and without holding whoever gave it.
 */
final class OutboundQueueTest extends TestCase
{
    public function testARequestIsReturnedWhileThePeerReadsNothingAndEverythingReachesTheTransportInOrder(): void
    {
        [$returned, $cancelled, $released, $lines] = Loop::run(static function (): array {
            $toConnection = new Pipe(1 << 20);
            $fromConnection = new Pipe(1 << 20);
            $output = new ObservedStream($fromConnection->getSink());
            $connection = new Connection(new StreamTransport($toConnection->getSource(), $output));
            $answers = new StreamTransport($fromConnection->getSource(), new WritableBuffer());

            // The peer reads nothing, and its pipe is full: from the padding on, nothing is written until it reads.
            async($connection->sendNotification(...), 'padding', ['x' => str_repeat('x', 2 << 20)])->ignore();
            $output->written(1)->await();

            /** @var \ArrayObject<string, Future<mixed>> $asked */
            $asked = new \ArrayObject();
            $canceller = new DeferredCancellation();
            async(static function () use ($connection, $asked, $canceller): void {
                $asked['future'] = $connection->sendRequest('ask', [], $canceller->getCancellation());
            })->ignore();
            // The fiber started before the tick has run: sendRequest() returned, though its line was not written.
            Loop::tick();
            $returned = isset($asked['future']);

            async($connection->sendNotification(...), 'tell')->ignore();
            $released = new DeferredFuture();
            async(static function () use ($canceller, $released): void {
                $canceller->cancel();
                // Reached without the output being taken: cancelling a request never waits for a write.
                $released->complete(null);
            })->ignore();
            Loop::tick();
            $cancelled = false;
            $future = $asked['future'] ?? null;
            if (null !== $future) {
                try {
                    $future->await();
                } catch (CancelledException) {
                    $cancelled = true;
                }
            }
            $releasedByNow = $released->getFuture()->isComplete();

            $answers->receive();
            $lines = [];
            for ($i = 0; $i < 3; ++$i) {
                $lines[] = $answers->receive();
            }
            $connection->close();

            return [$returned, $cancelled, $releasedByNow, $lines];
        });

        $this->assertTrue($returned, 'sendRequest() returns its future while the output is not taken.');
        $this->assertTrue($cancelled, 'The request fails as soon as it is cancelled, though its line is not written.');
        $this->assertTrue($released, 'Whoever cancels a request is not held by the output.');
        $this->assertSame([
            '{"jsonrpc":"2.0","id":1,"method":"ask","params":{}}',
            '{"jsonrpc":"2.0","method":"tell","params":{}}',
            '{"jsonrpc":"2.0","method":"$/cancel_request","params":{"requestId":1}}',
        ], $lines, 'What was given first reaches the transport first, a request cancelled before it was written included.');
    }

    public function testWhatIsGivenRightAfterARequestIsWrittenAfterIt(): void
    {
        // A request is only queued, its caller waiting for the answer and not for the write. What is given right after
        // it must still be written after it, as if the request had been written on the spot.
        $transport = new MemoryTransport();
        Loop::run(static function () use ($transport): void {
            $connection = new Connection($transport);
            $connection->sendRequest('ask')->ignore();
            $connection->sendNotification('tell');
            $connection->sendRequest('ask again')->ignore();
            $connection->sendNotification('over');
            $connection->close();
        });

        $this->assertSame([
            '{"jsonrpc":"2.0","id":1,"method":"ask","params":{}}',
            '{"jsonrpc":"2.0","method":"tell","params":{}}',
            '{"jsonrpc":"2.0","id":2,"method":"ask again","params":{}}',
            '{"jsonrpc":"2.0","method":"over","params":{}}',
        ], $transport->sent, 'Nothing given later overtakes what was given first because that was not written yet.');
    }

    public function testAFailedWriteClosesTheConnectionAndFailsEverythingStillToBeWrittenWithOneException(): void
    {
        [$written, $outcome] = Loop::run(static function (): array {
            $written = new \ArrayObject();
            $transport = new class($written) implements Transport {
                /**
                 * @param \ArrayObject<int, string> $written
                 */
                public function __construct(
                    private readonly \ArrayObject $written,
                ) {
                }

                public function receive(): ?string
                {
                    return null;
                }

                public function send(string $message): void
                {
                    // The pipe breaks under the second write.
                    if (1 === \count($this->written->getArrayCopy())) {
                        throw new \RuntimeException('The pipe is broken.');
                    }

                    $this->written[] = $message;
                }

                public function close(): void
                {
                }
            };
            $connection = new Connection($transport);
            $kept = static fn (\Throwable $exception): \Throwable => $exception;
            // Given in this order, so that the second write is the one that fails.
            $outcome = await([
                async($connection->sendNotification(...), 'first'),
                async($connection->sendNotification(...), 'second')->catch($kept),
                async($connection->sendNotification(...), 'third')->catch($kept),
                async(static fn (): mixed => $connection->sendRequest('ask')->await())->catch($kept),
            ]);

            return [$written->getArrayCopy(), $outcome];
        });

        $this->assertSame(['{"jsonrpc":"2.0","method":"first","params":{}}'], $written, 'What was written before the failure was written; nothing was written after it.');
        $this->assertNull($outcome[0]);
        $this->assertInstanceOf(ConnectionClosedException::class, $outcome[1]);
        $this->assertSame($outcome[1], $outcome[2], 'What waited behind the failed write fails with the same exception.');
        $this->assertSame($outcome[1], $outcome[3], 'The request queued behind fails with it too.');
    }

    public function testARequestNotWrittenWhenTheInputEndsIsFailedAndNotWrittenAfterwards(): void
    {
        $transport = new MemoryTransport();
        [$failure, $told] = Loop::run(static function () use ($transport): array {
            $connection = new Connection($transport);
            // Both are given before the input ends, and neither is written by then.
            $told = async($connection->sendNotification(...), 'tell');
            $asked = $connection->sendRequest('ask');
            $connection->run();

            $failure = null;
            try {
                $asked->await();
            } catch (\Throwable $failure) {
                // Kept in $failure.
            }

            return [$failure, $told->isComplete()];
        });

        $this->assertInstanceOf(ConnectionClosedException::class, $failure);
        $this->assertTrue($told, 'What is not a request is still written.');
        $this->assertSame(['{"jsonrpc":"2.0","method":"tell","params":{}}'], $transport->sent);
    }

    /**
     * Once the line of a request under way is abandoned and nothing else is left, written() returns. A line given
     * after that is something left again: written() waits for it, though the transport still holds the abandoned line.
     */
    public function testALineGivenAfterARequestLineWasAbandonedIsWaitedForByWritten(): void
    {
        [$first, $given, $written, $order] = Loop::run(static function (): array {
            $taken = new DeferredFuture();
            $holding = new DeferredFuture();
            /** @var \ArrayObject<int, string> $order */
            $order = new \ArrayObject();
            $queue = new OutboundQueue(
                static function (string $line) use ($taken, $holding, $order): void {
                    // The request line is one the output does not take at once.
                    if ('request' === $line) {
                        $holding->complete(null);
                        $taken->getFuture()->await();
                    }
                    $order[] = $line;
                },
                static fn (\Throwable $exception): \Throwable => $exception,
            );
            /** @var \ArrayObject<string, bool> $returned written() returned: 'first' once, 'second' once */
            $returned = new \ArrayObject(['first' => false, 'second' => false]);
            $told = static function (string $which) use ($returned): \Closure {
                return static function () use ($returned, $which): void {
                    $returned[$which] = true;
                };
            };

            $queue->add('request', 'the request');
            $holding->getFuture()->await();
            async($queue->written(...))->map($told('first'))->ignore();
            Loop::turn();
            $queue->dropRequests(new \RuntimeException('The request failed.'));
            for ($left = 0; !$returned['first'] && 8 > $left; ++$left) {
                Loop::turn();
            }
            $first = $returned['first'];

            // Given while the transport still holds the abandoned line.
            $queue->add('the notification');
            async($queue->written(...))->map($told('second'))->ignore();
            for ($left = 0; 4 > $left; ++$left) {
                Loop::turn();
            }
            $given = $returned['second'];

            $taken->complete(null);
            for ($left = 0; !$returned['second'] && 8 > $left; ++$left) {
                Loop::turn();
            }

            return [$first, $given, $returned['second'], $order->getArrayCopy()];
        });

        $this->assertTrue($first, 'Once the line of a request under way is abandoned and nothing else is left, written() returns.');
        $this->assertFalse($given, 'A line given then is waited for, though the transport still holds the abandoned line.');
        $this->assertTrue($written, 'written() returns once that line is written.');
        $this->assertSame(['request', 'the notification'], $order, 'The abandoned line is written first, what was given after it next.');
    }

    /**
     * What is given while the input has ended goes out before the transport is closed, the line of a request that
     * failed being still with the transport: an answer waits for its own write, so what waits for such a line is
     * run() alone.
     */
    public function testWhatIsGivenAfterTheInputEndsBehindAFailedRequestsLineIsWrittenBeforeTheTransportIsClosed(): void
    {
        [$told, $written, $closedAfter] = Loop::run(static function (): array {
            $taken = new DeferredFuture();
            $holding = new DeferredFuture();
            $released = new DeferredFuture();
            $held = new DeferredFuture();
            $started = new DeferredFuture();
            $finished = new DeferredFuture();
            $given = new \ArrayObject();
            $written = new \ArrayObject();
            $closedAfter = new \ArrayObject();
            $transport = new class($taken, $holding, $released, $held, $given, $written, $closedAfter) implements Transport {
                /**
                 * @param DeferredFuture<null>      $taken
                 * @param DeferredFuture<null>      $holding
                 * @param DeferredFuture<null>      $released
                 * @param DeferredFuture<null>      $held
                 * @param \ArrayObject<int, string> $given
                 * @param \ArrayObject<int, string> $written
                 * @param \ArrayObject<int, int>    $closedAfter
                 */
                public function __construct(
                    private readonly DeferredFuture $taken,
                    private readonly DeferredFuture $holding,
                    private readonly DeferredFuture $released,
                    private readonly DeferredFuture $held,
                    private readonly \ArrayObject $given,
                    private readonly \ArrayObject $written,
                    private readonly \ArrayObject $closedAfter,
                ) {
                }

                private bool $asked = false;

                private bool $closed = false;

                /**
                 * The later check of send() reads it from here: were it to read the property, PHPStan would take it
                 * for what the check at the entry saw, before the write was suspended, and call that check dead.
                 */
                public function isClosed(): bool
                {
                    return $this->closed;
                }

                public function receive(): ?string
                {
                    // One request, then the end of the input.
                    if ($this->asked) {
                        return null;
                    }
                    $this->asked = true;

                    return '{"jsonrpc":"2.0","id":1,"method":"work","params":{}}';
                }

                public function send(string $message): void
                {
                    if ($this->closed) {
                        throw new ClosedException('The connection is closed.');
                    }

                    $this->given[] = $message;
                    if (1 === \count($this->given->getArrayCopy())) {
                        // The first line is one the output does not take at once, and so is the third.
                        $this->holding->complete(null);
                        $this->taken->getFuture()->await();
                    } elseif (3 === \count($this->given->getArrayCopy())) {
                        $this->held->complete(null);
                        $this->released->getFuture()->await();
                    }

                    if ($this->isClosed()) {
                        // Closed while the line was being written: the write fails, as a transport's does.
                        throw new ClosedException('The connection is closed.');
                    }

                    $this->written[] = $message;
                }

                public function close(): void
                {
                    $this->closed = true;
                    $this->closedAfter[] = \count($this->written->getArrayCopy());
                }
            };
            $connection = new Connection($transport);
            $connection->register('work', static function () use ($started, $finished): array {
                $started->complete(null);
                $finished->getFuture()->await();

                return [];
            });
            $connection->sendRequest('ask')->ignore();
            $holding->getFuture()->await();
            $run = async($connection->run(...));
            $started->getFuture()->await();
            for ($left = 0; 4 > $left; ++$left) {
                Loop::turn();
            }

            // The input has ended, the request failed and its line is still with the transport; the handler runs.
            $kept = static fn (\Throwable $exception): string => (new \ReflectionClass($exception))->getShortName();
            $finished->complete(null);
            Loop::tick();

            // The handler is done and its answer waits behind the request's line: what is given now waits behind it.
            $told = async($connection->sendNotification(...), 'tell')->map(static fn (): string => 'written')->catch($kept);
            Loop::tick();
            $taken->complete(null);

            // The answer is written, so the handler's turn is over, and what was given behind it is with the transport
            // still: nothing waits for that write but run(), which has nothing else left to wait for.
            $held->getFuture()->await();
            for ($left = 0; 4 > $left; ++$left) {
                Loop::turn();
            }

            $released->complete(null);
            $run->await();

            return [$told->await(), $written->getArrayCopy(), $closedAfter->getArrayCopy()];
        });

        $this->assertSame('written', $told, 'What was given behind the answer is written.');
        $this->assertSame([
            '{"jsonrpc":"2.0","id":1,"method":"ask","params":{}}',
            '{"jsonrpc":"2.0","id":1,"result":{}}',
            '{"jsonrpc":"2.0","method":"tell","params":{}}',
        ], $written, 'The failed request\'s line, the answer, and what was given behind it, in that order.');
        $this->assertSame([3], $closedAfter, 'The transport is closed once every line was written, and closed once.');
    }

    public function testARequestWhoseParamsCannotBeEncodedIsRefusedAtOnceAndLeavesNothingBehind(): void
    {
        $transport = new MemoryTransport();
        [$refused, $sent] = Loop::run(static function () use ($transport): array {
            $connection = new Connection($transport);
            $refused = null;
            try {
                $connection->sendRequest('ask', ['x' => "\xB1"]);
            } catch (\InvalidArgumentException $refused) {
                // Kept in $refused.
            }

            // The connection goes on: nothing of the refused request is left in it.
            $connection->sendNotification('tell');

            return [$refused, $transport->sent];
        });

        $this->assertInstanceOf(\InvalidArgumentException::class, $refused);
        $this->assertSame(['{"jsonrpc":"2.0","method":"tell","params":{}}'], $sent);
    }
}
