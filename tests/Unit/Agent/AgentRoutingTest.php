<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\Agent;

use Amp\Cancellation;
use Ineersa\AcpSdk\Agent\Agent;
use Ineersa\AcpSdk\Agent\AgentConnection;
use Ineersa\AcpSdk\JsonRpc\JsonRpcException;
use Ineersa\AcpSdk\Schema\AgentCapabilities;
use Ineersa\AcpSdk\Schema\AuthenticateRequest;
use Ineersa\AcpSdk\Schema\AuthenticateResponse;
use Ineersa\AcpSdk\Schema\CancelNotification;
use Ineersa\AcpSdk\Schema\CloseSessionRequest;
use Ineersa\AcpSdk\Schema\CloseSessionResponse;
use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\DeleteSessionRequest;
use Ineersa\AcpSdk\Schema\DeleteSessionResponse;
use Ineersa\AcpSdk\Schema\EnvVariable;
use Ineersa\AcpSdk\Schema\Error;
use Ineersa\AcpSdk\Schema\ErrorCode;
use Ineersa\AcpSdk\Schema\InitializeRequest;
use Ineersa\AcpSdk\Schema\InitializeResponse;
use Ineersa\AcpSdk\Schema\ListSessionsRequest;
use Ineersa\AcpSdk\Schema\ListSessionsResponse;
use Ineersa\AcpSdk\Schema\LoadSessionRequest;
use Ineersa\AcpSdk\Schema\LoadSessionResponse;
use Ineersa\AcpSdk\Schema\LogoutRequest;
use Ineersa\AcpSdk\Schema\LogoutResponse;
use Ineersa\AcpSdk\Schema\McpServer;
use Ineersa\AcpSdk\Schema\McpServer\Stdio;
use Ineersa\AcpSdk\Schema\NewSessionRequest;
use Ineersa\AcpSdk\Schema\NewSessionResponse;
use Ineersa\AcpSdk\Schema\PromptRequest;
use Ineersa\AcpSdk\Schema\PromptResponse;
use Ineersa\AcpSdk\Schema\ResumeSessionRequest;
use Ineersa\AcpSdk\Schema\ResumeSessionResponse;
use Ineersa\AcpSdk\Schema\SessionConfigOption\Select;
use Ineersa\AcpSdk\Schema\SessionConfigSelectOption;
use Ineersa\AcpSdk\Schema\SessionInfo;
use Ineersa\AcpSdk\Schema\SessionMode;
use Ineersa\AcpSdk\Schema\SessionModeState;
use Ineersa\AcpSdk\Schema\SetSessionConfigOptionRequest;
use Ineersa\AcpSdk\Schema\SetSessionConfigOptionRequest\ValueId;
use Ineersa\AcpSdk\Schema\SetSessionConfigOptionResponse;
use Ineersa\AcpSdk\Schema\SetSessionModeRequest;
use Ineersa\AcpSdk\Schema\SetSessionModeResponse;
use Ineersa\AcpSdk\Schema\StopReason;
use Ineersa\AcpSdk\Tests\Support\AskingAgent;
use Ineersa\AcpSdk\Tests\Support\Loop;
use Ineersa\AcpSdk\Tests\Support\MinimalAgent;
use Ineersa\AcpSdk\Tests\Support\Peer;
use Ineersa\AcpSdk\Tests\Support\RecordingAgent;
use Ineersa\AcpSdk\Tests\Support\RecordingLogger;
use Ineersa\AcpSdk\Tests\Support\WaitingAgent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the client sends reaches the agent as the DTOs of its method, and what the agent answers goes back.
 */
