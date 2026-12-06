<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\Agent;

use Amp\CancelledException;
use Amp\DeferredCancellation;
use Amp\Future;
use Ineersa\AcpSdk\Agent\AgentConnection;
use Ineersa\AcpSdk\JsonRpc\ConnectionClosedException;
use Ineersa\AcpSdk\JsonRpc\JsonRpcException;
use Ineersa\AcpSdk\Schema\CompleteElicitationNotification;
use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\CreateElicitationRequest\Url;
use Ineersa\AcpSdk\Schema\CreateElicitationResponse\Accept;
use Ineersa\AcpSdk\Schema\CreateTerminalRequest;
use Ineersa\AcpSdk\Schema\CreateTerminalResponse;
use Ineersa\AcpSdk\Schema\ErrorCode;
use Ineersa\AcpSdk\Schema\KillTerminalRequest;
use Ineersa\AcpSdk\Schema\KillTerminalResponse;
use Ineersa\AcpSdk\Schema\PermissionOption;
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
use Ineersa\AcpSdk\Schema\ToolCallUpdate;
use Ineersa\AcpSdk\Schema\WaitForTerminalExitRequest;
use Ineersa\AcpSdk\Schema\WaitForTerminalExitResponse;
use Ineersa\AcpSdk\Schema\WriteTextFileRequest;
use Ineersa\AcpSdk\Schema\WriteTextFileResponse;
use Ineersa\AcpSdk\Tests\Support\Loop;
use Ineersa\AcpSdk\Tests\Support\Peer;
use Ineersa\AcpSdk\Tests\Support\RecordingAgent;
use Ineersa\AcpSdk\Transport\Transport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The calls the agent can make to the client send the wire form of their DTOs and build the typed answers.
 */
