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
use Amp\CancelledException;
use Ineersa\AcpSdk\Agent\AgentConnection;
use Ineersa\AcpSdk\Client\Client;
use Ineersa\AcpSdk\Client\ClientConnection;
use Ineersa\AcpSdk\Schema\CancelNotification;
use Ineersa\AcpSdk\Schema\ClientCapabilities;
use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\CreateElicitationRequest;
use Ineersa\AcpSdk\Schema\CreateElicitationRequest\Form;
use Ineersa\AcpSdk\Schema\CreateElicitationResponse;
use Ineersa\AcpSdk\Schema\CreateElicitationResponse\Accept;
use Ineersa\AcpSdk\Schema\CreateElicitationResponse\Cancel;
use Ineersa\AcpSdk\Schema\ElicitationCapabilities;
use Ineersa\AcpSdk\Schema\ElicitationFormCapabilities;
use Ineersa\AcpSdk\Schema\InitializeRequest;
use Ineersa\AcpSdk\Schema\NewSessionRequest;
use Ineersa\AcpSdk\Schema\PromptRequest;
use Ineersa\AcpSdk\Schema\PromptResponse;
use Ineersa\AcpSdk\Schema\RequestPermissionOutcome\Cancelled;
use Ineersa\AcpSdk\Schema\RequestPermissionOutcome\Selected;
use Ineersa\AcpSdk\Schema\RequestPermissionRequest;
use Ineersa\AcpSdk\Schema\RequestPermissionResponse;
use Ineersa\AcpSdk\Schema\SessionNotification;
use Ineersa\AcpSdk\Schema\SessionUpdate;
use Ineersa\AcpSdk\Schema\SessionUpdate\AgentMessageChunk;
use Ineersa\AcpSdk\Schema\SessionUpdate\ToolCallUpdate;
use Ineersa\AcpSdk\Schema\StopReason;
use Ineersa\AcpSdk\Schema\ToolCallStatus;
use Ineersa\AcpSdk\Tests\Support\Loop;
use Ineersa\AcpSdk\Tests\Support\Samples;
use Ineersa\AcpSdk\Transport\StreamTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function Amp\async;
use function Amp\delay;

/**
 * A client of these tests against the tour agent: it keeps what the agent sent, and the factory that builds it gives
 * it its connection, as a client that calls the agent needs it.
 */
abstract class TouringClient extends Client
{
    /** @var list<SessionUpdate> what the agent sent, in order */
    public array $updates = [];

    /** @var int the times the agent asked for a form */
    public int $formsAsked = 0;

    public ClientConnection $connection;

    /**
     * Called by the factory that builds the client for its connection.
     */
    public function bound(ClientConnection $connection): static
    {
        $this->connection = $connection;

        return $this;
    }

    public function requestPermission(RequestPermissionRequest $request, Cancellation $cancellation): RequestPermissionResponse
    {
        return new RequestPermissionResponse(new Cancelled());
    }

    public function sessionUpdate(SessionNotification $notification): void
    {
        $this->updates[] = $notification->update;
    }

    /**
     * The texts the agent said, in order.
     *
     * @return list<string>
     */
    public function said(): array
    {
        $texts = [];
        foreach ($this->updates as $update) {
            if ($update instanceof AgentMessageChunk && $update->content instanceof Text) {
                $texts[] = $update->content->text;
            }
        }

        return $texts;
    }

    /**
     * The statuses of the tool calls the agent reported, in order, as the wire writes them.
     *
     * @return list<string>
     */
    public function toolCallStatuses(): array
    {
        $statuses = [];
        foreach ($this->updates as $update) {
            if ($update instanceof ToolCallUpdate && $update->status instanceof ToolCallStatus) {
                $statuses[] = $update->status->value;
            }
        }

        return $statuses;
    }

    /**
     * Cancels the turn of the session a form was asked for: the connection writes session/cancel.
     */
    protected function cancelTurnOf(CreateElicitationRequest $request): void
    {
        // Each variant carries the session, but the type given here is the union's: ask for the variant first.
        if (!$request instanceof Form || !\is_string($request->sessionId)) {
            throw new \LogicException('The form arrived without its session.');
        }

        $this->connection->cancel(new CancelNotification($request->sessionId));
    }
}