final class AgentRoutingTest extends TestCase
{
    /**
     * @param \Closure     $seen     what the agent makes of the request it receives
     * @param array<mixed> $expected
     */
    #[DataProvider('methods')]
    public function testEveryMethodReachesTheAgentAsItsDtos(string $method, bool $notification, bool $longRunning, string $params, \Closure $seen, array $expected, object $answer, string $result): void
    {
        [$line, $calls, $answered] = Loop::run(static function () use ($method, $notification, $params, $answer): array {
            [$peer, $agent] = Peer::forAgent(
                static fn (AgentConnection $connection): RecordingAgent => new RecordingAgent($connection, [$method => $answer]),
            );
            $run = $peer->start();
            $peer->sendLine('{"jsonrpc":"2.0",'.($notification ? '' : '"id":7,').'"method":"'.$method.'","params":'.$params.'}');
            $line = $notification ? null : $peer->nextLine();
            $peer->closeInput(); // The end of the input lets the methods that are running finish.
            $run->await();

            // What was still answered once the connection has closed: nothing, a notification is never answered.
            return [$line, $agent->calls, $peer->receiveLine()];
        });

        $this->assertNull($answered, 'Nothing else was answered.');
        $this->assertSame($notification ? null : '{"jsonrpc":"2.0","id":7,"result":'.$result.'}', $line);
        $this->assertCount(1, $calls);
        [$called, $request, $cancellation] = $calls[0];
        $this->assertSame($method, $called);
        $this->assertSame($expected, $seen($request));
        $this->assertSame($longRunning, $cancellation instanceof Cancellation);
    }

