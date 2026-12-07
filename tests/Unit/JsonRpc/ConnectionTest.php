<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\JsonRpc;

use Amp\ByteStream\Pipe;
use Amp\ByteStream\ReadableBuffer;
use Amp\ByteStream\WritableBuffer;
use Amp\Cancellation;
use Amp\CancelledException;
use Amp\DeferredCancellation;
use Amp\DeferredFuture;
use Ineersa\AcpSdk\JsonRpc\Connection;
use Ineersa\AcpSdk\JsonRpc\ConnectionClosedException;
use Ineersa\AcpSdk\JsonRpc\JsonRpcException;
use Ineersa\AcpSdk\Schema\ErrorCode;
use Ineersa\AcpSdk\Tests\Support\ConnectionPair;
use Ineersa\AcpSdk\Tests\Support\Loop;
use Ineersa\AcpSdk\Tests\Support\MemoryTransport;
use Ineersa\AcpSdk\Tests\Support\Peer;
use Ineersa\AcpSdk\Transport\StreamTransport;
use Ineersa\AcpSdk\Transport\Transport;
use PHPUnit\Framework\TestCase;

use function Amp\async;
use function Amp\delay;
use function Amp\Future\await;

final class ConnectionTest extends TestCase
{
    public function testAnswersAreMatchedToTheirRequestsWhenTheyArriveOutOfOrder(): void
    {
        [$a, $b, $slow, $slowWasPending] = Loop::run(static function (): array {
            [$client, $server] = ConnectionPair::create();
            $gate = new DeferredFuture();
            $server->register('slow', static fn (): array => $gate->getFuture()->await() ?? ['name' => 'slow']);
            $server->register('fast/a', static fn (): array => ['name' => 'a']);
            $server->register('fast/b', static fn (): array => ['name' => 'b']);
            $serverRun = async($server->run(...));
            $clientRun = async($client->run(...));

            $slow = $client->sendRequest('slow');
            $a = $client->sendRequest('fast/a');
            $b = $client->sendRequest('fast/b', ['n' => 2]);
            [$a, $b] = await([$a, $b]);
            $slowWasPending = !$slow->isComplete();

            $gate->complete(null);
            $slow = $slow->await();

            $client->close();
            $clientRun->await();
            $serverRun->await();

            return [$a, $b, $slow, $slowWasPending];
        });

        $this->assertSame(['name' => 'a'], $a);
        $this->assertSame(['name' => 'b'], $b);
        $this->assertSame(['name' => 'slow'], $slow);
        $this->assertTrue($slowWasPending);
    }

    public function testHandlersRunConcurrentlyAndADelayedHandlerDoesNotDelayTheOthers(): void
    {
        [$fast, $bothPending, $slowA, $slowB] = Loop::run(static function (): array {
            [$client, $server] = ConnectionPair::create();
            $started = new DeferredFuture();
            $gate = new DeferredFuture();
            $running = 0;
            $server->register('slow', static function () use ($started, $gate, &$running): array {
                if (2 === ++$running) {
                    $started->complete();
                }
                $gate->getFuture()->await();

                return ['name' => 'slow'];
            });
            $server->register('fast', static fn (): array => ['name' => 'fast']);
            $serverRun = async($server->run(...));
            $clientRun = async($client->run(...));

            $slowA = $client->sendRequest('slow');
            $slowB = $client->sendRequest('slow');
            $started->getFuture()->await();

            $fast = $client->sendRequest('fast')->await();
            $bothPending = !$slowA->isComplete() && !$slowB->isComplete();

            $gate->complete(null);
            [$slowA, $slowB] = await([$slowA, $slowB]);

            $client->close();
            $clientRun->await();
            $serverRun->await();

            return [$fast, $bothPending, $slowA, $slowB];
        });

        $this->assertSame(['name' => 'fast'], $fast);
        $this->assertTrue($bothPending);
        $this->assertSame(['name' => 'slow'], $slowA);
        $this->assertSame(['name' => 'slow'], $slowB);
    }

    public function testEmptyParamsAreSentAsAnEmptyObject(): void
    {
        $lines = Loop::run(static function (): array {
            $peer = new Peer();
            $run = $peer->start();
            $peer->connection->sendRequest('initialize')->ignore();
            $peer->connection->sendRequest('session/new', ['cwd' => '/tmp'])->ignore();
            $peer->connection->sendNotification('session/cancel');
            $lines = [$peer->receiveLine(), $peer->receiveLine(), $peer->receiveLine()];
            $peer->connection->close();
            $run->await();

            return $lines;
        });

        $this->assertSame(
            [
                '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{}}',
                '{"jsonrpc":"2.0","id":2,"method":"session/new","params":{"cwd":"/tmp"}}',
                '{"jsonrpc":"2.0","method":"session/cancel","params":{}}',
            ],
            $lines,
        );
    }

