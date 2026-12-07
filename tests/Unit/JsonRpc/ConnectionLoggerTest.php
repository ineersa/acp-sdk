<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\JsonRpc;

use Amp\DeferredFuture;
use Amp\Future;
use Ineersa\AcpSdk\JsonRpc\Connection;
use Ineersa\AcpSdk\JsonRpc\JsonRpcException;
use Ineersa\AcpSdk\Schema\Error;
use Ineersa\AcpSdk\Schema\ErrorCode;
use Ineersa\AcpSdk\Tests\Support\Loop;
use Ineersa\AcpSdk\Tests\Support\Peer;
use Ineersa\AcpSdk\Tests\Support\RecordingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;

/**
 * What the connection cannot answer in detail goes to its logger.
 */
final class ConnectionLoggerTest extends TestCase
{
    public function testAFailureOfAHandlerIsLoggedWithTheMethodAndTheException(): void
    {
        $failure = new \RuntimeException('The session store is unreachable.');
        $logger = new RecordingLogger();
        $failed = new DeferredFuture();

        $answers = self::serve(
            static function (Connection $connection) use ($failure, $failed): void {
                $connection->register('session/prompt', static function () use ($failure, $failed): array {
                    $failed->complete(null);

                    throw $failure;
                });
            },
            '{"jsonrpc":"2.0","id":7,"method":"session/prompt","params":{}}',
            $logger,
            $failed->getFuture(),
        );

        $this->assertSame(['{"jsonrpc":"2.0","id":7,"error":{"code":-32603,"message":"Internal error"}}'], $answers);
        $this->assertSame([
            [
                'level' => 'error',
                'message' => 'A handler failed: {reason}',
                'context' => ['method' => 'session/prompt', 'reason' => 'The session store is unreachable.', 'exception' => $failure],
            ],
        ], $logger->records);
    }

    public function testAFailureOfANotificationHandlerIsLoggedBecauseNothingIsAnswered(): void
    {
        $logger = new RecordingLogger();

        $answers = self::serve(
            static function (Connection $connection): void {
                $connection->register(
                    'session/cancel',
                    static fn (array $params): array => throw new JsonRpcException(new Error(ErrorCode::ResourceNotFound, 'No such session')),
                );
            },
            '{"jsonrpc":"2.0","method":"session/cancel","params":{"sessionId":"s1"}}',
            $logger,
        );

        $this->assertSame([], $answers);
        $this->assertSame([
            [
                'level' => 'warning',
                'message' => 'A notification handler failed: {reason}',
                'context' => ['method' => 'session/cancel', 'code' => ErrorCode::ResourceNotFound, 'reason' => 'No such session'],
            ],
        ], $logger->records);
    }

    public function testAFailureOfANotificationHandlerIsLoggedAtErrorBecauseNothingIsAnswered(): void
    {
        $failure = new \RuntimeException('The session store is unreachable.');
        $logger = new RecordingLogger();
        $failed = new DeferredFuture();

        $answers = self::serve(
            static function (Connection $connection) use ($failure, $failed): void {
                $connection->register('session/cancel', static function () use ($failure, $failed): array {
                    $failed->complete(null);

                    throw $failure;
                });
            },
            '{"jsonrpc":"2.0","method":"session/cancel","params":{"sessionId":"s1"}}',
            $logger,
            $failed->getFuture(),
        );

        $this->assertSame([], $answers);
        $this->assertSame([
            [
                'level' => 'error',
                'message' => 'A handler failed: {reason}',
                'context' => ['method' => 'session/cancel', 'reason' => 'The session store is unreachable.', 'exception' => $failure],
            ],
        ], $logger->records);
    }

    public function testAResultThatCannotBeEncodedIsLoggedAndAnsweredAsABareInternalError(): void
    {
        $logger = new RecordingLogger();

        $answers = self::serve(
            static function (Connection $connection): void {
                $connection->register('session/prompt', static fn (array $params): array => ['note' => "\xB1\x31"]);
            },
            '{"jsonrpc":"2.0","id":7,"method":"session/prompt","params":{}}',
            $logger,
        );

        $this->assertSame(['{"jsonrpc":"2.0","id":7,"error":{"code":-32603,"message":"Internal error"}}'], $answers);
        $this->assertSame([
            [
                'level' => 'error',
                'message' => 'A response could not be encoded: {reason}',
                'context' => ['id' => 7, 'reason' => 'The message cannot be encoded: Malformed UTF-8 characters, possibly incorrectly encoded'],
            ],
        ], $logger->records);
    }

    public function testALoggerThatFailsDoesNotKeepTheConnectionFromAnswering(): void
    {
        $logger = new class extends AbstractLogger {
            /**
             * @param string               $level
             * @param array<string, mixed> $context
             */
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                throw new \RuntimeException('The log sink is unavailable.');
            }
        };

        $failed = new DeferredFuture();

