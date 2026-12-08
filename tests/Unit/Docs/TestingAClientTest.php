<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\Docs;

use Amp\Cancellation;
use Ineersa\AcpSdk\Client\Client;
use Ineersa\AcpSdk\Client\ClientConnection;
use Ineersa\AcpSdk\Schema\ClientCapabilities;
use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\InitializeRequest;
use Ineersa\AcpSdk\Schema\NewSessionRequest;
use Ineersa\AcpSdk\Schema\PromptRequest;
use Ineersa\AcpSdk\Schema\RequestPermissionOutcome\Selected;
use Ineersa\AcpSdk\Schema\RequestPermissionRequest;
use Ineersa\AcpSdk\Schema\RequestPermissionResponse;
use Ineersa\AcpSdk\Schema\SessionNotification;
use Ineersa\AcpSdk\Schema\SessionUpdate\AgentMessageChunk;
use Ineersa\AcpSdk\Schema\StopReason;
use Ineersa\AcpSdk\Transport\Transport;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;

use function Amp\async;
use function Amp\delay;

/**
 * The client under test: it prints the text the agent streams, and allows every tool call.
 */
final class PrintingClient extends Client
{
    public function sessionUpdate(SessionNotification $notification): void
    {
        $update = $notification->update;
        if ($update instanceof AgentMessageChunk && $update->content instanceof Text) {
            echo $update->content->text, \PHP_EOL;
        }
    }

    public function requestPermission(RequestPermissionRequest $request, Cancellation $cancellation): RequestPermissionResponse
    {
        return new RequestPermissionResponse(new Selected($request->options[0]->optionId));
    }
}

/**
 * A transport in place of an agent: its peer says the lines written for it, and what is sent to it is kept to be read.
 * It is all the SDK needs of a transport: three methods.
 */
final class ScriptedTransport implements Transport
{
    /** @var list<string> what the agent still has to say, one message per line */
    private array $lines;

    /** @var list<string> what was sent to it, one message per entry */
    public array $sent = [];

    /**
     * @param list<string> $lines what the agent says, in order
     */
    public function __construct(array $lines)
    {
        $this->lines = $lines;
    }

    public function receive(): ?string
    {
        // One line per turn of the event loop, as an agent that answers only what it was asked so far. Given at
        // once, an answer would arrive before the request it answers was sent, and be ignored.
        delay(0);

        return array_shift($this->lines);
    }

    public function send(string $message): void
    {
        $this->sent[] = $message;
    }

    public function close(): void
    {
    }
}

/**
 * A client tested without an agent: the lines of one are written by hand. The SDK ships no test helpers: PHPUnit,
 * the SDK and amp are all this needs.
 */
final class TestingAClientTest extends TestCase
{
    public function testTheClientPrintsWhatTheAgentStreamsAndSendsWhatTheProtocolSays(): void
    {
        // A test that waits on futures can hang when a line is missing. A timer that fails it keeps the suite from
        // hanging with it; unreferenced, it is not what keeps the event loop running.
        $watchdog = EventLoop::delay(10, static function (): void {
            throw new \RuntimeException('The connection did not answer within 10 seconds.');
        });
        EventLoop::unreference($watchdog);

        // What the agent answers, in the order of the calls: the ids are the ones the connection numbers its requests with, from 1.
        $transport = new ScriptedTransport([
            '{"jsonrpc":"2.0","id":1,"result":{"protocolVersion":1,"agentCapabilities":{}}}',
            '{"jsonrpc":"2.0","id":2,"result":{"sessionId":"sess_1"}}',
            '{"jsonrpc":"2.0","method":"session/update","params":{"sessionId":"sess_1","update":{"sessionUpdate":"agent_message_chunk","content":{"type":"text","text":"Hi"}}}}',
            '{"jsonrpc":"2.0","id":3,"result":{"stopReason":"end_turn"}}',
        ]);

        $connection = new ClientConnection(
            static fn (): Client => new PrintingClient(),
            $transport,
        );

        // run() reads what the agent writes, in a fiber of its own. Each await() below runs the event loop until
        // its future is resolved.
        async($connection->run(...))->ignore();

        try {
            $connection->initialize(new InitializeRequest(1, new ClientCapabilities()))->await();
            $session = $connection->newSession(new NewSessionRequest(cwd: sys_get_temp_dir(), mcpServers: []))->await();
            $stopped = $connection->prompt(new PromptRequest($session->sessionId, [new Text('Hi')]))->await();
        } finally {
            EventLoop::cancel($watchdog);
        }

        // The turn ended by itself, and what the agent streamed reached the client: PHPUnit compares what it printed.
        $this->expectOutputString('Hi'.\PHP_EOL);
        $this->assertSame(StopReason::EndTurn, $stopped->stopReason);

        // Three requests went out, numbered from 1, and the prompt carried the text as a content block.
        $sent = array_map(static fn (string $line): array => (array) json_decode($line, true, flags: \JSON_THROW_ON_ERROR), $transport->sent);
        $this->assertSame(['initialize', 'session/new', 'session/prompt'], array_column($sent, 'method'));
        $this->assertSame([1, 2, 3], array_column($sent, 'id'));
        $this->assertSame('{"sessionId":"sess_1","prompt":[{"type":"text","text":"Hi"}]}', json_encode($sent[2]['params']));
    }
}
