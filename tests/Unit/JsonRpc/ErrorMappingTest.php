<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\JsonRpc;

use Amp\Cancellation;
use Amp\DeferredFuture;
use Ineersa\AcpSdk\JsonRpc\Connection;
use Ineersa\AcpSdk\JsonRpc\JsonRpcException;
use Ineersa\AcpSdk\Schema\Error;
use Ineersa\AcpSdk\Schema\ErrorCode;
use Ineersa\AcpSdk\Tests\Support\Loop;
use Ineersa\AcpSdk\Tests\Support\Peer;
use Ineersa\AcpSdk\Tests\Support\RecordingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ErrorMappingTest extends TestCase
{
    public function testADedicatedExceptionIsAnsweredWithItsCodeMessageAndData(): void
    {
        $answer = Peer::exchange(
            static fn (Connection $connection) => $connection->register('session/load', static fn (): array => throw new JsonRpcException(new Error(ErrorCode::ResourceNotFound, 'Session not found', ['sessionId' => 's']))),
            '{"jsonrpc":"2.0","id":1,"method":"session/load","params":{"sessionId":"s"}}'."\n",
            1,
        );

        $this->assertSame('{"jsonrpc":"2.0","id":1,"error":{"code":-32002,"message":"Session not found","data":{"sessionId":"s"}}}'."\n", $answer);
    }

    public function testAnyOtherExceptionBecomesAnInternalErrorWithoutDetails(): void
    {
        $answer = Peer::exchange(
            static fn (Connection $connection) => $connection->register('session/prompt', static fn (): array => throw new \RuntimeException('secret detail')),
            '{"jsonrpc":"2.0","id":2,"method":"session/prompt"}'."\n",
            1,
        );

        $this->assertSame('{"jsonrpc":"2.0","id":2,"error":{"code":-32603,"message":"Internal error"}}'."\n", $answer);
    }

    public function testAResultThatCannotBeEncodedBecomesAnInternalError(): void
    {
        $answer = Peer::exchange(
            static fn (Connection $connection) => $connection->register('session/prompt', static fn (): array => ['text' => "\xB1\x31"]),
            '{"jsonrpc":"2.0","id":3,"method":"session/prompt"}'."\n",
            1,
        );

        $this->assertSame('{"jsonrpc":"2.0","id":3,"error":{"code":-32603,"message":"Internal error"}}'."\n", $answer);
    }

    public function testAFailingNotificationHandlerAnswersNothing(): void
    {
        $answers = Loop::run(static function (): string {
            $peer = new Peer();
            $failed = new DeferredFuture();
            $peer->connection->register('session/cancel', static function () use ($failed): array {
                try {
                    throw new \RuntimeException('nobody hears about this');
                } finally {
                    $failed->complete();
                }
            });
            $run = $peer->start();
            $peer->sendLine('{"jsonrpc":"2.0","method":"session/cancel"}');
            $failed->getFuture()->await();
            $peer->connection->close();
            $run->await();

            return $peer->receiveLine() ?? '';
        });

        $this->assertSame('', $answers);
    }

    public function testARequestCancelledBeforeItsHandlerStartedIsAnsweredAsCancelledWhateverTheHandlerThrows(): void
    {
        [$answer, $records] = Loop::run(static function (): array {
            $logger = new RecordingLogger();
            $peer = new Peer(null, $logger);
            $peer->connection->register('slow', static function (array $params, Cancellation $cancellation): array {
                // What a handler does that finds its request cancelled before it did any work.
                if ($cancellation->isRequested()) {
                    throw new \LogicException('Gave up before starting.');
                }

                return ['ok' => true];
            });
            $run = $peer->start();
            // Both messages arrive in one read, so the cancellation is requested before the handler starts.
            $peer->write('{"jsonrpc":"2.0","id":1,"method":"slow"}'."\n".'{"jsonrpc":"2.0","method":"$/cancel_request","params":{"requestId":1}}'."\n");
            $answer = $peer->nextLine();
            $peer->connection->close();
            $run->await();

            return [$answer, $logger->records];
        });

        $this->assertSame('{"jsonrpc":"2.0","id":1,"error":{"code":-32800,"message":"Request cancelled"}}', $answer);
        $this->assertSame([], $records);
    }

    public function testARequestCancelledBeforeItsHandlerStartedIsAnsweredWithTheErrorItsHandlerGivesAsAJsonRpcException(): void
    {
        [$answer, $records] = Loop::run(static function (): array {
            $logger = new RecordingLogger();
            $peer = new Peer(null, $logger);
            $peer->connection->register('slow', static function (array $params, Cancellation $cancellation): array {
                // What a handler does that rejects what it was asked for, cancelled or not: the error is its own.
                if ($cancellation->isRequested()) {
                    throw new JsonRpcException(new Error(ErrorCode::InvalidParams, 'The params do not hold.'));
                }

                return ['ok' => true];
            });
            $run = $peer->start();
            // Both messages arrive in one read, so the cancellation is requested before the handler starts.
            $peer->write('{"jsonrpc":"2.0","id":1,"method":"slow"}'."\n".'{"jsonrpc":"2.0","method":"$/cancel_request","params":{"requestId":1}}'."\n");
            $answer = $peer->nextLine();
            $peer->connection->close();
            $run->await();

            return [$answer, $logger->records];
        });

        $this->assertSame(
            '{"jsonrpc":"2.0","id":1,"error":{"code":-32602,"message":"The params do not hold."}}',
            $answer,
            'An error the handler chose is answered as such, the request being cancelled or not: an exception it did not shape is what the cancelled error replaces.',
        );
        $this->assertSame([], $records);
    }

    #[DataProvider('malformedLines')]
    public function testMalformedLinesAreAnsweredWithTheRightError(string $line, string $answer): void
    {
        $answers = Peer::exchange(
            static function (Connection $connection): void {
                $connection->register('known', static fn (): array => ['ok' => true]);
            },
            $line."\n",
            1,
        );

        $this->assertSame($answer."\n", $answers);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function malformedLines(): iterable
    {
        yield 'invalid JSON' => ['not json', '{"jsonrpc":"2.0","id":null,"error":{"code":-32700,"message":"Parse error"}}'];

        yield 'JSON that is not an object' => ['42', '{"jsonrpc":"2.0","id":null,"error":{"code":-32600,"message":"Invalid request"}}'];

        yield 'not a message' => ['{"jsonrpc":"2.0","id":7}', '{"jsonrpc":"2.0","id":7,"error":{"code":-32600,"message":"Invalid request"}}'];

        yield 'invalid id' => ['{"jsonrpc":"2.0","id":[1],"method":"known"}', '{"jsonrpc":"2.0","id":null,"error":{"code":-32600,"message":"Invalid request"}}'];

        yield 'unknown method' => ['{"jsonrpc":"2.0","id":"abc","method":"unknown"}', '{"jsonrpc":"2.0","id":"abc","error":{"code":-32601,"message":"Method not found"}}'];

        yield 'string id survives the answer' => ['{"jsonrpc":"2.0","id":"abc","method":"known"}', '{"jsonrpc":"2.0","id":"abc","result":{"ok":true}}'];

        yield 'missing version' => ['{"id":7,"method":"known"}', '{"jsonrpc":"2.0","id":7,"error":{"code":-32600,"message":"Invalid request"}}'];

        yield 'other version' => ['{"jsonrpc":"1.0","id":7,"method":"known"}', '{"jsonrpc":"2.0","id":7,"error":{"code":-32600,"message":"Invalid request"}}'];

        yield 'null id is answered with null' => ['{"jsonrpc":"2.0","id":null,"method":"known"}', '{"jsonrpc":"2.0","id":null,"result":{"ok":true}}'];
    }

    public function testAnUnknownNotificationMethodIsIgnored(): void
    {
        $answers = Loop::run(static function (): string {
            $peer = new Peer();
            $run = $peer->start();
            $peer->sendLine('{"jsonrpc":"2.0","method":"unknown"}');
            $peer->sendLine('{"jsonrpc":"2.0","id":1,"method":"also/unknown"}');
            $answer = $peer->receiveLine();
            $peer->connection->close();
            $run->await();

            return $answer ?? '';
        });

        // Only the request is answered; nothing was written for the notification before it.
        $this->assertSame('{"jsonrpc":"2.0","id":1,"error":{"code":-32601,"message":"Method not found"}}', $answers);
    }

    public function testAnErrorResponseFailsTheRequestWithItsError(): void
    {
        $exception = Loop::run(static function (): ?\Throwable {
            $peer = new Peer();
            $run = $peer->start();
            $future = $peer->connection->sendRequest('session/load');
            $peer->receiveLine();
            $peer->sendLine('{"jsonrpc":"2.0","id":1,"error":{"code":-32002,"message":"Session not found","data":{"sessionId":"s"}}}');
            try {
                $future->await();

                return null;
            } catch (\Throwable $exception) {
                return $exception;
            } finally {
                $peer->connection->close();
                $run->await();
            }
        });

        $this->assertInstanceOf(JsonRpcException::class, $exception);
        $this->assertSame(ErrorCode::ResourceNotFound, $exception->error->code);
        $this->assertSame('Session not found', $exception->error->message);
        $this->assertSame(['sessionId' => 's'], $exception->error->data);
        $this->assertSame(-32002, $exception->getCode());
    }

    public function testAnErrorResponseWithAnUnknownCodeKeepsTheCode(): void
    {
        $exception = Loop::run(static function (): ?\Throwable {
            $peer = new Peer();
            $run = $peer->start();
            $future = $peer->connection->sendRequest('something/new');
            $peer->receiveLine();
            $peer->sendLine('{"jsonrpc":"2.0","id":1,"error":{"code":-32099,"message":"Something new"}}');
            try {
                $future->await();

                return null;
            } catch (\Throwable $exception) {
                return $exception;
            } finally {
                $peer->connection->close();
                $run->await();
            }
        });

        $this->assertInstanceOf(JsonRpcException::class, $exception);
        $this->assertSame(-32099, $exception->error->code);
        $this->assertSame(-32099, $exception->getCode());
    }

    public function testAnErrorThatCannotBeEncodedIsAnsweredWithABareInternalError(): void
    {
        $answer = Peer::exchange(
            static fn (Connection $connection) => $connection->register('session/prompt', static fn (): array => throw new JsonRpcException(new Error(ErrorCode::InternalError, 'failed', ['detail' => "\xB1\x31"]))),
            '{"jsonrpc":"2.0","id":4,"method":"session/prompt"}'."\n",
            1,
        );

        $this->assertSame('{"jsonrpc":"2.0","id":4,"error":{"code":-32603,"message":"Internal error"}}'."\n", $answer);
    }

    public function testAResultWhoseJsonSerializableThrowsBecomesAnInternalError(): void
    {
        $answer = Peer::exchange(
            static fn (Connection $connection) => $connection->register('session/prompt', static fn (): array => ['object' => new class implements \JsonSerializable {
                public function jsonSerialize(): mixed
                {
                    throw new \RuntimeException('The object is gone');
                }
            }]),
            '{"jsonrpc":"2.0","id":5,"method":"session/prompt"}'."\n",
            1,
        );

        $this->assertSame('{"jsonrpc":"2.0","id":5,"error":{"code":-32603,"message":"Internal error"}}'."\n", $answer);
    }
}