        $this->assertSame(
            ['{"jsonrpc":"2.0","id":7,"error":{"code":-32603,"message":"Internal error"}}'],
            self::serve(
                static function (Connection $connection) use ($failed): void {
                    $connection->register('session/prompt', static function () use ($failed): array {
                        $failed->complete(null);

                        throw new \RuntimeException('The session store is unreachable.');
                    });
                },
                '{"jsonrpc":"2.0","id":7,"method":"session/prompt","params":{}}',
                $logger,
                $failed->getFuture(),
            ),
        );
        $this->assertSame(
            ['{"jsonrpc":"2.0","id":null,"error":{"code":-32700,"message":"Parse error"}}'],
            self::serve(null, 'not json', $logger),
        );
    }

    /**
     * @param array<string>        $answers the wire answers the connection still gives
     * @param array<string, mixed> $context what is logged about the message
     */
    #[DataProvider('unreadableMessages')]
    public function testAMessageThatCannotBeReadIsLoggedWithoutItsContent(string $input, array $answers, string $message, array $context): void
    {
        $logger = new RecordingLogger();

        $this->assertSame($answers, self::serve(null, $input, $logger));
        $this->assertSame(
            [['level' => 'warning', 'message' => $message, 'context' => $context + ['bytes' => \strlen($input)]]],
            $logger->records,
        );
    }

    /**
     * @return iterable<string, array{string, array<string>, string, array<string, mixed>}>
     */
    public static function unreadableMessages(): iterable
    {
        yield 'text that is not JSON' => [
            'not json',
            ['{"jsonrpc":"2.0","id":null,"error":{"code":-32700,"message":"Parse error"}}'],
            'Invalid message: {reason}',
            ['reason' => 'Syntax error'],
        ];
        yield 'JSON that is not an object' => [
            '[1,2]',
            ['{"jsonrpc":"2.0","id":null,"error":{"code":-32600,"message":"Invalid request"}}'],
            'Invalid request: {reason}',
            ['reason' => 'jsonrpc must be "2.0".'],
        ];
        yield 'a request of another protocol version' => [
            '{"jsonrpc":"1.0","id":7,"method":"session/prompt","params":{}}',
            ['{"jsonrpc":"2.0","id":7,"error":{"code":-32600,"message":"Invalid request"}}'],
            'Invalid request: {reason}',
            ['reason' => 'jsonrpc must be "2.0".', 'method' => 'session/prompt', 'id' => 7],
        ];
        yield 'a request whose params and id must not reach the logs' => [
            '{"jsonrpc":"1.0","id":{"request":7},"method":"authenticate","params":{"methodId":"secret-token"}}',
            ['{"jsonrpc":"2.0","id":null,"error":{"code":-32600,"message":"Invalid request"}}'],
            'Invalid request: {reason}',
            ['reason' => 'jsonrpc must be "2.0".', 'method' => 'authenticate'],
        ];
        yield 'an id that must not forge a line in the logs' => [
            '{"jsonrpc":"2.0","id":"first\nsecond","method":7}',
            ['{"jsonrpc":"2.0","id":"first\nsecond","error":{"code":-32600,"message":"Invalid request"}}'],
            'Invalid request: {reason}',
            ['reason' => 'method must be a string.', 'id' => 'first\nsecond'],
        ];
        yield 'an id longer than the logs keep' => [
            '{"jsonrpc":"2.0","id":"'.str_repeat('a', 250).'","method":7}',
            ['{"jsonrpc":"2.0","id":"'.str_repeat('a', 250).'","error":{"code":-32600,"message":"Invalid request"}}'],
            'Invalid request: {reason}',
            ['reason' => 'method must be a string.', 'id' => str_repeat('a', 200).'...'],
        ];
        yield 'an id cut between characters' => [
            '{"jsonrpc":"2.0","id":"'.str_repeat('a', 199).'\u00e9bbbb","method":7}',
            ['{"jsonrpc":"2.0","id":"'.str_repeat('a', 199).'ébbbb","error":{"code":-32600,"message":"Invalid request"}}'],
            'Invalid request: {reason}',
            ['reason' => 'method must be a string.', 'id' => str_repeat('a', 199).'...'],
        ];
        yield 'a response that cannot be read' => [
            '{"jsonrpc":"2.0","id":7,"result":{},"error":{"code":1,"message":"x"}}',
            [],
            'Invalid response: {reason}',
            ['reason' => 'result and error are mutually exclusive.', 'id' => 7],
        ];
    }

    /**
     * Feeds one line to a connection and returns every line it answers, until it closes at the end of its input.
     *
     * @param \Closure(Connection): void|null $register
     * @param ?Future<null>                   $settled  completes once the handlers of the line ran; the input ends only
     *                                                  then, so that none of them is cancelled before it started
     *
     * @return list<string>
     */
    private static function serve(?\Closure $register, string $input, LoggerInterface $logger, ?Future $settled = null): array
    {
        return Loop::run(static function () use ($register, $input, $logger, $settled): array {
            $peer = new Peer(null, $logger);
            if (null !== $register) {
                $register($peer->connection);
            }
            $run = $peer->start();
            $peer->sendLine($input);
            $settled?->await();
            $peer->closeInput();
            $run->await();

            // The connection has closed: nothing was answered that is not in its output.
            $answers = [];
            while (null !== ($line = $peer->receiveLine())) {
                $answers[] = $line;
            }

            return $answers;
        });
    }
}