    /**
     * @return iterable<string, array{string, bool, bool, string, \Closure, array<mixed>, object, string}>
     */
    public static function methods(): iterable
    {
        yield 'initialize' => [
            InitializeRequest::METHOD,
            false,
            false,
            '{"protocolVersion":1,"clientCapabilities":{"fs":{"readTextFile":true}},"clientInfo":{"name":"zed","version":"1.0"}}',
            static fn (InitializeRequest $request): array => [$request->protocolVersion, $request->clientCapabilities?->fs?->readTextFile, $request->clientInfo?->name],
            [1, true, 'zed'],
            new InitializeResponse(1, new AgentCapabilities(loadSession: true)),
            '{"protocolVersion":1,"agentCapabilities":{"loadSession":true}}',
        ];
        yield 'authenticate' => [
            AuthenticateRequest::METHOD,
            false,
            false,
            '{"methodId":"token"}',
            static fn (AuthenticateRequest $request): array => [$request->methodId],
            ['token'],
            new AuthenticateResponse(),
            '{}',
        ];
        yield 'logout' => [
            LogoutRequest::METHOD,
            false,
            false,
            '{}',
            static fn (LogoutRequest $request): array => [$request::class],
            [LogoutRequest::class],
            new LogoutResponse(),
            '{}',
        ];
        yield 'session/new' => [
            NewSessionRequest::METHOD,
            false,
            true,
            '{"cwd":"/tmp/project","mcpServers":[{"name":"docs","command":"npx","args":["-y","docs"],"env":[{"name":"TOKEN","value":"x"}]}]}',
            static fn (NewSessionRequest $request): array => [
                $request->cwd,
                $request->mcpServers[0] instanceof Stdio ? [$request->mcpServers[0]->name, $request->mcpServers[0]->command] : null,
                $request->mcpServers[0] instanceof Stdio && $request->mcpServers[0]->env[0] instanceof EnvVariable
                    ? [$request->mcpServers[0]->env[0]->name, $request->mcpServers[0]->env[0]->value]
                    : null,
            ],
            ['/tmp/project', ['docs', 'npx'], ['TOKEN', 'x']],
            new NewSessionResponse('s1', new SessionModeState('code', [new SessionMode('code', 'Code'), new SessionMode('ask', 'Ask')])),
            '{"sessionId":"s1","modes":{"currentModeId":"code","availableModes":[{"id":"code","name":"Code"},{"id":"ask","name":"Ask"}]}}',
        ];
        yield 'session/load' => [
            LoadSessionRequest::METHOD,
            false,
            true,
            '{"sessionId":"s1","cwd":"/tmp","mcpServers":[]}',
            static fn (LoadSessionRequest $request): array => [$request->sessionId, $request->cwd],
            ['s1', '/tmp'],
            new LoadSessionResponse(),
            '{}',
        ];
        yield 'session/resume' => [
            ResumeSessionRequest::METHOD,
            false,
            true,
            '{"sessionId":"s1","cwd":"/tmp"}',
            static fn (ResumeSessionRequest $request): array => [$request->sessionId],
            ['s1'],
            new ResumeSessionResponse(),
            '{}',
        ];
        yield 'session/list' => [
            ListSessionsRequest::METHOD,
            false,
            false,
            '{"cursor":"c2"}',
            static fn (ListSessionsRequest $request): array => [$request->cursor],
            ['c2'],
            new ListSessionsResponse([new SessionInfo('s1', '/tmp', title: 'Notes')]),
            '{"sessions":[{"sessionId":"s1","cwd":"/tmp","title":"Notes"}]}',
        ];
        yield 'session/close' => [
            CloseSessionRequest::METHOD,
            false,
            false,
            '{"sessionId":"s1"}',
            static fn (CloseSessionRequest $request): array => [$request->sessionId],
            ['s1'],
            new CloseSessionResponse(),
            '{}',
        ];
        yield 'session/delete' => [
            DeleteSessionRequest::METHOD,
            false,
            false,
            '{"sessionId":"s1"}',
            static fn (DeleteSessionRequest $request): array => [$request->sessionId],
            ['s1'],
            new DeleteSessionResponse(),
            '{}',
        ];
        yield 'session/prompt' => [
            PromptRequest::METHOD,
            false,
            true,
            '{"sessionId":"s1","prompt":[{"type":"text","text":"hi"},{"type":"text","text":"there"}]}',
            static fn (PromptRequest $request): array => [
                $request->sessionId,
                \count($request->prompt),
                $request->prompt[0] instanceof Text ? $request->prompt[0]->text : null,
            ],
            ['s1', 2, 'hi'],
            new PromptResponse(StopReason::EndTurn),
            '{"stopReason":"end_turn"}',
        ];
        yield 'session/cancel' => [
            CancelNotification::METHOD,
            true,
            false,
            '{"sessionId":"s1"}',
            static fn (CancelNotification $notification): array => [$notification->sessionId],
            ['s1'],
            new \stdClass(),
            '',
        ];
        yield 'session/set_mode' => [
            SetSessionModeRequest::METHOD,
            false,
            false,
            '{"sessionId":"s1","modeId":"ask"}',
            static fn (SetSessionModeRequest $request): array => [$request->sessionId, $request->modeId],
            ['s1', 'ask'],
            new SetSessionModeResponse(),
            '{}',
        ];
        yield 'session/set_config_option' => [
            SetSessionConfigOptionRequest::METHOD,
            false,
            false,
            '{"sessionId":"s1","configId":"theme","value":"dark"}',
            static fn (SetSessionConfigOptionRequest $request): array => $request instanceof ValueId ? [$request->configId, $request->value] : [null],
            ['theme', 'dark'],
            new SetSessionConfigOptionResponse([
                new Select('theme', 'Theme', 'dark', [new SessionConfigSelectOption('dark', 'Dark'), new SessionConfigSelectOption('light', 'Light')]),
            ]),
            '{"configOptions":[{"type":"select","id":"theme","name":"Theme","currentValue":"dark","options":[{"value":"dark","name":"Dark"},{"value":"light","name":"Light"}]}]}',
        ];
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function optionalMethods(): iterable
    {
        yield 'authenticate' => [AuthenticateRequest::METHOD, '{"methodId":"token"}'];

        yield 'logout' => [LogoutRequest::METHOD, '{}'];

        yield 'session/load' => [LoadSessionRequest::METHOD, '{"sessionId":"s1","cwd":"/tmp"}'];

        yield 'session/resume' => [ResumeSessionRequest::METHOD, '{"sessionId":"s1","cwd":"/tmp"}'];

        yield 'session/list' => [ListSessionsRequest::METHOD, '{}'];

        yield 'session/close' => [CloseSessionRequest::METHOD, '{"sessionId":"s1"}'];

        yield 'session/delete' => [DeleteSessionRequest::METHOD, '{"sessionId":"s1"}'];

        yield 'session/set_mode' => [SetSessionModeRequest::METHOD, '{"sessionId":"s1","modeId":"ask"}'];

        yield 'session/set_config_option' => [SetSessionConfigOptionRequest::METHOD, '{"sessionId":"s1","configId":"theme","value":"dark"}'];
    }

    #[DataProvider('optionalMethods')]
    public function testAMethodTheAgentDoesNotImplementAnswersMethodNotFound(string $method, string $params): void
    {
        [$answers, $records] = self::ask(
            static fn (AgentConnection $connection): MinimalAgent => new MinimalAgent($connection),
            '{"jsonrpc":"2.0","id":7,"method":"'.$method.'","params":'.$params.'}',
        );

        $this->assertSame('{"jsonrpc":"2.0","id":7,"error":{"code":-32601,"message":"Method not found"}}', $answers);
        $this->assertSame([], $records);
    }

    /**
     * A value of a union that no tagged variant claims still reaches the agent when the variant without a tag cannot
     * read it: the request is served, and the value is in it as it came.
     *
     * An authenticate request carries no union (it holds a method id alone), so no row of this table goes through it:
     * the authentication methods a client reads are covered by the initialize response the client tests read.
     *
     * Each row holds the method, its params, what the agent answers, the class of the value kept, that value, and
     * where the request carries it.
     *
     * @return iterable<string, array{string, string, object, class-string, array<string, mixed>, \Closure}>
     */
    public static function valuesNoVariantClaims(): iterable
    {
        yield 'a config option of a kind no variant knows, whose value the variant without a tag cannot read' => [
            SetSessionConfigOptionRequest::METHOD,
            '{"sessionId":"s1","configId":"theme","type":"id","value":42}',
            new SetSessionConfigOptionResponse([]),
            SetSessionConfigOptionRequest\UnknownSetSessionConfigOptionRequest::class,
            ['sessionId' => 's1', 'configId' => 'theme', 'type' => 'id', 'value' => 42],
            static fn (SetSessionConfigOptionRequest $request): SetSessionConfigOptionRequest => $request,
        ];

        yield 'a server of a kind no variant knows, without the command the variant without a tag needs' => [
            LoadSessionRequest::METHOD,
            '{"sessionId":"s1","cwd":"/tmp","mcpServers":[{"type":"acp","name":"srv"}]}',
            new LoadSessionResponse(),
            McpServer\UnknownMcpServer::class,
            ['type' => 'acp', 'name' => 'srv'],
            static fn (LoadSessionRequest $request): McpServer => $request->mcpServers[0],
        ];
    }

    /**
     * @param class-string             $keptClass the class of the value kept as it came
     * @param array<mixed>             $kept      that value
     * @param \Closure(object): object $carried   where the request carries that value
     */
    #[DataProvider('valuesNoVariantClaims')]
    public function testAValueNoVariantClaimsIsStillServedWhenTheVariantWithoutATagCannotReadIt(
        string $method,
        string $params,
        object $answer,
        string $keptClass,
        array $kept,
        \Closure $carried,
    ): void {
        // Answered with a result, and not Invalid params: the params built their request, the agent that implements
        // the method received it, and the value no variant claims is in it as it came.
        /** @var \ArrayObject<int, RecordingAgent> $created */
        $created = new \ArrayObject();
        [$answers, $records] = self::ask(
            static fn (AgentConnection $connection): RecordingAgent => $created[] = new RecordingAgent($connection, [$method => $answer]),
            '{"jsonrpc":"2.0","id":7,"method":"'.$method.'","params":'.$params.'}',
        );

        $wire = json_decode($answers ?? '', true);
        $this->assertIsArray($wire);
        $this->assertSame(7, $wire['id'] ?? null);
        $this->assertArrayHasKey('result', $wire);

        /** @var RecordingAgent $agent */
        $agent = $created[0];
        $this->assertSame($method, $agent->calls[0][0] ?? null);
        $value = $carried($agent->calls[0][1]);
        $this->assertInstanceOf($keptClass, $value);
        $this->assertInstanceOf(\JsonSerializable::class, $value);
        $this->assertSame($kept, $value->jsonSerialize());
        $this->assertSame([], $records);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function invalidParams(): iterable
    {
        yield 'a value of the wrong type' => [
            NewSessionRequest::METHOD,
            '{"cwd":42,"mcpServers":[]}',
            'NewSessionRequest.cwd must be a string.',
        ];

        yield 'a missing property' => [
            PromptRequest::METHOD,
            '{"prompt":[]}',
            'PromptRequest.sessionId is required.',
        ];

        yield 'a property of the wrong shape' => [
            PromptRequest::METHOD,
            '{"sessionId":"s1","prompt":"hi"}',
            'PromptRequest.prompt must be an array.',
        ];
    }

    #[DataProvider('invalidParams')]
    public function testParamsThatDoNotBuildTheRequestAnswerInvalidParamsWithTheReason(string $method, string $params, string $reason): void
    {
        [$answers, $records] = self::ask(
            static fn (AgentConnection $connection): MinimalAgent => new MinimalAgent($connection),
            '{"jsonrpc":"2.0","id":7,"method":"'.$method.'","params":'.$params.'}',
        );

        $this->assertSame('{"jsonrpc":"2.0","id":7,"error":{"code":-32602,"message":"Invalid params","data":'.json_encode($reason).'}}', $answers);
        $this->assertSame([], $records);
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function versions(): iterable
    {
        yield 'the supported version' => [1, 1];

        yield 'a newer version' => [7, 1];

        yield 'an older number' => [0, 1];
    }

    #[DataProvider('versions')]
    public function testInitializeAnswersTheVersionTheClientAskedForWhenItIsSupported(int $requested, int $expected): void
    {
        [$answers] = self::ask(
            static fn (AgentConnection $connection): MinimalAgent => new MinimalAgent($connection),
            '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":'.$requested.',"clientCapabilities":{},"clientInfo":{"name":"test","version":"1.0"}}}',
        );

        $this->assertSame(
            '{"jsonrpc":"2.0","id":1,"result":{"protocolVersion":'.$expected.',"agentCapabilities":{}}}',
            $answers,
        );
    }

    public function testAFailureOfAMethodIsLoggedAndAnsweredAsABareInternalError(): void
    {
        $failure = new \RuntimeException('The model is unreachable.');
        [$answers, $records, $calls] = Loop::run(static function () use ($failure): array {
            $logger = new RecordingLogger();
            [$peer, $agent] = Peer::forAgent(
                static fn (AgentConnection $connection): RecordingAgent => new RecordingAgent($connection, [], [PromptRequest::METHOD => $failure]),
                $logger,
            );
            $run = $peer->start();
            $peer->sendLine('{"jsonrpc":"2.0","id":7,"method":"session/prompt","params":{"sessionId":"s1","prompt":[]}}');
            $answers = $peer->nextLine();
            $peer->closeInput();
            $run->await();

            return [$answers, $logger->records, $agent->calls];
        });

        $this->assertSame('{"jsonrpc":"2.0","id":7,"error":{"code":-32603,"message":"Internal error"}}', $answers);
        $this->assertCount(1, $calls);
        $this->assertSame([
            [
                'level' => 'error',
                'message' => 'A handler failed: {reason}',
                'context' => ['method' => 'session/prompt', 'reason' => 'The model is unreachable.', 'exception' => $failure],
            ],
        ], $records);
    }

    public function testAMethodMayAnswerWithAJsonRpcError(): void
    {
        $failure = new JsonRpcException(new Error(ErrorCode::AuthenticationRequired, 'Authentication required', ['methods' => ['token']]));
        [$answers, $records, $calls] = Loop::run(static function () use ($failure): array {
            $logger = new RecordingLogger();
            [$peer, $agent] = Peer::forAgent(
                static fn (AgentConnection $connection): RecordingAgent => new RecordingAgent($connection, [], [NewSessionRequest::METHOD => $failure]),
                $logger,
            );
            $run = $peer->start();
            $peer->sendLine('{"jsonrpc":"2.0","id":7,"method":"session/new","params":{"cwd":"/tmp"}}');
            $answers = $peer->nextLine();
            $peer->closeInput();
            $run->await();

            return [$answers, $logger->records, $agent->calls];
        });

        $this->assertSame(
            '{"jsonrpc":"2.0","id":7,"error":{"code":-32000,"message":"Authentication required","data":{"methods":["token"]}}}',
            $answers,
        );
        $this->assertCount(1, $calls);
        $this->assertSame([], $records);
    }

    public function testACancelRequestReachesTheRunningPrompt(): void
    {
        [$answers, $cancelledBefore, $cancelledAfter] = Loop::run(static function (): array {
            [$peer, $agent] = Peer::forAgent(static fn (AgentConnection $connection): WaitingAgent => new WaitingAgent($connection));
            $run = $peer->start();
            $peer->sendLine('{"jsonrpc":"2.0","id":3,"method":"session/prompt","params":{"sessionId":"s1","prompt":[{"type":"text","text":"hi"}]}}');
            $agent->started()->await();
            $cancelledBefore = $agent->promptIsCancelled();
            $peer->sendLine('{"jsonrpc":"2.0","method":"$/cancel_request","params":{"requestId":3}}');
            $answers = $peer->nextLine();
            $peer->closeInput();
            $run->await();

            return [$answers, $cancelledBefore, $agent->cancelled];
        });

        $this->assertFalse($cancelledBefore);
        $this->assertTrue($cancelledAfter);
        $this->assertSame('{"jsonrpc":"2.0","id":3,"result":{"stopReason":"cancelled"}}', $answers);
    }

    public function testClosingTheConnectionCancelsTheRunningPrompt(): void
    {
        $cancelled = Loop::run(static function (): bool {
            [$peer, $agent] = Peer::forAgent(static fn (AgentConnection $connection): WaitingAgent => new WaitingAgent($connection));
            $run = $peer->start();
            $peer->sendLine('{"jsonrpc":"2.0","id":3,"method":"session/prompt","params":{"sessionId":"s1","prompt":[]}}');
            $agent->started()->await();
            $peer->agent?->close();
            $run->await();

            return $agent->cancelled;
        });

        $this->assertTrue($cancelled);
    }

    public function testAPromptTurnReportsProgressAndAsksTheClientThroughTheConnection(): void
    {
        [$lines, $chosen] = Loop::run(static function (): array {
            [$peer, $agent] = Peer::forAgent(static fn (AgentConnection $connection): AskingAgent => new AskingAgent($connection));
            $run = $peer->start();
            $peer->sendLine('{"jsonrpc":"2.0","id":9,"method":"session/prompt","params":{"sessionId":"s1","prompt":[{"type":"text","text":"list the files"}]}}');
            $lines = [$peer->nextLine(), $peer->nextLine()];
            $peer->sendLine('{"jsonrpc":"2.0","id":1,"result":{"outcome":{"outcome":"selected","optionId":"allow"}}}');
            $lines[] = $peer->nextLine();
            $peer->closeInput();
            $run->await();

            return [$lines, $agent->chosen];
        });

        $this->assertSame([
            '{"jsonrpc":"2.0","method":"session/update","params":{"sessionId":"s1","update":{"sessionUpdate":"agent_message_chunk","content":{"type":"text","text":"Shall I list the files?"}}}}',
            '{"jsonrpc":"2.0","id":1,"method":"session/request_permission","params":{"sessionId":"s1","toolCall":{"toolCallId":"t1","title":"ls"},"options":[{"optionId":"allow","name":"Allow","kind":"allow_once"},{"optionId":"deny","name":"Deny","kind":"reject_once"}]}}',
            '{"jsonrpc":"2.0","id":9,"result":{"stopReason":"end_turn"}}',
        ], $lines);
        $this->assertSame('allow', $chosen);
    }

    public function testAMethodOutsideTheProtocolIsServedThroughTheConnectionUnderneath(): void
    {
        $answers = Loop::run(static function (): string {
            [$peer] = Peer::forAgent(static fn (AgentConnection $connection): MinimalAgent => new MinimalAgent($connection));
            $peer->connection->register('extension/echo', static fn (array $params): array => $params);
            $run = $peer->start();
            $peer->sendLine('{"jsonrpc":"2.0","id":1,"method":"extension/echo","params":{"a":1}}');
            $answers = $peer->nextLine();
            $peer->closeInput();
            $run->await();

            return $answers;
        });

        $this->assertSame('{"jsonrpc":"2.0","id":1,"result":{"a":1}}', $answers);
    }

    /**
     * Feeds one line to an agent and returns the lines it answers, with what was logged.
     *
     * @param callable(AgentConnection): Agent $agent
     *
     * @return array{string|null, array<array{level: string, message: string, context: array<string, mixed>}>}
     */
    private static function ask(callable $agent, string $input, int $expectedAnswers = 1): array
    {
        $logger = new RecordingLogger();
        $answers = Loop::run(static function () use ($agent, $input, $expectedAnswers, $logger): ?string {
            [$peer] = Peer::forAgent($agent, $logger);
            $run = $peer->start();
            $peer->sendLine($input);
            $lines = [];
            for ($i = 0; $i < $expectedAnswers; ++$i) {
                $lines[] = $peer->nextLine();
            }
            $peer->closeInput();
            $run->await();

            return [] === $lines ? null : implode("\n", $lines);
        });

        return [$answers, $logger->records];
    }
}