/**
 * Picks the option that rejects the tool call once.
 */
final class RejectingClient extends TouringClient
{
    public function requestPermission(RequestPermissionRequest $request, Cancellation $cancellation): RequestPermissionResponse
    {
        return new RequestPermissionResponse(new Selected('reject'));
    }

    public function createElicitation(CreateElicitationRequest $request, Cancellation $cancellation): CreateElicitationResponse
    {
        return new Cancel();
    }
}

/**
 * Cancels the turn as soon as it is asked, for a tool call or for a form, then waits for the user as a client does.
 */
final class CancellingOnTheQuestionClient extends TouringClient
{
    public function requestPermission(RequestPermissionRequest $request, Cancellation $cancellation): RequestPermissionResponse
    {
        $this->connection->cancel(new CancelNotification($request->sessionId));

        try {
            delay(60, cancellation: $cancellation);
        } catch (CancelledException) {
            // The agent gave the request up: it is answered as cancelled, which nobody is waiting for any more.
            return new RequestPermissionResponse(new Cancelled());
        }

        return new RequestPermissionResponse(new Selected('allow'));
    }

    public function createElicitation(CreateElicitationRequest $request, Cancellation $cancellation): CreateElicitationResponse
    {
        $this->cancelTurnOf($request);

        try {
            delay(60, cancellation: $cancellation);
        } catch (CancelledException) {
            // The agent gave the request up: it is answered as cancelled, which nobody is waiting for any more.
            return new Cancel();
        }

        return new Accept(content: ['name' => 'Ada']);
    }
}

/**
 * Shows any form it is asked for, whether it said it could or not.
 */
final class ShowingAnyFormClient extends TouringClient
{
    public function createElicitation(CreateElicitationRequest $request, Cancellation $cancellation): CreateElicitationResponse
    {
        ++$this->formsAsked;

        return new Accept(content: ['name' => 'Ada']);
    }
}

/**
 * The tour agent, run in-process against clients that answer as a user might: one that rejects the tool call, one
 * that cancels the turn while it is asked for something, and one that never said it shows forms. The tour client decides
 * alone, so its own transcript cannot show these; they are the rules the protocol and the agent page state.
 */
final class TourTest extends TestCase
{
    public function testTheTourClientAdvertisesTheFormElicitation(): void
    {
        self::load();

        // The protocol forbids an agent from asking for a mode the client did not advertise, so a client that shows
        // forms says so at initialize.
        $elicitation = \TourClient::capabilities()->elicitation;

        $this->assertInstanceOf(ElicitationCapabilities::class, $elicitation);
        $this->assertInstanceOf(ElicitationFormCapabilities::class, $elicitation->form);
    }

    public function testAToolCallTheUserRejectsIsNotRun(): void
    {
        $client = new RejectingClient();

        [$answer] = self::tour($client, self::formCapable(), ['permission']);

        // The outcome is whichever option the user picked: only the one that allows runs the tool call.
        $this->assertSame(['pending', 'failed'], $client->toolCallStatuses());
        $this->assertNotContains('The directory holds one file: README.md.', $client->said());
        $this->assertContains('The tool call was not allowed, so it did not run.', $client->said());
        $this->assertSame(StopReason::EndTurn, $answer->stopReason);
    }

    public function testAPermissionAnsweredAsCancelledEndsTheTurnAsCancelled(): void
    {
        // This client answers a permission as cancelled, as the SDK does for one pending in a turn that was cancelled.
        $client = new ShowingAnyFormClient();

        [$answer] = self::tour($client, self::formCapable(), ['permission']);

        // A client cancels its turn before it writes session/cancel, and what is pending is answered with the
        // "cancelled" outcome: that answer can reach the agent first, and the turn ends as cancelled either way.
        $this->assertSame(StopReason::Cancelled, $answer->stopReason);
        $this->assertNotContains('The tool call was not allowed, so it did not run.', $client->said());
    }

