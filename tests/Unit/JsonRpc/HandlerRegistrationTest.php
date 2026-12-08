<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\JsonRpc;

use Ineersa\AcpSdk\Schema\InitializeRequest;
use Ineersa\AcpSdk\Tests\Support\Loop;
use Ineersa\AcpSdk\Tests\Support\MinimalAgent;
use Ineersa\AcpSdk\Tests\Support\Peer;
use PHPUnit\Framework\TestCase;

/**
 * A method has one handler: registering a second one is refused and changes nothing.
 */
final class HandlerRegistrationTest extends TestCase
{
    public function testASecondHandlerForAMethodIsRefusedWithTheMethodNamed(): void
    {
        $exception = Loop::run(static function (): ?\Throwable {
            $peer = new Peer();
            $peer->connection->register('extension/echo', static fn (array $params): array => $params);
            $peer->connection->close();

            try {
                $peer->connection->register('extension/echo', static fn (array $params): array => $params);
            } catch (\Throwable $exception) {
                return $exception;
            }

            return null;
        });

        $this->assertInstanceOf(\InvalidArgumentException::class, $exception);
        $this->assertSame('A handler for extension/echo is already registered.', $exception->getMessage());
    }

    public function testTheFirstHandlerStaysTheOneAnswering(): void
    {
        $answer = Loop::run(static function (): string {
            $peer = new Peer();
            $peer->connection->register('extension/which', static fn (): array => ['handler' => 'first']);
            try {
                $peer->connection->register('extension/which', static fn (): array => ['handler' => 'second']);
                self::fail('The second handler was registered.');
            } catch (\InvalidArgumentException) {
                // The refusal under test.
            }

            $run = $peer->start();
            $peer->sendLine('{"jsonrpc":"2.0","id":1,"method":"extension/which"}');
            $answer = $peer->nextLine();
            $peer->connection->close();
            $run->await();

            return $answer;
        });

        $this->assertSame('{"jsonrpc":"2.0","id":1,"result":{"handler":"first"}}', $answer);
    }

    public function testARefusedRegistrationLeavesTheOtherMethodsAlone(): void
    {
        $answers = Loop::run(static function (): array {
            $peer = new Peer();
            foreach (['extension/before', 'extension/between', 'extension/after'] as $method) {
                $peer->connection->register($method, static fn (): array => ['handler' => $method]);
            }
            $refused = [];
            // Two of the three are given a second handler, which is refused.
            foreach (['extension/before', 'extension/between'] as $method) {
                try {
                    $peer->connection->register($method, static fn (): array => ['handler' => 'replaced']);
                } catch (\InvalidArgumentException $exception) {
                    $refused[] = $exception->getMessage();
                }
            }

            $run = $peer->start();
            $peer->write(implode('', array_map(static fn (string $method): string => '{"jsonrpc":"2.0","id":"'.$method.'","method":"'.$method.'"}'."\n", ['extension/before', 'extension/between', 'extension/after'])));
            $answers = [$peer->nextLine(), $peer->nextLine(), $peer->nextLine()];
            $peer->connection->close();
            $run->await();

            return [$answers, $refused];
        });

        $this->assertSame([
            '{"jsonrpc":"2.0","id":"extension/before","result":{"handler":"extension/before"}}',
            '{"jsonrpc":"2.0","id":"extension/between","result":{"handler":"extension/between"}}',
            '{"jsonrpc":"2.0","id":"extension/after","result":{"handler":"extension/after"}}',
        ], $answers[0]);
        $this->assertSame([
            'A handler for extension/before is already registered.',
            'A handler for extension/between is already registered.',
        ], $answers[1]);
    }

    public function testAMethodTheTypedConnectionRegistersCannotBeTakenOver(): void
    {
        [$exception, $answer] = Loop::run(static function (): array {
            [$peer] = Peer::forAgent(static fn ($connection) => new MinimalAgent($connection));
            $exception = null;
            try {
                $peer->connection->register(InitializeRequest::METHOD, static fn (): array => ['agentCapabilities' => ['taken over' => true]]);
            } catch (\Throwable $exception) {
                // Kept in $exception.
            }

            $run = $peer->start();
            $peer->sendLine('{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":1}}');
            $answer = $peer->nextLine();
            $peer->connection->close();
            $run->await();

            return [$exception, $answer];
        });

        $this->assertInstanceOf(\InvalidArgumentException::class, $exception);
        $this->assertSame('A handler for initialize is already registered.', $exception->getMessage());
        $this->assertStringNotContainsString('taken over', $answer, 'The agent\'s own initialize answers.');
    }
}