final class AgentCallsTest extends TestCase
{
    /**
     * @param \Closure     $call     what the agent does with its connection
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
        $read = static fn (AgentConnection $connection): Future => $connection->readTextFile(new ReadTextFileRequest('s1', '/etc/hosts', line: 3, limit: 10));

        yield 'session/update' => [
            static function (AgentConnection $connection): void {
                $connection->sessionUpdate(new SessionNotification('s1', new AgentMessageChunk(new Text('Hello'))));
            },
            '{"jsonrpc":"2.0","method":"session/update","params":{"sessionId":"s1","update":{"sessionUpdate":"agent_message_chunk","content":{"type":"text","text":"Hello"}}}}',
            null,
            $nothing,
            [null],
        ];
        yield 'elicitation/complete' => [
            static function (AgentConnection $connection): void {
                $connection->completeElicitation(new CompleteElicitationNotification('e1'));
            },
            '{"jsonrpc":"2.0","method":"elicitation/complete","params":{"elicitationId":"e1"}}',
            null,
            $nothing,
            [null],
        ];
        yield 'session/request_permission' => [
            static fn (AgentConnection $connection): Future => $connection->requestPermission(new RequestPermissionRequest(
                's1',
                new ToolCallUpdate(toolCallId: 't1', title: 'ls'),
                [new PermissionOption('allow', 'Allow', PermissionOptionKind::AllowOnce)],
            )),
            '{"jsonrpc":"2.0","id":1,"method":"session/request_permission","params":{"sessionId":"s1","toolCall":{"toolCallId":"t1","title":"ls"},"options":[{"optionId":"allow","name":"Allow","kind":"allow_once"}]}}',
            '{"jsonrpc":"2.0","id":1,"result":{"outcome":{"outcome":"selected","optionId":"allow"}}}',
            static fn (mixed $value): array => [
                $value instanceof RequestPermissionResponse && $value->outcome instanceof Selected ? $value->outcome->optionId : null,
            ],
            ['allow'],
        ];
        yield 'fs/read_text_file' => [
            $read,
            '{"jsonrpc":"2.0","id":1,"method":"fs/read_text_file","params":{"sessionId":"s1","path":"/etc/hosts","line":3,"limit":10}}',
            '{"jsonrpc":"2.0","id":1,"result":{"content":"hello"}}',
            static fn (mixed $value): array => [$value instanceof ReadTextFileResponse ? $value->content : null],
            ['hello'],
        ];
        yield 'fs/write_text_file' => [
            static fn (AgentConnection $connection): Future => $connection->writeTextFile(new WriteTextFileRequest('s1', '/tmp/notes.txt', 'x')),
            '{"jsonrpc":"2.0","id":1,"method":"fs/write_text_file","params":{"sessionId":"s1","path":"/tmp/notes.txt","content":"x"}}',
            '{"jsonrpc":"2.0","id":1,"result":{}}',
            $class,
            [WriteTextFileResponse::class],
        ];
        yield 'terminal/create' => [
            static fn (AgentConnection $connection): Future => $connection->createTerminal(
                new CreateTerminalRequest('s1', 'ls', args: ['-l'], cwd: '/tmp'),
            ),
            '{"jsonrpc":"2.0","id":1,"method":"terminal/create","params":{"sessionId":"s1","command":"ls","args":["-l"],"cwd":"/tmp"}}',
            '{"jsonrpc":"2.0","id":1,"result":{"terminalId":"t1"}}',
            $class,
            [CreateTerminalResponse::class],
        ];
        yield 'terminal/output' => [
            static fn (AgentConnection $connection): Future => $connection->terminalOutput(new TerminalOutputRequest('s1', 't1')),
            '{"jsonrpc":"2.0","id":1,"method":"terminal/output","params":{"sessionId":"s1","terminalId":"t1"}}',
            '{"jsonrpc":"2.0","id":1,"result":{"output":"total 0","truncated":true}}',
            static fn (mixed $value): array => $value instanceof TerminalOutputResponse ? [$value->output, $value->truncated] : [null],
            ['total 0', true],
        ];
        yield 'terminal/wait_for_exit' => [
            static fn (AgentConnection $connection): Future => $connection->waitForTerminalExit(new WaitForTerminalExitRequest('s1', 't1')),
            '{"jsonrpc":"2.0","id":1,"method":"terminal/wait_for_exit","params":{"sessionId":"s1","terminalId":"t1"}}',
            '{"jsonrpc":"2.0","id":1,"result":{"exitCode":0}}',
            $class,
            [WaitForTerminalExitResponse::class],
        ];
        yield 'terminal/kill' => [
            static fn (AgentConnection $connection): Future => $connection->killTerminal(new KillTerminalRequest('s1', 't1')),
            '{"jsonrpc":"2.0","id":1,"method":"terminal/kill","params":{"sessionId":"s1","terminalId":"t1"}}',
            '{"jsonrpc":"2.0","id":1,"result":{}}',
            $class,
            [KillTerminalResponse::class],
        ];
        yield 'terminal/release' => [
            static fn (AgentConnection $connection): Future => $connection->releaseTerminal(new ReleaseTerminalRequest('s1', 't1')),
            '{"jsonrpc":"2.0","id":1,"method":"terminal/release","params":{"sessionId":"s1","terminalId":"t1"}}',
            '{"jsonrpc":"2.0","id":1,"result":{}}',
            $class,
            [ReleaseTerminalResponse::class],
        ];
        yield 'elicitation/create' => [
            static fn (AgentConnection $connection): Future => $connection->createElicitation(
                new Url(message: 'Open this page', elicitationId: 'e1', url: 'https://example.com'),
            ),
            '{"jsonrpc":"2.0","id":1,"method":"elicitation/create","params":{"mode":"url","message":"Open this page","elicitationId":"e1","url":"https://example.com"}}',
            '{"jsonrpc":"2.0","id":1,"result":{"action":"accept"}}',
            $class,
            [Accept::class],
        ];
    }

    public function testAnErrorAnswerFailsTheCallWithItsError(): void
    {
        $failure = self::failureOf(
            static fn (AgentConnection $connection): Future => $connection->readTextFile(new ReadTextFileRequest('s1', '/secret')),
            '{"jsonrpc":"2.0","id":1,"error":{"code":-32002,"message":"No such session"}}',
        );

        $this->assertInstanceOf(JsonRpcException::class, $failure);
        $this->assertSame(ErrorCode::ResourceNotFound, $failure->error->code);
        $this->assertSame('No such session', $failure->error->message);
    }

    public function testAnAnswerThatDoesNotBuildTheResponseFailsTheCall(): void
    {
        $failure = self::failureOf(
            static fn (AgentConnection $connection): Future => $connection->readTextFile(new ReadTextFileRequest('s1', '/etc/hosts')),
            '{"jsonrpc":"2.0","id":1,"result":{"content":5}}',
        );

        $this->assertInstanceOf(\InvalidArgumentException::class, $failure);
        $this->assertSame('ReadTextFileResponse.content must be a string.', $failure->getMessage());
    }

    public function testAnAnswerThatIsNotAnObjectFailsTheCall(): void
    {
        $failure = self::failureOf(
            static fn (AgentConnection $connection): Future => $connection->readTextFile(new ReadTextFileRequest('s1', '/etc/hosts')),
            '{"jsonrpc":"2.0","id":1,"result":"text"}',
        );

        $this->assertInstanceOf(\InvalidArgumentException::class, $failure);
        $this->assertSame('The result of fs/read_text_file must be an object.', $failure->getMessage());
    }

    public function testAnAnswerThatIsAJsonArrayFailsTheCall(): void
    {
        $failure = self::failureOf(
            static fn (AgentConnection $connection): Future => $connection->readTextFile(new ReadTextFileRequest('s1', '/etc/hosts')),
            '{"jsonrpc":"2.0","id":1,"result":["content"]}',
        );

        $this->assertInstanceOf(\InvalidArgumentException::class, $failure);
        $this->assertSame('The result of fs/read_text_file must be an object.', $failure->getMessage());
    }

    public function testCancellingACallSendsACancelRequestAndFailsTheCall(): void
    {
        [$line, $failure] = Loop::run(static function (): array {
            [$peer, $connection] = self::connection();
            $run = $peer->start();
            $canceller = new DeferredCancellation();
            $future = $connection->readTextFile(new ReadTextFileRequest('s1', '/etc/hosts'), $canceller->getCancellation());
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
                $connection->readTextFile(new ReadTextFileRequest('s1', '/etc/hosts'));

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
     * @param \Closure(AgentConnection): Future<mixed> $call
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
     * @return array{Peer, AgentConnection}
     */
    private static function connection(): array
    {
        $peer = new Peer(
            static fn (Transport $transport): AgentConnection => new AgentConnection(
                static fn (AgentConnection $connection): RecordingAgent => new RecordingAgent($connection),
                $transport,
            ),
        );
        $connection = $peer->agent ?? throw new \LogicException('The peer holds no AgentConnection.');

        return [$peer, $connection];
    }
}
