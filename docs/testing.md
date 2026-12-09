# Testing an agent or a client

An agent and a client are plain classes bound to a connection over a transport, and a transport can be a pair of
in-memory pipes or three methods written by hand. So both are tested in-process, with PHPUnit, the SDK and amp:
the SDK ships no test helpers.

## An agent, tested as its client sees it

Bind the agent to an `AgentConnection` over in-memory pipes, with a client on the other side that keeps what it is
sent, and talk to it through that client's `ClientConnection` as a real client does.

<!-- sample: tests/Unit/Docs/TestingAnAgentTest.php -->
```php
<?php

namespace Ineersa\AcpSdk\Tests\Unit\Docs;

use Amp\ByteStream\Pipe;
use Amp\Cancellation;
use Ineersa\AcpSdk\Agent\Agent;
use Ineersa\AcpSdk\Agent\AgentConnection;
use Ineersa\AcpSdk\Agent\ProtocolVersion;
use Ineersa\AcpSdk\Client\Client;
use Ineersa\AcpSdk\Client\ClientConnection;
use Ineersa\AcpSdk\Schema\AgentCapabilities;
use Ineersa\AcpSdk\Schema\CancelNotification;
use Ineersa\AcpSdk\Schema\ClientCapabilities;
use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\InitializeRequest;
use Ineersa\AcpSdk\Schema\InitializeResponse;
use Ineersa\AcpSdk\Schema\NewSessionRequest;
use Ineersa\AcpSdk\Schema\NewSessionResponse;
use Ineersa\AcpSdk\Schema\PromptRequest;
use Ineersa\AcpSdk\Schema\PromptResponse;
use Ineersa\AcpSdk\Schema\RequestPermissionOutcome\Selected;
use Ineersa\AcpSdk\Schema\RequestPermissionRequest;
use Ineersa\AcpSdk\Schema\RequestPermissionResponse;
use Ineersa\AcpSdk\Schema\SessionNotification;
use Ineersa\AcpSdk\Schema\SessionUpdate;
use Ineersa\AcpSdk\Schema\SessionUpdate\AgentMessageChunk;
use Ineersa\AcpSdk\Schema\StopReason;
use Ineersa\AcpSdk\Transport\StreamTransport;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;

use function Amp\async;

/**
 * The agent under test: it answers with one text chunk and ends the turn. An agent gives four methods, at least.
 */
final class GreetingAgent extends Agent
{
    public function __construct(private readonly AgentConnection $connection)
    {
    }

    public function initialize(InitializeRequest $request): InitializeResponse
    {
        return new InitializeResponse(ProtocolVersion::negotiate($request->protocolVersion), new AgentCapabilities());
    }

    public function newSession(NewSessionRequest $request, Cancellation $cancellation): NewSessionResponse
    {
        return new NewSessionResponse(sessionId: 'sess_1');
    }

    public function prompt(PromptRequest $request, Cancellation $cancellation): PromptResponse
    {
        $this->connection->sessionUpdate(new SessionNotification(
            $request->sessionId,
            new AgentMessageChunk(new Text('Hello!')),
        ));

        return new PromptResponse(stopReason: StopReason::EndTurn);
    }

    public function cancel(CancelNotification $notification): void
    {
        // A turn of this agent ends at once: there is nothing to cancel.
    }
}

/**
 * A client that allows every tool call and keeps what the agent sends: enough to see an agent from the client's side.
 */
final class ListeningClient extends Client
{
    /** @var list<SessionUpdate> what the agent sent, in order */
    public array $updates = [];

    public function sessionUpdate(SessionNotification $notification): void
    {
        $this->updates[] = $notification->update;
    }

    public function requestPermission(RequestPermissionRequest $request, Cancellation $cancellation): RequestPermissionResponse
    {
        return new RequestPermissionResponse(new Selected($request->options[0]->optionId));
    }
}

/**
 * An agent tested in-process: bound to an AgentConnection over in-memory pipes, with a client on the other side. No
 * process is needed to test an agent's own code. The SDK ships no test helpers: PHPUnit, the SDK and amp are all this needs.
 */
final class TestingAnAgentTest extends TestCase
{
    public function testTheAgentGreetsAndEndsTheTurn(): void
    {
        // A test that waits on futures can hang when one side never answers. A timer that fails it keeps the suite
        // from hanging with it; unreferenced, it is not what keeps the event loop running.
        $watchdog = EventLoop::delay(10, static function (): void {
            throw new \RuntimeException('The agent did not answer within 10 seconds.');
        });
        EventLoop::unreference($watchdog);

        // Two connections over in-memory pipes, as the two ends of the agent's standard streams.
        $toAgent = new Pipe(1 << 20);
        $fromAgent = new Pipe(1 << 20);

        // The agent is built with the connection it calls the client through. The client here only listens.
        $client = new ListeningClient();
        $agentSide = new AgentConnection(
            static fn (AgentConnection $connection): Agent => new GreetingAgent($connection),
            new StreamTransport($toAgent->getSource(), $fromAgent->getSink()),
        );
        $clientSide = new ClientConnection(
            static fn (ClientConnection $connection): Client => $client,
            new StreamTransport($fromAgent->getSource(), $toAgent->getSink()),
        );

        // Each run() reads its side's input, in a fiber of its own. Each await() below runs the event loop until its
        // future is resolved.
        async($agentSide->run(...))->ignore();
        async($clientSide->run(...))->ignore();

        try {
            $initialized = $clientSide->initialize(new InitializeRequest(1, new ClientCapabilities()))->await();
            $response = $clientSide->prompt(new PromptRequest('sess_1', [new Text('Hi')]))->await();
        } finally {
            // However the test ends, both sides are closed, and the event loop has nothing left to run.
            $clientSide->close();
            $agentSide->close();
            EventLoop::cancel($watchdog);
        }

        $this->assertSame(1, $initialized->protocolVersion);
        $this->assertSame(StopReason::EndTurn, $response->stopReason);

        // What the agent streamed reached the client. A union is read by asking for its variant first.
        $update = $client->updates[0];
        $this->assertInstanceOf(AgentMessageChunk::class, $update);
        $this->assertInstanceOf(Text::class, $update->content);
        $this->assertSame('Hello!', $update->content->text);
    }
}
```

