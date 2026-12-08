<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\Client;

use Amp\CancelledException;
use Amp\DeferredCancellation;
use Amp\Future;
use Ineersa\AcpSdk\Client\ClientConnection;
use Ineersa\AcpSdk\JsonRpc\ConnectionClosedException;
use Ineersa\AcpSdk\JsonRpc\JsonRpcException;
use Ineersa\AcpSdk\Schema\AuthenticateRequest;
use Ineersa\AcpSdk\Schema\AuthenticateResponse;
use Ineersa\AcpSdk\Schema\AuthMethod;
use Ineersa\AcpSdk\Schema\CancelNotification;
use Ineersa\AcpSdk\Schema\ClientCapabilities;
use Ineersa\AcpSdk\Schema\CloseSessionRequest;
use Ineersa\AcpSdk\Schema\CloseSessionResponse;
use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\DeleteSessionRequest;
use Ineersa\AcpSdk\Schema\DeleteSessionResponse;
use Ineersa\AcpSdk\Schema\ErrorCode;
use Ineersa\AcpSdk\Schema\FileSystemCapabilities;
use Ineersa\AcpSdk\Schema\Implementation;
use Ineersa\AcpSdk\Schema\InitializeRequest;
use Ineersa\AcpSdk\Schema\InitializeResponse;
use Ineersa\AcpSdk\Schema\ListSessionsRequest;
use Ineersa\AcpSdk\Schema\LoadSessionRequest;
use Ineersa\AcpSdk\Schema\LoadSessionResponse;
use Ineersa\AcpSdk\Schema\LogoutRequest;
use Ineersa\AcpSdk\Schema\LogoutResponse;
use Ineersa\AcpSdk\Schema\NewSessionRequest;
use Ineersa\AcpSdk\Schema\PromptRequest;
use Ineersa\AcpSdk\Schema\ResumeSessionRequest;
use Ineersa\AcpSdk\Schema\ResumeSessionResponse;
use Ineersa\AcpSdk\Schema\SessionConfigOption\Select;
use Ineersa\AcpSdk\Schema\SessionInfo;
use Ineersa\AcpSdk\Schema\SetSessionConfigOptionRequest\ValueId;
use Ineersa\AcpSdk\Schema\SetSessionModeRequest;
use Ineersa\AcpSdk\Schema\SetSessionModeResponse;
use Ineersa\AcpSdk\Schema\StopReason;
use Ineersa\AcpSdk\Tests\Support\Loop;
use Ineersa\AcpSdk\Tests\Support\Peer;
use Ineersa\AcpSdk\Tests\Support\RecordingClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The calls the client can make to the agent send the wire form of their DTOs and build the typed answers.
 */
final class ClientCallsTest extends TestCase
{
    /**
     * @param \Closure     $call     what the client does with its connection
     * @param \Closure     $seen     what the test makes of what the call returns
     * @param array<mixed> $expected
     */
    #[DataProvider('calls')]
    public function testEachCallSendsItsDtoAndBuildsItsTypedAnswer(\Closure $call, string $sent, ?string $answer, \Closure $seen, array $expected): void
    {
        [$line, $result] = Loop::run(static function () use ($call, $answer): array {
            [$peer, $connection] = self::connection();
            $run = $peer->start();
            $value = $call($connection);
            $line = $peer->nextLine();
            if ($value instanceof Future) {
                $peer->sendLine($answer ?? '');
                $value = $value->await();
            }
            $peer->closeInput();
            $run->await();

            return [$line, $value];
        });

        $this->assertSame($sent, $line);
        $this->assertSame($expected, $seen($result));
    }