    public function testAnEmptyResultIsAnsweredAsAnEmptyObject(): void
    {
        $answer = Peer::exchange(
            static fn (Connection $connection) => $connection->register('authenticate', static fn (): array => []),
            '{"jsonrpc":"2.0","id":"abc","method":"authenticate","params":{}}'."\n",
            1,
        );

        $this->assertSame('{"jsonrpc":"2.0","id":"abc","result":{}}'."\n", $answer);
    }

    public function testARequestWithoutParamsIsAcceptedAndTheHandlerReceivesAnEmptyArray(): void
    {
        $seen = null;
        $answer = Peer::exchange(
            static function (Connection $connection) use (&$seen): void {
                $connection->register('initialize', static function (array $params) use (&$seen): array {
                    $seen = $params;

                    return ['ok' => true];
                });
            },
            '{"jsonrpc":"2.0","id":7,"method":"initialize"}'."\n",
            1,
        );

        $this->assertSame([], $seen);
        $this->assertSame('{"jsonrpc":"2.0","id":7,"result":{"ok":true}}'."\n", $answer);
    }

    public function testANotificationWithoutParamsReachesItsHandler(): void
    {
        $seen = Loop::run(static function (): array {
            $peer = new Peer();
            $handled = new DeferredFuture();
            $peer->connection->register('session/update', static function (array $params) use ($handled): array {
                $handled->complete($params);

                return ['ignored' => true];
            });
            $run = $peer->start();
            $peer->sendLine('{"jsonrpc":"2.0","method":"session/update"}');
            $seen = $handled->getFuture()->await();
            $peer->connection->close();
            $run->await();

            return [$seen];
        });

        $this->assertSame([[]], $seen);
    }

    public function testAResponseToAnUnknownIdIsIgnored(): void
    {
        $result = Loop::run(static function (): mixed {
            $peer = new Peer();
            $run = $peer->start();
            $future = $peer->connection->sendRequest('session/prompt');
            $peer->receiveLine();
            $peer->sendLine('{"jsonrpc":"2.0","id":42,"result":{"stray":true}}');
            $peer->sendLine('{"jsonrpc":"2.0","id":1,"result":{"ok":true}}');
            $result = $future->await();
            $peer->connection->close();
            $run->await();

            return $result;
        });

        $this->assertSame(['ok' => true], $result);
    }

    public function testClosingFailsEveryPendingRequestWithOneSharedException(): void
    {
        $exceptions = Loop::run(static function (): array {
            [$client] = ConnectionPair::create();
            $futures = [$client->sendRequest('a'), $client->sendRequest('b')];
            $client->close();

            $exceptions = [];
            foreach ($futures as $future) {
                try {
                    $future->await();
                } catch (\Throwable $exception) {
                    $exceptions[] = $exception;
                }
            }
            foreach (['sendRequest' => static fn () => $client->sendRequest('c'), 'sendNotification' => static fn () => $client->sendNotification('n')] as $send) {
                try {
                    $send();
                } catch (\Throwable $exception) {
                    $exceptions[] = $exception;
                }
            }

            return $exceptions;
        });

        $this->assertCount(4, $exceptions);
        foreach ($exceptions as $exception) {
            $this->assertInstanceOf(ConnectionClosedException::class, $exception);
            $this->assertSame($exceptions[0], $exception);
        }
    }

    public function testTheEndOfTheStreamClosesTheConnectionAndFailsThePendingRequests(): void
    {
        $exception = Loop::run(static function (): ?\Throwable {
            $connection = new Connection(new StreamTransport(new ReadableBuffer(), new WritableBuffer()));
            $future = $connection->sendRequest('a');
            $connection->run();

            try {
                $future->await();

                return null;
            } catch (\Throwable $exception) {
                return $exception;
            }
        });

        $this->assertInstanceOf(ConnectionClosedException::class, $exception);
    }

    public function testARequestThatEndsTheStreamIsAnsweredBeforeTheConnectionCloses(): void
    {
        $answer = Loop::run(static function (): ?string {
            $peer = new Peer();
            $peer->connection->register('m', static fn (): array => ['ok' => true]);
            $run = $peer->start();
            $peer->write('{"jsonrpc":"2.0","id":1,"method":"m"}');
            $peer->closeInput();
            $run->await();

            return $peer->receiveLine();
        });

        $this->assertSame('{"jsonrpc":"2.0","id":1,"result":{"ok":true}}', $answer);
    }