Three things keep it a test and not a hang:

- **The timer.** A test that waits on futures never returns when one side does not answer. The timer fails the test
  after ten seconds instead; unreferenced, it is not what keeps the event loop running, so it does not hold up a
  test that is done.
- **Closing both sides in `finally`.** However the test ends, each side is closed, and the event loop has nothing
  left to run once the test method returns.
- **Awaiting from the test method.** Each `await()` below runs the event loop until its future is resolved. PHPUnit
  runs a test method outside any fiber, so this is allowed; inside a fiber, `await()` suspends instead, as it does
  in the agent's and the client's methods.

To test an agent as the process a user starts, start it with `ProcessTransport::start([PHP_BINARY, ...])` and
speak to it through a `ClientConnection`, as this repository's own suite does (`tests/Support/ProcessTestCase.php`);
the program then needs an autoloader next to it, as any program does.

## A client, tested against lines written by hand

A transport is three methods. One whose peer says the lines written for it, and keeps what is sent to it, is all a
client needs to be tested without an agent.

<!-- sample: tests/Unit/Docs/TestingAClientTest.php -->
```php
<?php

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
```

- **One line per turn of the loop.** `receive()` gives a line, then waits a turn before the next. Given at once,
  an answer would arrive before the request it answers was sent, and be ignored.
- **The whole exchange is read back.** PHPUnit compares what the client printed with `expectOutputString()`, and
  `$transport->sent` holds the lines that went out: the methods, the ids the connection numbers its requests with,
  and the params.
- **The lines are the wire's.** Write them as the protocol writes them: a session update carries its update under
  `update`, an empty object is `{}`. A line that is not what the schema says is refused by the connection as invalid
  params, and the test fails without saying why.

## The tests of this repository

Every statement these pages make is held by a test, and each page names it. The suite is deterministic: no sleeps,
and what a process or a peer still has to write is waited for through futures and log records. The helpers it uses
are under `tests/Support/`:

- `tests/Support/Loop.php` runs a closure in the event loop and fails the test when the closure does not finish, or
  when it finished but left a transport, a stream or a process running that keeps the loop from coming to an end;
- `tests/Support/Peer.php` binds an agent or a client to a connection over in-memory pipes and plays the peer on the
  raw end;
- `tests/Support/MemoryTransport.php` is a transport whose peer sends fixed lines and whose output can be inspected.

And `tests/Unit/Docs/ExamplesTest.php` holds these pages to the samples they show: a sample shown is the file it
names, and what a page says a script prints is what it prints.
