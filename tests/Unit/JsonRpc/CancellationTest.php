<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\JsonRpc;

use Amp\ByteStream\ReadableBuffer;
use Amp\ByteStream\WritableBuffer;
use Amp\Cancellation;
use Amp\CancelledException;
use Amp\DeferredCancellation;
use Amp\DeferredFuture;
use Ineersa\AcpSdk\JsonRpc\Connection;
use Ineersa\AcpSdk\Schema\ErrorCode;
use Ineersa\AcpSdk\Tests\Support\Loop;
use Ineersa\AcpSdk\Tests\Support\Peer;
use Ineersa\AcpSdk\Transport\StreamTransport;
use PHPUnit\Framework\TestCase;

final class CancellationTest extends TestCase
{
    public function testCancellingAnOutgoingRequestSendsACancelNotificationAndFailsTheRequest(): void
    {
        [$request, $cancel, $failure, $secondRequest, $nextResult] = Loop::run(static function (): array {
            $peer = new Peer();
            $run = $peer->start();

            $canceller = new DeferredCancellation();
            $future = $peer->connection->sendRequest('session/prompt', ['sessionId' => 's'], $canceller->getCancellation());
            $request = $peer->receiveLine();
            $canceller->cancel();
            $cancel = $peer->receiveLine();
            try {
                $future->await();
                $failure = null;
            } catch (\Throwable $exception) {
                $failure = $exception;
            }

            // The answer the peer may still send is ignored, and the next request is unaffected.
            $peer->sendLine('{"jsonrpc":"2.0","id":1,"result":{"late":true}}');
            $next = $peer->connection->sendRequest('session/prompt', ['sessionId' => 's']);
            $secondRequest = $peer->receiveLine();
            $peer->sendLine('{"jsonrpc":"2.0","id":2,"result":{"ok":true}}');
            $nextResult = $next->await();

            $peer->connection->close();
            $run->await();

            return [$request, $cancel, $failure, $secondRequest, $nextResult];
        });

        $this->assertSame('{"jsonrpc":"2.0","id":1,"method":"session/prompt","params":{"sessionId":"s"}}', $request);
        $this->assertSame('{"jsonrpc":"2.0","method":"$/cancel_request","params":{"requestId":1}}', $cancel);
        $this->assertInstanceOf(CancelledException::class, $failure);
        $this->assertSame('{"jsonrpc":"2.0","id":2,"method":"session/prompt","params":{"sessionId":"s"}}', $secondRequest);
        $this->assertSame(['ok' => true], $nextResult);
    }

    public function testARequestThatIsAlreadyCancelledIsNotSent(): void
    {
        [$written, $failure] = Loop::run(static function (): array {
            $writable = new WritableBuffer();
            $connection = new Connection(new StreamTransport(new ReadableBuffer(), $writable));
            $canceller = new DeferredCancellation();
            $canceller->cancel();

            try {
                $connection->sendRequest('session/prompt', [], $canceller->getCancellation())->await();
                $failure = null;
            } catch (\Throwable $exception) {
                $failure = $exception;
            }
            $connection->close();

            return [$writable->buffer(), $failure];
        });

        $this->assertSame('', $written);
        $this->assertInstanceOf(CancelledException::class, $failure);
    }

    public function testAnIncomingCancelNotificationCancelsTheHandler(): void
    {
        [$answer, $observed] = Loop::run(static function (): array {
            $peer = new Peer();
            $gate = new DeferredFuture();
            $observed = false;
            $peer->connection->register('session/prompt', static function (array $params, Cancellation $cancellation) use ($gate, &$observed): array {
                try {
                    return $gate->getFuture()->await($cancellation);
                } catch (CancelledException) {
                    $observed = true;

                    throw new \RuntimeException('The handler stopped because it was cancelled');
                }
            });
            $run = $peer->start();
            $peer->sendLine('{"jsonrpc":"2.0","id":5,"method":"session/prompt"}');
            // A cancel for an unknown request is ignored.
            $peer->sendLine('{"jsonrpc":"2.0","method":"$/cancel_request","params":{"requestId":99}}');
            $peer->sendLine('{"jsonrpc":"2.0","method":"$/cancel_request","params":{"requestId":5}}');
            $answer = $peer->receiveLine();
            $peer->connection->close();
            $run->await();

            return [$answer, $observed];
        });

        $this->assertTrue($observed);
        $this->assertSame('{"jsonrpc":"2.0","id":5,"error":{"code":-32800,"message":"Request cancelled"}}', $answer);
    }

    public function testAHandlerThatThrowsTheCancellationExceptionIsAnsweredWithRequestCancelled(): void
    {
        $answer = Peer::exchange(
            static fn (Connection $connection) => $connection->register(
                'session/prompt',
                static fn (array $params, Cancellation $cancellation): array => throw new CancelledException(),
            ),
            '{"jsonrpc":"2.0","id":5,"method":"session/prompt"}'."\n",
            1,
        );

        $this->assertSame('{"jsonrpc":"2.0","id":5,"error":{"code":'.ErrorCode::RequestCancelled->value.',"message":"Request cancelled"}}'."\n", $answer);
    }

    public function testClosingTheConnectionCancelsTheRunningHandlers(): void
    {
        [$observed, $answered] = Loop::run(static function (): array {
            $peer = new Peer();
            $started = new DeferredFuture();
            $stopped = new DeferredFuture();
            $observed = false;
            $peer->connection->register('session/prompt', static function (array $params, Cancellation $cancellation) use ($started, $stopped, &$observed): array {
                $started->complete();
                try {
                    return (new DeferredFuture())->getFuture()->await($cancellation);
                } catch (CancelledException) {
                    $observed = true;

                    throw new CancelledException();
                } finally {
                    $stopped->complete();
                }
            });
            $run = $peer->start();
            $peer->sendLine('{"jsonrpc":"2.0","id":1,"method":"session/prompt"}');
            $started->getFuture()->await();
            $peer->connection->close();
            $run->await();
            $stopped->getFuture()->await();

            return [$observed, $peer->receiveLine()];
        });

        $this->assertTrue($observed);
        $this->assertNull($answered);
    }
}