    /**
     * @return iterable<string, array{\Closure, string, string|null, \Closure, array<mixed>}>
     */
    public static function calls(): iterable
    {
        $nothing = static fn (mixed $value): array => [$value];
        $class = static fn (mixed $value): array => [\is_object($value) ? $value::class : null];
        $prompt = static fn (ClientConnection $connection): Future => $connection->prompt(new PromptRequest('s1', [new Text('list the files')]));

        yield 'initialize' => [
            static fn (ClientConnection $connection): Future => $connection->initialize(new InitializeRequest(
                1,
                new ClientCapabilities(fs: new FileSystemCapabilities(readTextFile: true)),
                new Implementation('acp-sdk', '1.0'),
            )),
            '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":1,"clientCapabilities":{"fs":{"readTextFile":true}},"clientInfo":{"name":"acp-sdk","version":"1.0"}}}',
            '{"jsonrpc":"2.0","id":1,"result":{"protocolVersion":1,"agentCapabilities":{"loadSession":true},"agentInfo":{"name":"fixture","version":"1.0"}}}',
            static fn (mixed $value): array => $value instanceof InitializeResponse ? [$value->protocolVersion, $value->agentCapabilities?->loadSession, $value->agentInfo?->name] : [null],
            [1, true, 'fixture'],
        ];
        yield 'authenticate' => [
            static fn (ClientConnection $connection): Future => $connection->authenticate(new AuthenticateRequest('token')),
            '{"jsonrpc":"2.0","id":1,"method":"authenticate","params":{"methodId":"token"}}',
            '{"jsonrpc":"2.0","id":1,"result":{}}',
            $class,
            [AuthenticateResponse::class],
        ];
        yield 'logout' => [
            static fn (ClientConnection $connection): Future => $connection->logout(new LogoutRequest()),
            '{"jsonrpc":"2.0","id":1,"method":"logout","params":{}}',
            '{"jsonrpc":"2.0","id":1,"result":{}}',
            $class,
            [LogoutResponse::class],
        ];
        yield 'session/new' => [
            static fn (ClientConnection $connection): Future => $connection->newSession(new NewSessionRequest('/tmp/project', [])),
            '{"jsonrpc":"2.0","id":1,"method":"session/new","params":{"cwd":"/tmp/project","mcpServers":[]}}',
            '{"jsonrpc":"2.0","id":1,"result":{"sessionId":"s1"}}',
            static fn (mixed $value): array => [$value instanceof \Ineersa\AcpSdk\Schema\NewSessionResponse ? $value->sessionId : null],
            ['s1'],
        ];
        yield 'session/load' => [
            static fn (ClientConnection $connection): Future => $connection->loadSession(new LoadSessionRequest([], '/tmp', 's1')),
            '{"jsonrpc":"2.0","id":1,"method":"session/load","params":{"mcpServers":[],"cwd":"/tmp","sessionId":"s1"}}',
            '{"jsonrpc":"2.0","id":1,"result":{}}',
            $class,
            [LoadSessionResponse::class],
        ];
        yield 'session/resume' => [
            static fn (ClientConnection $connection): Future => $connection->resumeSession(new ResumeSessionRequest('s1', '/tmp')),
            '{"jsonrpc":"2.0","id":1,"method":"session/resume","params":{"sessionId":"s1","cwd":"/tmp"}}',
            '{"jsonrpc":"2.0","id":1,"result":{}}',
            $class,
            [ResumeSessionResponse::class],
        ];
        yield 'session/list' => [
            static fn (ClientConnection $connection): Future => $connection->listSessions(new ListSessionsRequest(cursor: 'c2')),
            '{"jsonrpc":"2.0","id":1,"method":"session/list","params":{"cursor":"c2"}}',
            '{"jsonrpc":"2.0","id":1,"result":{"sessions":[{"sessionId":"s1","cwd":"/tmp","title":"Notes"}],"nextCursor":"c3"}}',
            static fn (mixed $value): array => $value instanceof \Ineersa\AcpSdk\Schema\ListSessionsResponse ? [$value->sessions[0] instanceof SessionInfo ? $value->sessions[0]->sessionId : null, $value->nextCursor] : [null, null],
            ['s1', 'c3'],
        ];
        yield 'session/close' => [
            static fn (ClientConnection $connection): Future => $connection->closeSession(new CloseSessionRequest('s1')),
            '{"jsonrpc":"2.0","id":1,"method":"session/close","params":{"sessionId":"s1"}}',
            '{"jsonrpc":"2.0","id":1,"result":{}}',
            $class,
            [CloseSessionResponse::class],
        ];
        yield 'session/delete' => [
            static fn (ClientConnection $connection): Future => $connection->deleteSession(new DeleteSessionRequest('s1')),
            '{"jsonrpc":"2.0","id":1,"method":"session/delete","params":{"sessionId":"s1"}}',
            '{"jsonrpc":"2.0","id":1,"result":{}}',
            $class,
            [DeleteSessionResponse::class],
        ];
        yield 'session/prompt' => [
            $prompt,
            '{"jsonrpc":"2.0","id":1,"method":"session/prompt","params":{"sessionId":"s1","prompt":[{"type":"text","text":"list the files"}]}}',
            '{"jsonrpc":"2.0","id":1,"result":{"stopReason":"end_turn"}}',
            static fn (mixed $value): array => [$value instanceof \Ineersa\AcpSdk\Schema\PromptResponse ? $value->stopReason : null],
            [StopReason::EndTurn],
        ];
        yield 'session/set_mode' => [
            static fn (ClientConnection $connection): Future => $connection->setSessionMode(new SetSessionModeRequest('s1', 'ask')),
            '{"jsonrpc":"2.0","id":1,"method":"session/set_mode","params":{"sessionId":"s1","modeId":"ask"}}',
            '{"jsonrpc":"2.0","id":1,"result":{}}',
            $class,
            [SetSessionModeResponse::class],
        ];
        yield 'session/set_config_option' => [
            static fn (ClientConnection $connection): Future => $connection->setSessionConfigOption(new ValueId('s1', 'theme', 'dark')),
            '{"jsonrpc":"2.0","id":1,"method":"session/set_config_option","params":{"sessionId":"s1","configId":"theme","value":"dark"}}',
            '{"jsonrpc":"2.0","id":1,"result":{"configOptions":[{"type":"select","id":"theme","name":"Theme","currentValue":"dark","options":[{"value":"dark","name":"Dark"}]}]}}',
            static fn (mixed $value): array => [$value instanceof \Ineersa\AcpSdk\Schema\SetSessionConfigOptionResponse && $value->configOptions[0] instanceof Select ? $value->configOptions[0]->currentValue : null],
            ['dark'],
        ];
        yield 'session/cancel' => [
            static function (ClientConnection $connection): void {
                $connection->cancel(new CancelNotification('s1'));
            },
            '{"jsonrpc":"2.0","method":"session/cancel","params":{"sessionId":"s1"}}',
            null,
            $nothing,
            [null],
        ];
    }

