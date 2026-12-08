<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\Client;

use Amp\Cancellation;
use Ineersa\AcpSdk\Client\Client;
use Ineersa\AcpSdk\Client\ClientConnection;
use Ineersa\AcpSdk\JsonRpc\JsonRpcException;
use Ineersa\AcpSdk\Schema\CancelNotification;
use Ineersa\AcpSdk\Schema\CompleteElicitationNotification;
use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\CreateElicitationRequest;
use Ineersa\AcpSdk\Schema\CreateElicitationRequest\Form;
use Ineersa\AcpSdk\Schema\CreateElicitationResponse\Accept;
use Ineersa\AcpSdk\Schema\CreateTerminalRequest;
use Ineersa\AcpSdk\Schema\CreateTerminalResponse;
use Ineersa\AcpSdk\Schema\Error;
use Ineersa\AcpSdk\Schema\ErrorCode;
use Ineersa\AcpSdk\Schema\KillTerminalRequest;
use Ineersa\AcpSdk\Schema\KillTerminalResponse;
use Ineersa\AcpSdk\Schema\PermissionOptionKind;
use Ineersa\AcpSdk\Schema\ReadTextFileRequest;
use Ineersa\AcpSdk\Schema\ReadTextFileResponse;
use Ineersa\AcpSdk\Schema\ReleaseTerminalRequest;
use Ineersa\AcpSdk\Schema\ReleaseTerminalResponse;
use Ineersa\AcpSdk\Schema\RequestPermissionOutcome\Selected;
use Ineersa\AcpSdk\Schema\RequestPermissionRequest;
use Ineersa\AcpSdk\Schema\RequestPermissionResponse;
use Ineersa\AcpSdk\Schema\SessionNotification;
use Ineersa\AcpSdk\Schema\SessionUpdate\AgentMessageChunk;
use Ineersa\AcpSdk\Schema\TerminalOutputRequest;
use Ineersa\AcpSdk\Schema\TerminalOutputResponse;
use Ineersa\AcpSdk\Schema\WaitForTerminalExitRequest;
use Ineersa\AcpSdk\Schema\WaitForTerminalExitResponse;
use Ineersa\AcpSdk\Schema\WriteTextFileRequest;
use Ineersa\AcpSdk\Schema\WriteTextFileResponse;
use Ineersa\AcpSdk\Tests\Support\HesitatingClient;
use Ineersa\AcpSdk\Tests\Support\Loop;
use Ineersa\AcpSdk\Tests\Support\MinimalClient;
use Ineersa\AcpSdk\Tests\Support\Peer;
use Ineersa\AcpSdk\Tests\Support\RecordingClient;
use Ineersa\AcpSdk\Tests\Support\RecordingLogger;
use Ineersa\AcpSdk\Tests\Support\WaitingClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the agent sends reaches the client as the DTOs of its method, and what the client answers goes back.
 */
final class ClientRoutingTest extends TestCase
{
    /**
     * A permission request the agent sends for the session s1, which the client has to answer.
     */
    private const string PERMISSION = '{"jsonrpc":"2.0","id":3,"method":"session/request_permission","params":{"sessionId":"s1","toolCall":{"toolCallId":"t1"},"options":[{"optionId":"allow","name":"Allow","kind":"allow_once"}]}}';

