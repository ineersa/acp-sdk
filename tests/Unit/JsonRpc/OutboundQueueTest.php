<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\JsonRpc;

use Amp\ByteStream\Pipe;
use Amp\ByteStream\WritableBuffer;
use Amp\CancelledException;
use Amp\DeferredCancellation;
use Amp\DeferredFuture;
use Amp\Future;
use Ineersa\AcpSdk\JsonRpc\Connection;
use Ineersa\AcpSdk\JsonRpc\ConnectionClosedException;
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