    /**
     * The authentication methods of an initialize response reach the client as the variants their tags select: the one
     * its tag names, the variant without a tag for a kind no tagged variant knows, and, when that variant cannot read
     * the value, the value as it came.
     */
    public function testTheAuthMethodsOfAnInitializeResponseReachTheClientAsTheirVariants(): void
    {
        $answer = '{"jsonrpc":"2.0","id":1,"result":{"protocolVersion":1,"authMethods":['
            .'{"type":"terminal","id":"t","name":"Terminal"},'
            .'{"type":"oauth","id":"a","name":"Log in"},'
            .'{"type":"oauth","id":42}]}}';
        $response = Loop::run(static function () use ($answer): InitializeResponse {
            [$peer, $connection] = self::connection();
            $run = $peer->start();
            $call = $connection->initialize(new InitializeRequest(1, new ClientCapabilities(), new Implementation('acp-sdk', '1.0')));
            $peer->nextLine();
            $peer->sendLine($answer);
            $response = $call->await();
            $peer->closeInput();
            $run->await();

            return $response;
        });

        $methods = $response->authMethods;
        $this->assertNotNull($methods);
        $this->assertCount(3, $methods);

        // the one its tag names
        $this->assertInstanceOf(AuthMethod\Terminal::class, $methods[0]);
        // a kind no tagged variant knows: the variant without a tag reads it
        $this->assertInstanceOf(AuthMethod\Agent::class, $methods[1]);
        // that variant cannot read it: the value as it came
        $this->assertInstanceOf(AuthMethod\UnknownAuthMethod::class, $methods[2]);
        $this->assertInstanceOf(\JsonSerializable::class, $methods[2]);
        $this->assertSame(['type' => 'oauth', 'id' => 42], $methods[2]->jsonSerialize());
    }

    public function testAnAnswerThatIsAnErrorFailsTheCallWithIt(): void
    {
        $failure = self::failureOf(
            static fn (ClientConnection $connection): Future => $connection->prompt(new PromptRequest('s1', [])),
            '{"jsonrpc":"2.0","id":1,"error":{"code":-32000,"message":"Authentication required","data":{"methods":["token"]}}}',
        );

        $this->assertInstanceOf(JsonRpcException::class, $failure);
        $this->assertSame(ErrorCode::AuthenticationRequired, $failure->error->code);
        $this->assertSame('Authentication required', $failure->error->message);
        $this->assertSame(['methods' => ['token']], $failure->error->data);
    }

