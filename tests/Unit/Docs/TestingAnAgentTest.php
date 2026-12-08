<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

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