    /**
     * @param \Closure     $seen     what the client makes of the request it receives
     * @param array<mixed> $expected
     */
    #[DataProvider('methods')]
    public function testEveryMethodReachesTheClientAsItsDtos(string $method, bool $notification, bool $longRunning, string $params, \Closure $seen, array $expected, object $answer, string $result): void
    {
        [$line, $calls, $answered] = Loop::run(static function () use ($method, $notification, $params, $answer): array {
            [$peer, $client] = Peer::forClient(
                static fn (ClientConnection $connection): RecordingClient => new RecordingClient($connection, [$method => $answer]),
            );
            $run = $peer->start();
            $peer->sendLine('{"jsonrpc":"2.0",'.($notification ? '' : '"id":7,').'"method":"'.$method.'","params":'.$params.'}');
            $line = $notification ? null : $peer->nextLine();
            $peer->closeInput(); // The end of the input lets the methods that are running finish.
            $run->await();

            // What was still answered once the connection has closed: nothing, a notification is never answered.
            return [$line, $client->calls, $peer->receiveLine()];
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
        yield 'session/update' => [
            SessionNotification::METHOD,
            true,
            false,
            '{"sessionId":"s1","update":{"sessionUpdate":"agent_message_chunk","content":{"type":"text","text":"Hello"}}}',
            static fn (SessionNotification $request): array => [$request->sessionId, $request->update::class, $request->update instanceof AgentMessageChunk ? $request->update->content::class : null, $request->update instanceof AgentMessageChunk && $request->update->content instanceof Text ? $request->update->content->text : null],
            ['s1', AgentMessageChunk::class, Text::class, 'Hello'],
            new \stdClass(),
            '',
        ];
        yield 'session/request_permission' => [
            RequestPermissionRequest::METHOD,
            false,
            true,
            '{"sessionId":"s1","toolCall":{"toolCallId":"t1","title":"ls"},"options":[{"optionId":"allow","name":"Allow","kind":"allow_once"},{"optionId":"deny","name":"Deny","kind":"reject_once"}]}',
            static fn (RequestPermissionRequest $request): array => [$request->sessionId, $request->toolCall->toolCallId, $request->toolCall->title, \count($request->options), $request->options[1]->kind],
            ['s1', 't1', 'ls', 2, PermissionOptionKind::RejectOnce],
            new RequestPermissionResponse(new Selected('allow')),
            '{"outcome":{"outcome":"selected","optionId":"allow"}}',
        ];
        yield 'fs/read_text_file' => [
            ReadTextFileRequest::METHOD,
            false,
            false,
            '{"sessionId":"s1","path":"/etc/hosts","line":3,"limit":10}',
            static fn (ReadTextFileRequest $request): array => [$request->sessionId, $request->path, $request->line, $request->limit],
            ['s1', '/etc/hosts', 3, 10],
            new ReadTextFileResponse('hello'),
            '{"content":"hello"}',
        ];
        yield 'fs/write_text_file' => [
            WriteTextFileRequest::METHOD,
            false,
            false,
            '{"sessionId":"s1","path":"/tmp/notes.txt","content":"x"}',
            static fn (WriteTextFileRequest $request): array => [$request->path, $request->content],
            ['/tmp/notes.txt', 'x'],
            new WriteTextFileResponse(),
            '{}',
        ];
        yield 'terminal/create' => [
            CreateTerminalRequest::METHOD,
            false,
            false,
            '{"sessionId":"s1","command":"ls","args":["-l"],"cwd":"/tmp","outputByteLimit":1024}',
            static fn (CreateTerminalRequest $request): array => [$request->command, $request->args, $request->cwd, $request->outputByteLimit],
            ['ls', ['-l'], '/tmp', 1024],
            new CreateTerminalResponse('t1'),
            '{"terminalId":"t1"}',
        ];
        yield 'terminal/output' => [
            TerminalOutputRequest::METHOD,
            false,
            false,
            '{"sessionId":"s1","terminalId":"t1"}',
            static fn (TerminalOutputRequest $request): array => [$request->terminalId],
            ['t1'],
            new TerminalOutputResponse('total 0', true),
            '{"output":"total 0","truncated":true}',
        ];
        yield 'terminal/wait_for_exit' => [
            WaitForTerminalExitRequest::METHOD,
            false,
            true,
            '{"sessionId":"s1","terminalId":"t1"}',
            static fn (WaitForTerminalExitRequest $request): array => [$request->terminalId],
            ['t1'],
            new WaitForTerminalExitResponse(exitCode: 0),
            '{"exitCode":0}',
        ];
        yield 'terminal/kill' => [
            KillTerminalRequest::METHOD,
            false,
            false,
            '{"sessionId":"s1","terminalId":"t1"}',
            static fn (KillTerminalRequest $request): array => [$request->terminalId],
            ['t1'],
            new KillTerminalResponse(),
            '{}',
        ];
        yield 'terminal/release' => [
            ReleaseTerminalRequest::METHOD,
            false,
            false,
            '{"sessionId":"s1","terminalId":"t1"}',
            static fn (ReleaseTerminalRequest $request): array => [$request->terminalId],
            ['t1'],
            new ReleaseTerminalResponse(),
            '{}',
        ];
        yield 'elicitation/create' => [
            CreateElicitationRequest::METHOD,
            false,
            true,
            '{"mode":"form","message":"Where do the notes go?","requestedSchema":{"type":"object","properties":{"path":{"type":"string","title":"Path"}},"required":["path"]},"sessionId":"s1"}',
            static fn (CreateElicitationRequest $request): ?array => $request instanceof Form ? [$request->message, $request->requestedSchema->required, $request->sessionId] : null,
            ['Where do the notes go?', ['path'], 's1'],
            new Accept(content: ['path' => '/tmp/notes.md']),
            '{"action":"accept","content":{"path":"/tmp/notes.md"}}',
        ];
        yield 'elicitation/complete' => [
            CompleteElicitationNotification::METHOD,
            true,
            false,
            '{"elicitationId":"e1"}',
            static fn (CompleteElicitationNotification $request): array => [$request->elicitationId],
            ['e1'],
            new \stdClass(),
            '',
        ];
    }

    #[DataProvider('optionalMethods')]
    public function testAMethodTheClientDoesNotImplementAnswersMethodNotFound(string $method, string $params): void
    {
        [$answers, $records] = self::ask(
            static fn (ClientConnection $connection): MinimalClient => new MinimalClient($connection),
            '{"jsonrpc":"2.0","id":7,"method":"'.$method.'","params":'.$params.'}',
        );

        $this->assertSame('{"jsonrpc":"2.0","id":7,"error":{"code":-32601,"message":"Method not found"}}', $answers);
        $this->assertSame([], $records);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function optionalMethods(): iterable
    {
        yield 'fs/read_text_file' => [ReadTextFileRequest::METHOD, '{"sessionId":"s1","path":"/etc/hosts"}'];

        yield 'fs/write_text_file' => [WriteTextFileRequest::METHOD, '{"sessionId":"s1","path":"/tmp/notes.txt","content":"x"}'];

        yield 'terminal/create' => [CreateTerminalRequest::METHOD, '{"sessionId":"s1","command":"ls"}'];

        yield 'terminal/output' => [TerminalOutputRequest::METHOD, '{"sessionId":"s1","terminalId":"t1"}'];

        yield 'terminal/wait_for_exit' => [WaitForTerminalExitRequest::METHOD, '{"sessionId":"s1","terminalId":"t1"}'];

        yield 'terminal/kill' => [KillTerminalRequest::METHOD, '{"sessionId":"s1","terminalId":"t1"}'];

        yield 'terminal/release' => [ReleaseTerminalRequest::METHOD, '{"sessionId":"s1","terminalId":"t1"}'];

        yield 'elicitation/create' => [CreateElicitationRequest::METHOD, '{"mode":"url","message":"Sign in","elicitationId":"e1","url":"https://example.com","sessionId":"s"}'];
    }

    public function testANotificationTheClientDoesNotImplementIsSimplyIgnored(): void
    {
        [$answers, $records] = self::ask(
            static fn (ClientConnection $connection): MinimalClient => new MinimalClient($connection),
            '{"jsonrpc":"2.0","method":"elicitation/complete","params":{"elicitationId":"e1"}}',
            0,
        );

        $this->assertNull($answers);
        $this->assertSame([], $records);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function invalidParams(): iterable
    {
        yield 'a value of the wrong type' => [
            ReadTextFileRequest::METHOD,
            '{"sessionId":"s1","path":42}',
            'ReadTextFileRequest.path must be a string.',
        ];

        yield 'a missing property' => [
            RequestPermissionRequest::METHOD,
            '{"sessionId":"s1"}',
            'RequestPermissionRequest.toolCall is required.',
        ];

        yield 'a value of the wrong type inside a variant' => [
            CreateElicitationRequest::METHOD,
            '{"mode":"form","message":5}',
            'Form.message must be a string.',
        ];

        yield 'a form elicitation with no scope' => [
            CreateElicitationRequest::METHOD,
            '{"mode":"form","message":"Sign in","requestedSchema":{"properties":{"name":{"type":"string"}},"required":["name"]}}',
            'Form needs a sessionId or a requestId.',
        ];

        yield 'a url elicitation with no scope' => [
            CreateElicitationRequest::METHOD,
            '{"mode":"url","message":"Sign in","elicitationId":"e1","url":"https://example.com"}',
            'Url needs a sessionId or a requestId.',
        ];

        yield 'an elicitation in a mode no variant knows, with no scope' => [
            CreateElicitationRequest::METHOD,
            '{"mode":"future_mode","message":"m"}',
            'CreateElicitationRequest needs a sessionId or a requestId.',
        ];

        yield 'an elicitation in a mode no variant knows, with a message of the wrong type' => [
            CreateElicitationRequest::METHOD,
            '{"mode":"future_mode","message":42,"sessionId":"s"}',
            'CreateElicitationRequest.message must be a string.',
        ];
    }

    #[DataProvider('invalidParams')]
    public function testParamsThatDoNotBuildTheRequestAnswerInvalidParamsWithTheReason(string $method, string $params, string $reason): void
    {
        [$answers, $records, $calls] = Loop::run(static function () use ($method, $params): array {
            $logger = new RecordingLogger();
            [$peer, $client] = Peer::forClient(
                static fn (ClientConnection $connection): RecordingClient => new RecordingClient($connection),
                $logger,
            );
            $run = $peer->start();
            $peer->sendLine('{"jsonrpc":"2.0","id":7,"method":"'.$method.'","params":'.$params.'}');
            $answers = $peer->nextLine();
            $peer->closeInput();
            $run->await();

            return [$answers, $logger->records, $client->calls];
        });

        $this->assertSame('{"jsonrpc":"2.0","id":7,"error":{"code":-32602,"message":"Invalid params","data":'.json_encode($reason).'}}', $answers);
        $this->assertSame([], $calls, 'The client is never asked.');
        $this->assertSame([], $records);
    }

    public function testAFailureOfAMethodIsLoggedAndAnsweredAsABareInternalError(): void
    {
        $failure = new \RuntimeException('The file system is unreachable.');
        [$answers, $records, $calls] = Loop::run(static function () use ($failure): array {
            $logger = new RecordingLogger();
            [$peer, $client] = Peer::forClient(
                static fn (ClientConnection $connection): RecordingClient => new RecordingClient($connection, [], [ReadTextFileRequest::METHOD => $failure]),
                $logger,
            );
            $run = $peer->start();
            $peer->sendLine('{"jsonrpc":"2.0","id":7,"method":"fs/read_text_file","params":{"sessionId":"s1","path":"/etc/hosts"}}');
            $answers = $peer->nextLine();
            $peer->closeInput();
            $run->await();

            return [$answers, $logger->records, $client->calls];
        });

        $this->assertSame('{"jsonrpc":"2.0","id":7,"error":{"code":-32603,"message":"Internal error"}}', $answers);
        $this->assertCount(1, $calls);
        $this->assertSame([
            [
                'level' => 'error',
                'message' => 'A handler failed: {reason}',
                'context' => ['method' => 'fs/read_text_file', 'reason' => 'The file system is unreachable.', 'exception' => $failure],
            ],
        ], $records);
    }

    public function testAMethodMayAnswerWithAJsonRpcError(): void
    {
        $failure = new JsonRpcException(new Error(ErrorCode::ResourceNotFound, 'Resource not found'));
        [$answers, $records, $calls] = Loop::run(static function () use ($failure): array {
            $logger = new RecordingLogger();
            [$peer, $client] = Peer::forClient(
                static fn (ClientConnection $connection): RecordingClient => new RecordingClient($connection, [], [ReadTextFileRequest::METHOD => $failure]),
                $logger,
            );
            $run = $peer->start();
            $peer->sendLine('{"jsonrpc":"2.0","id":7,"method":"fs/read_text_file","params":{"sessionId":"s1","path":"/etc/secrets"}}');
            $answers = $peer->nextLine();
            $peer->closeInput();
            $run->await();

            return [$answers, $logger->records, $client->calls];
        });

        $this->assertSame('{"jsonrpc":"2.0","id":7,"error":{"code":-32002,"message":"Resource not found"}}', $answers);
        $this->assertCount(1, $calls);
        $this->assertSame([], $records);
    }

    public function testACancelRequestReachesTheRunningPermissionRequest(): void
    {
        [$answers, $cancelledBefore, $cancelledAfter] = Loop::run(static function (): array {
            [$peer, $client] = Peer::forClient(static fn (ClientConnection $connection): WaitingClient => new WaitingClient($connection));
            $run = $peer->start();
            $peer->sendLine('{"jsonrpc":"2.0","id":3,"method":"session/request_permission","params":{"sessionId":"s1","toolCall":{"toolCallId":"t1"},"options":[{"optionId":"allow","name":"Allow","kind":"allow_once"}]}}');
            $client->waiting()->await();
            $cancelledBefore = $client->cancelled;
            $peer->sendLine('{"jsonrpc":"2.0","method":"$/cancel_request","params":{"requestId":3}}');
            $answers = $peer->nextLine();
            $peer->closeInput();
            $run->await();

            return [$answers, $cancelledBefore, $client->cancelled];
        });

        $this->assertFalse($cancelledBefore);
        $this->assertTrue($cancelledAfter);
        $this->assertSame('{"jsonrpc":"2.0","id":3,"result":{"outcome":{"outcome":"cancelled"}}}', $answers);
    }

    public function testACancelledTurnAnswersThePermissionRequestWaitingForTheUserAsCancelled(): void
    {
        [$lines, $cancelled] = Loop::run(static function (): array {
            [$peer, $client] = Peer::forClient(static fn (ClientConnection $connection): HesitatingClient => new HesitatingClient($connection));
            $run = $peer->start();
            $peer->sendLine(self::PERMISSION);
            $client->asked()->await();
            ($peer->client ?? throw new \LogicException('The peer holds no ClientConnection.'))->cancel(new CancelNotification('s1'));
            $lines = [$peer->nextLine(), $peer->nextLine()];
            $peer->closeInput();
            $run->await();

            return [$lines, $client->cancelled];
        });

        $this->assertSame([
            '{"jsonrpc":"2.0","method":"session/cancel","params":{"sessionId":"s1"}}',
            '{"jsonrpc":"2.0","id":3,"result":{"outcome":{"outcome":"cancelled"}}}',
        ], $lines, 'The turn is cancelled, and the permission request still pending in it is answered as the protocol requires, whatever the client would answer.');
        $this->assertTrue($cancelled, 'The cancellation reached the client, still waiting for the user.');
    }

    public function testAPermissionAskedForInATurnAlreadyCancelledIsAnsweredAsCancelledWithoutAskingTheUser(): void
    {
        [$answers, $calls] = Loop::run(static function (): array {
            [$peer, $client] = Peer::forClient(static fn (ClientConnection $connection): RecordingClient => new RecordingClient($connection, [RequestPermissionRequest::METHOD => new RequestPermissionResponse(new Selected('allow'))]));
            $run = $peer->start();
            ($peer->client ?? throw new \LogicException('The peer holds no ClientConnection.'))->cancel(new CancelNotification('s1'));
            $peer->sendLine(self::PERMISSION);
            $answers = [$peer->nextLine(), $peer->nextLine()];
            $peer->closeInput();
            $run->await();

            return [$answers, $client->calls];
        });

        $this->assertSame([
            '{"jsonrpc":"2.0","method":"session/cancel","params":{"sessionId":"s1"}}',
            '{"jsonrpc":"2.0","id":3,"result":{"outcome":{"outcome":"cancelled"}}}',
        ], $answers);
        $this->assertSame([], $calls, 'The client is not asked: the turn was over.');
    }

    public function testAPermissionRequestOfAnotherSessionIsNotTouchedByACancelledTurn(): void
    {
        [$answers, $calls] = Loop::run(static function (): array {
            [$peer, $client] = Peer::forClient(static fn (ClientConnection $connection): RecordingClient => new RecordingClient($connection, [RequestPermissionRequest::METHOD => new RequestPermissionResponse(new Selected('allow'))]));
            $run = $peer->start();
            ($peer->client ?? throw new \LogicException('The peer holds no ClientConnection.'))->cancel(new CancelNotification('s1'));
            $peer->sendLine(str_replace('"sessionId":"s1"', '"sessionId":"s2"', self::PERMISSION));
            $answers = [$peer->nextLine(), $peer->nextLine()];
            $peer->closeInput();
            $run->await();

            return [$answers, $client->calls];
        });

        $this->assertSame([
            '{"jsonrpc":"2.0","method":"session/cancel","params":{"sessionId":"s1"}}',
            '{"jsonrpc":"2.0","id":3,"result":{"outcome":{"outcome":"selected","optionId":"allow"}}}',
        ], $answers);
        $this->assertCount(1, $calls, 'The client is asked about the other session.');
    }

    public function testClosingTheConnectionCancelsTheRunningPermissionRequest(): void
    {
        $cancelled = Loop::run(static function (): bool {
            [$peer, $client] = Peer::forClient(static fn (ClientConnection $connection): WaitingClient => new WaitingClient($connection));
            $run = $peer->start();
            $peer->sendLine('{"jsonrpc":"2.0","id":3,"method":"session/request_permission","params":{"sessionId":"s1","toolCall":{"toolCallId":"t1"},"options":[{"optionId":"allow","name":"Allow","kind":"allow_once"}]}}');
            $client->waiting()->await();
            $peer->client?->close();
            $run->await();

            return $client->cancelled;
        });

        $this->assertTrue($cancelled);
    }

    public function testAMethodOutsideTheProtocolIsServedThroughTheConnectionUnderneath(): void
    {
        $answers = Loop::run(static function (): string {
            [$peer] = Peer::forClient(static fn (ClientConnection $connection): MinimalClient => new MinimalClient($connection));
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
     * Feeds one line to a client and returns the lines it answers, with what was logged.
     *
     * @param callable(ClientConnection): Client $client
     *
     * @return array{string|null, array<array{level: string, message: string, context: array<string, mixed>}>}
     */
    private static function ask(callable $client, string $input, int $expectedAnswers = 1): array
    {
        $logger = new RecordingLogger();
        $answers = Loop::run(static function () use ($client, $input, $expectedAnswers, $logger): ?string {
            [$peer] = Peer::forClient($client, $logger);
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