    public function testAnAnswerThatDoesNotBuildTheResponseFailsTheCall(): void
    {
        $failure = self::failureOf(
            static fn (ClientConnection $connection): Future => $connection->prompt(new PromptRequest('s1', [])),
            '{"jsonrpc":"2.0","id":1,"result":{"stopReason":5}}',
        );

        $this->assertInstanceOf(\InvalidArgumentException::class, $failure);
        $this->assertSame('PromptResponse.stopReason must be a string.', $failure->getMessage());
    }

    public function testAnAnswerThatIsNotAnObjectFailsTheCall(): void
    {
        $failure = self::failureOf(
            static fn (ClientConnection $connection): Future => $connection->prompt(new PromptRequest('s1', [])),
            '{"jsonrpc":"2.0","id":1,"result":"done"}',
        );

        $this->assertInstanceOf(\InvalidArgumentException::class, $failure);
        $this->assertSame('The result of session/prompt must be an object.', $failure->getMessage());
    }

    public function testAnAnswerThatIsAJsonArrayFailsTheCall(): void
    {
        $failure = self::failureOf(
            static fn (ClientConnection $connection): Future => $connection->prompt(new PromptRequest('s1', [])),
            '{"jsonrpc":"2.0","id":1,"result":["done"]}',
        );

        $this->assertInstanceOf(\InvalidArgumentException::class, $failure);
        $this->assertSame('The result of session/prompt must be an object.', $failure->getMessage());
    }

    public function testCancellingACallSendsACancelRequestAndFailsTheCall(): void
    {
        [$line, $failure] = Loop::run(static function (): array {
            [$peer, $connection] = self::connection();
            $run = $peer->start();
            $canceller = new DeferredCancellation();
            $future = $connection->prompt(new PromptRequest('s1', []), $canceller->getCancellation());
            $peer->receiveLine();
            $canceller->cancel();

            try {
                $future->await();

                return ['', null];
            } catch (\Throwable $exception) {
                $line = $peer->nextLine();
                $peer->closeInput();
                $run->await();

                return [$line, $exception];
            }
        });

        $this->assertInstanceOf(CancelledException::class, $failure);
        $this->assertSame('{"jsonrpc":"2.0","method":"$/cancel_request","params":{"requestId":1}}', $line);
    }

    public function testACallOnAClosedConnectionThrows(): void
    {
        $failure = Loop::run(static function (): ?\Throwable {
            [$peer, $connection] = self::connection();
            $run = $peer->start();
            $peer->closeInput();
            $run->await();

            try {
                $connection->prompt(new PromptRequest('s1', []));

                return null;
            } catch (\Throwable $exception) {
                return $exception;
            }
        });

        $this->assertInstanceOf(ConnectionClosedException::class, $failure);
    }

    public function testANotificationOnAClosedConnectionThrows(): void
    {
        $failure = Loop::run(static function (): ?\Throwable {
            [$peer, $connection] = self::connection();
            $run = $peer->start();
            $peer->closeInput();
            $run->await();

            try {
                $connection->cancel(new CancelNotification('s1'));

                return null;
            } catch (\Throwable $exception) {
                return $exception;
            }
        });

        $this->assertInstanceOf(ConnectionClosedException::class, $failure);
    }

    /**
     * Runs the call, answers it with the given line and returns what the call threw.
     *
     * @param \Closure(ClientConnection): Future<mixed> $call
     */
    private static function failureOf(\Closure $call, string $answer): \Throwable
    {
        return Loop::run(static function () use ($call, $answer): \Throwable {
            [$peer, $connection] = self::connection();
            $run = $peer->start();
            $future = $call($connection);
            $peer->receiveLine();
            $peer->sendLine($answer);

            try {
                $future->await();
            } catch (\Throwable $exception) {
                $peer->closeInput();
                $run->await();

                return $exception;
            }

            throw new \LogicException('The call did not fail.');
        });
    }

    /**
     * @return array{Peer, ClientConnection}
     */
    private static function connection(): array
    {
        $peer = Peer::forClient(static fn (ClientConnection $connection): RecordingClient => new RecordingClient($connection))[0];

        return [$peer, $peer->client ?? throw new \LogicException('The peer holds no ClientConnection.')];
    }
}