    #[DataProvider('questionsATurnCanWaitAt')]
    public function testATurnCancelledWhileItWaitsForTheClientEndsAsCancelled(string $prompt, string $notSaid): void
    {
        $client = new CancellingOnTheQuestionClient();

        [$answer] = self::tour($client, self::formCapable(), [$prompt]);

        // The agent page says a turn cancelled by the user ends with the stop reason "cancelled", and that is so
        // wherever the turn was waiting when the cancellation came: for the client to allow a tool call, and for
        // the client to answer a form.
        $this->assertSame(StopReason::Cancelled, $answer->stopReason);
        $this->assertNotContains($notSaid, $client->said());
    }

    /**
     * @return \Generator<string, array{string, string}>
     */
    public static function questionsATurnCanWaitAt(): \Generator
    {
        yield 'for the client to allow a tool call' => ['permission', 'The tool call was not allowed, so it did not run.'];

        yield 'for the client to answer a form' => ['elicitation', 'Hello, Ada!'];
    }

    #[DataProvider('clientsThatDidNotAdvertiseForms')]
    public function testAFormIsNotAskedForWhenTheClientDidNotAdvertiseIt(ClientCapabilities $capabilities): void
    {
        $client = new ShowingAnyFormClient();

        [$answer] = self::tour($client, $capabilities, ['elicitation']);

        // "Agents MUST NOT request a mode the Client has not advertised": a form that is omitted, or written as null,
        // is not advertised.
        $this->assertSame(0, $client->formsAsked);
        $this->assertSame(StopReason::EndTurn, $answer->stopReason);
        $this->assertContains('This client does not show forms, so I cannot ask who is here.', $client->said());
    }

    /**
     * @return \Generator<string, array{ClientCapabilities}>
     */
    public static function clientsThatDidNotAdvertiseForms(): \Generator
    {
        yield 'no elicitation at all' => [new ClientCapabilities()];

        // A null the client wrote is kept as the marker, not read as absent: ask for what the property holds.
        yield 'a form written as null' => [ClientCapabilities::fromArray(['elicitation' => ['form' => null]])];
    }

    /**
     * A client that said it shows forms.
     */
    private static function formCapable(): ClientCapabilities
    {
        return new ClientCapabilities(elicitation: new ElicitationCapabilities(form: new ElicitationFormCapabilities()));
    }

    private static function load(): void
    {
        require_once Samples::ROOT.'/docs/examples/TourClient.php';
        require_once Samples::ROOT.'/docs/examples/TourAgent.php';
    }

    /**
     * Runs the tour agent in-process against the client, for turns of the texts given.
     *
     * @param list<string> $prompts the text of each turn, in order
     *
     * @return list<PromptResponse> what each turn answered
     */
    private static function tour(TouringClient $client, ClientCapabilities $capabilities, array $prompts): array
    {
        self::load();

        return Loop::run(static function () use ($client, $capabilities, $prompts): array {
            // Two connections over in-memory pipes, as the two ends of the agent's standard streams.
            $toAgent = new Pipe(1 << 20);
            $fromAgent = new Pipe(1 << 20);
            $agentSide = new AgentConnection(
                static fn (AgentConnection $connection): \TourAgent => new \TourAgent($connection),
                new StreamTransport($toAgent->getSource(), $fromAgent->getSink()),
            );
            $clientSide = new ClientConnection(
                static fn (ClientConnection $connection): Client => $client->bound($connection),
                new StreamTransport($fromAgent->getSource(), $toAgent->getSink()),
            );

            async($agentSide->run(...))->ignore();
            async($clientSide->run(...))->ignore();

            try {
                $clientSide->initialize(new InitializeRequest(1, $capabilities))->await();
                $session = $clientSide->newSession(new NewSessionRequest(cwd: '/', mcpServers: []))->await();

                $answers = [];
                foreach ($prompts as $prompt) {
                    $answers[] = $clientSide->prompt(new PromptRequest($session->sessionId, [new Text($prompt)]))->await();
                }

                return $answers;
            } finally {
                // However the turn ends, both sides are closed, and the event loop has nothing left to run.
                $clientSide->close();
                $agentSide->close();
            }
        });
    }
}