    public function testTheEndOfTheStreamCancelsTheRunningHandlersButStillSendsTheirAnswers(): void
    {
        $answer = Loop::run(static function (): ?string {
            $peer = new Peer();
            $started = new DeferredFuture();
            $peer->connection->register('m', static function (array $params, Cancellation $cancellation) use ($started): array {
                $started->complete(null);
                try {
                    delay(10, cancellation: $cancellation);
                } catch (CancelledException) {
                    return ['cancelled' => true];
                }

                return ['cancelled' => false];
            });
            $run = $peer->start();
            $peer->sendLine('{"jsonrpc":"2.0","id":1,"method":"m"}');
            // The input ends once the handler runs, so that it is cancelled while it runs.
            $started->getFuture()->await();
            $peer->closeInput();
            $run->await();

            return $peer->receiveLine();
        });

        $this->assertSame('{"jsonrpc":"2.0","id":1,"result":{"cancelled":true}}', $answer);
    }

    public function testAnUnreadableResponseIsNotAnsweredAndFailsTheRequestItSeemsToAnswer(): void
    {
        $transport = new MemoryTransport(['{"jsonrpc":"2.0","id":1,"result":1,"error":{"code":-32603,"message":"Internal error"}}']);
        $code = Loop::run(static function () use ($transport): ErrorCode|int|null {
            $connection = new Connection($transport);
            $future = $connection->sendRequest('ask');
            // The request is written before the answer to it is read.
            Loop::tick();
            $connection->run();

            try {
                $future->await();

                return null;
            } catch (JsonRpcException $exception) {
                return $exception->error->code;
            }
        });

        $this->assertSame(ErrorCode::InvalidRequest, $code);
        $this->assertCount(1, $transport->sent);
    }

    public function testAFailedWriteClosesTheConnectionFailsTheRequestAndRefusesTheNext(): void
    {
        $transport = new MemoryTransport();
        $transport->failing = true;
        $exceptions = Loop::run(static function () use ($transport): array {
            $connection = new Connection($transport);
            $exceptions = ['first' => null, 'second' => null];
            // The request is returned at once; its write fails afterwards, which closes the connection.
            try {
                $connection->sendRequest('ask')->await();
            } catch (\Throwable $exception) {
                $exceptions['first'] = $exception;
            }
            try {
                $connection->sendRequest('ask');
            } catch (\Throwable $exception) {
                $exceptions['second'] = $exception;
            }

            return $exceptions;
        });

        $this->assertCount(2, $exceptions);
        $this->assertInstanceOf(ConnectionClosedException::class, $exceptions['first']);
        $this->assertInstanceOf(ConnectionClosedException::class, $exceptions['second']);
        $this->assertSame($exceptions['first'], $exceptions['second']);
    }

    public function testTheEndOfTheInputRefusesNewRequestsButStillSendsTheAnswers(): void
    {
        $transport = new MemoryTransport(['{"jsonrpc":"2.0","id":1,"method":"m"}']);
        Loop::run(static function () use ($transport): void {
            $connection = new Connection($transport);
            $connection->register('m', static function (array $params, Cancellation $cancellation) use ($connection): array {
                try {
                    $connection->sendRequest('back')->await();
                } catch (ConnectionClosedException) {
                    return ['refused' => true];
                }

                return [];
            });
            $connection->run();
        });

        $this->assertSame(['{"jsonrpc":"2.0","id":1,"result":{"refused":true}}'], $transport->sent);
    }

    public function testTheEndOfTheInputCancelsTheNotificationHandlersAndWaitsForThem(): void
    {
        $order = Loop::run(static function (): array {
            $connection = new Connection(new MemoryTransport(['{"jsonrpc":"2.0","method":"n"}']));
            $order = [];
            $connection->register('n', static function (array $params, Cancellation $cancellation) use (&$order): array {
                $order[] = 'started';
                try {
                    delay(10, cancellation: $cancellation);
                } catch (CancelledException) {
                    $order[] = 'cancelled';
                }

                return [];
            });
            $connection->run();
            $order[] = 'returned';

            return $order;
        });

        $this->assertSame(['started', 'cancelled', 'returned'], $order);
    }

    public function testACancelNotificationReachesTheHandlerOfARequestWhoseIdIsRepeated(): void
    {
        $transport = new MemoryTransport([
            '{"jsonrpc":"2.0","id":1,"method":"m"}',
            '{"jsonrpc":"2.0","id":1,"method":"m"}',
            '{"jsonrpc":"2.0","method":"$/cancel_request","params":{"requestId":1}}',
        ]);
        Loop::run(static function () use ($transport): void {
            $connection = new Connection($transport);
            $calls = 0;
            $connection->register('m', static function (array $params, Cancellation $cancellation) use (&$calls): array {
                if (1 === ++$calls) {
                    return ['call' => 1]; // Answered before the cancel arrives.
                }

                delay(10, cancellation: $cancellation);

                return ['call' => 2];
            });
            $connection->run();
        });

        $this->assertSame([
            '{"jsonrpc":"2.0","id":1,"result":{"call":1}}',
            '{"jsonrpc":"2.0","id":1,"error":{"code":-32800,"message":"Request cancelled"}}',
        ], $transport->sent);
    }

    public function testCancellingARequestFailsItBeforeTheCancelNotificationIsWritten(): void
    {
        $failedWhenWritten = Loop::run(static function (): ?bool {
            $transport = new MemoryTransport();
            $connection = new Connection($transport);
            $canceller = new DeferredCancellation();
            $future = $connection->sendRequest('ask', [], $canceller->getCancellation());
            $failedWhenWritten = null;
            $transport->onSend = static function (string $message) use ($future, &$failedWhenWritten): void {
                if (str_contains($message, '$/cancel_request')) {
                    $failedWhenWritten = $future->isComplete();
                }
            };
            $canceller->cancel();
            try {
                $future->await();
            } catch (CancelledException) {
                // The request was cancelled, as asked.
            }

            return $failedWhenWritten;
        });

        $this->assertTrue($failedWhenWritten);
    }

    public function testAnAnswerThatWaitsForThePeerDoesNotStopTheReading(): void
    {
        $answer = Loop::run(static function (): ?string {
            $input = new Pipe(64);
            $output = new Pipe(8); // Smaller than the answer to the unknown method, which waits to be read.
            $connection = new Connection(new StreamTransport($input->getSource(), $output->getSink()));
            $notified = new DeferredFuture();
            $connection->register('known', static function () use ($notified): array {
                $notified->complete(null);

                return [];
            });
            $run = async($connection->run(...));
            $input->getSink()->write('{"jsonrpc":"2.0","id":1,"method":"unknown"}'."\n".'{"jsonrpc":"2.0","method":"known"}'."\n");
            // The notification is handled while nothing has read the output, where the answer waits.
            $notified->getFuture()->await();
            $answer = $output->getSource()->read();
            $connection->close();
            $run->await();

            return $answer;
        });

        $this->assertSame('{"jsonrpc":"2.0","id":1,"error":{"code":-32601,"message":"Method not found"}}'."\n", $answer);
    }

    public function testAMessageAReadReturnedAfterTheCloseIsNotDispatched(): void
    {
        $handled = Loop::run(static function (): bool {
            $transport = new class implements Transport {
                public ?Connection $connection = null;

                private bool $read = false;

                public function receive(): ?string
                {
                    if ($this->read) {
                        return null;
                    }
                    $this->read = true;

                    // A read that was resumed with a message while the connection was being closed.
                    $this->connection?->close();

                    return '{"jsonrpc":"2.0","id":1,"method":"known"}';
                }

                public function send(string $message): void
                {
                }

                public function close(): void
                {
                }
            };
            $connection = new Connection($transport);
            $transport->connection = $connection;
            /** @var \ArrayObject<int, string> $handled */
            $handled = new \ArrayObject();
            $connection->register('known', static function () use ($handled): array {
                $handled[] = 'known';

                return ['ok' => true];
            });
            $connection->run();

            return [] !== $handled->getArrayCopy();
        });

        $this->assertFalse($handled);
    }

    public function testAConnectionDroppedWithoutBeingClosedFailsTheRequestsPendingInIt(): void
    {
        $failure = Loop::run(static function (): ?\Throwable {
            $connection = new Connection(new MemoryTransport());
            $request = $connection->sendRequest('m');
            // Whoever drops the connection may hold nothing but the future of the request.
            unset($connection);

            try {
                $request->await();
            } catch (\Throwable $caught) {
                return $caught;
            }

            return null;
        });

        $this->assertInstanceOf(ConnectionClosedException::class, $failure, 'Nothing can answer the request anymore: whoever awaits it is told so instead of waiting for ever.');
    }
}
