<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\Client;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\DeferredCancellation;
use Ineersa\AcpSdk\Agent\AgentConnection;
use Ineersa\AcpSdk\Client\ClientConnection;
use Ineersa\AcpSdk\JsonRpc\JsonRpcException;
use Ineersa\AcpSdk\Schema\CancelNotification;
use Ineersa\AcpSdk\Schema\ClientCapabilities;
use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\CreateElicitationRequest;
use Ineersa\AcpSdk\Schema\CreateElicitationRequest\Form;
use Ineersa\AcpSdk\Schema\CreateElicitationResponse\Accept;
use Ineersa\AcpSdk\Schema\ElicitationCapabilities;
use Ineersa\AcpSdk\Schema\ElicitationFormCapabilities;
use Ineersa\AcpSdk\Schema\ErrorCode;
use Ineersa\AcpSdk\Schema\InitializeRequest;
use Ineersa\AcpSdk\Schema\NewSessionRequest;
use Ineersa\AcpSdk\Schema\PromptRequest;
use Ineersa\AcpSdk\Schema\RequestPermissionRequest;
use Ineersa\AcpSdk\Schema\SessionUpdate\AgentMessageChunk;
use Ineersa\AcpSdk\Schema\StopReason;
use Ineersa\AcpSdk\Tests\Support\AgentClientPair;
use Ineersa\AcpSdk\Tests\Support\AskingAgent;
use Ineersa\AcpSdk\Tests\Support\ElicitingAgent;
use Ineersa\AcpSdk\Tests\Support\HesitatingClient;
use Ineersa\AcpSdk\Tests\Support\InterruptedAgent;
use Ineersa\AcpSdk\Tests\Support\Loop;
use Ineersa\AcpSdk\Tests\Support\MinimalAgent;
use Ineersa\AcpSdk\Tests\Support\MinimalClient;
use Ineersa\AcpSdk\Tests\Support\RecordingClient;
use Ineersa\AcpSdk\Tests\Support\WaitingAgent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A client talks to an agent through the typed connections of both sides, here over in-memory pipes.
 */
final class AgentAndClientTest extends TestCase
{
    public function testAClientRunsAPromptTurnAgainstAnAgentFromInitializeToClose(): void
    {
        [$negotiated, $sessionId, $stopReason, $chosen, $update, $toolCall, $ended] = Loop::run(static function (): array {
            [$pair, $agent, $client] = AgentClientPair::create(
                static fn (AgentConnection $connection): AskingAgent => new AskingAgent($connection),
                static fn (ClientConnection $connection): MinimalClient => new MinimalClient($connection),
            );
            [$agentRun, $clientRun] = $pair->start();

            $initialized = $pair->clientConnection->initialize(new InitializeRequest(7, new ClientCapabilities()))->await();
            $session = $pair->clientConnection->newSession(new NewSessionRequest('/tmp/project', []))->await();
            $response = $pair->clientConnection->prompt(new PromptRequest($session->sessionId, [new Text('list the files')]))->await();

            $pair->close();

            $update = ($client->updates[0] ?? null)?->update;
            $permission = $client->permissions[0] ?? null;

            return [
                $initialized->protocolVersion,
                $session->sessionId,
                $response->stopReason,
                $agent->chosen,
                $update instanceof AgentMessageChunk && $update->content instanceof Text ? $update->content->text : null,
                $permission instanceof RequestPermissionRequest ? $permission->toolCall->toolCallId : null,
                [$agentRun->await(), $clientRun->await()],
            ];
        });

        $this->assertSame(1, $negotiated, 'The agent negotiated the version down to the one it supports.');
        $this->assertSame('s1', $sessionId);
        $this->assertSame(StopReason::EndTurn, $stopReason);
        $this->assertSame('Shall I list the files?', $update, 'The client received the progress of the turn.');
        $this->assertSame('t1', $toolCall, 'The client was asked about the tool call.');
        $this->assertSame('allow', $chosen, 'The answer of the client reached the agent.');
        $this->assertSame([null, null], $ended, 'Closing the pair ends the run of both sides.');
    }

    public function testAClientEndsATurnWithACancelNotification(): void
    {
        [$stopReason, $cancelRequested, $ended] = Loop::run(static function (): array {
            [$pair, $agent] = AgentClientPair::create(
                static fn (AgentConnection $connection): InterruptedAgent => new InterruptedAgent($connection),
                static fn (ClientConnection $connection): MinimalClient => new MinimalClient($connection),
            );
            [$agentRun, $clientRun] = $pair->start();
            $pair->clientConnection->initialize(new InitializeRequest(1, new ClientCapabilities()))->await();

            $turn = $pair->clientConnection->prompt(new PromptRequest('s1', [new Text('wait')]));
            $agent->started()->await();
            $pair->clientConnection->cancel(new CancelNotification('s1'));
            $response = $turn->await();
            $pair->close();

            return [$response->stopReason, $agent->cancelRequested(), [$agentRun->await(), $clientRun->await()]];
        });

        $this->assertTrue($cancelRequested, 'The notification reached the cancel() of the agent.');
        $this->assertSame(StopReason::Cancelled, $stopReason, 'The turn ended the way the agent reports a cancelled turn.');
        $this->assertSame([null, null], $ended);
    }

    public function testAClientCancelsAPromptThroughTheCancellationOfItsCall(): void
    {
        [$cancelled, $endedByCancellation, $ended] = Loop::run(static function (): array {
            [$pair, $agent] = AgentClientPair::create(
                static fn (AgentConnection $connection): WaitingAgent => new WaitingAgent($connection),
                static fn (ClientConnection $connection): MinimalClient => new MinimalClient($connection),
            );
            [$agentRun, $clientRun] = $pair->start();
            $pair->clientConnection->initialize(new InitializeRequest(1, new ClientCapabilities()))->await();

            $canceller = new DeferredCancellation();
            $turn = $pair->clientConnection->prompt(new PromptRequest('s1', [new Text('wait')]), $canceller->getCancellation());
            $agent->started()->await();
            $canceller->cancel();

            try {
                $turn->await();
                $cancelled = false;
            } catch (CancelledException) {
                $cancelled = true;
            }

            // The prompt of the agent is still running: it ends through its own cancellation, which the
            // $/cancel_request of the client requests.
            $agent->finished()->await();
            $pair->close();

            return [$cancelled, $agent->cancelled, [$agentRun->await(), $clientRun->await()]];
        });

        $this->assertTrue($cancelled, 'The call fails with a CancelledException.');
        $this->assertTrue($endedByCancellation, 'The prompt of the agent ended through its cancellation.');
        $this->assertSame([null, null], $ended);
    }

    public function testAClientCancellingATurnWhileTheAgentWaitsForAPermissionEndsItAsCancelled(): void
    {
        [$stopReason, $chosen, $cancelled, $asked, $nextStopReason, $nextChosen, $ended] = Loop::run(static function (): array {
            [$pair, $agent, $client] = AgentClientPair::create(
                static fn (AgentConnection $connection): AskingAgent => new AskingAgent($connection),
                static fn (ClientConnection $connection): HesitatingClient => new HesitatingClient($connection),
            );
            [$agentRun, $clientRun] = $pair->start();
            $pair->clientConnection->initialize(new InitializeRequest(1, new ClientCapabilities()))->await();

            // The agent waits for the user, who does not answer: the client cancels the turn.
            $turn = $pair->clientConnection->prompt(new PromptRequest('s1', [new Text('list the files')]));
            $client->asked()->await();
            $pair->clientConnection->cancel(new CancelNotification('s1'));
            $response = $turn->await();
            [$chosen, $cancelled] = [$agent->chosen, $client->cancelled];

            // The turn of the next prompt is a turn of its own: the user is asked again, and answers.
            $asked = \count($client->permissions);
            $next = $pair->clientConnection->prompt(new PromptRequest('s1', [new Text('list the files')]))->await();
            $pair->close();

            return [$response->stopReason, $chosen, $cancelled, $asked, $next->stopReason, $agent->chosen, [$agentRun->await(), $clientRun->await()]];
        });

        $this->assertSame(StopReason::Cancelled, $stopReason, 'The turn ended the way the agent reports a cancelled turn.');
        $this->assertSame('cancelled', $chosen, 'The agent got the cancelled outcome the protocol requires, whatever the client would have answered.');
        $this->assertTrue($cancelled, 'The cancellation reached the client, still waiting for the user.');
        $this->assertSame(1, $asked);
        $this->assertSame([StopReason::EndTurn, 'allow'], [$nextStopReason, $nextChosen], 'The permission request of the next turn is not answered as cancelled.');
        $this->assertSame([null, null], $ended);
    }

    public function testAnAgentAsksTheUserForAFormThroughTheClient(): void
    {
        [$asked, $answer, $stopReason] = Loop::run(static function (): array {
            [$pair, $agent, $client] = AgentClientPair::create(
                static fn (AgentConnection $connection): ElicitingAgent => new ElicitingAgent($connection),
                static fn (ClientConnection $connection): RecordingClient => new RecordingClient($connection, [
                    CreateElicitationRequest::METHOD => new Accept(content: ['path' => '/tmp/notes.md']),
                ]),
            );
            [$agentRun, $clientRun] = $pair->start();
            // The client advertises what the form needs: an agent is to ask for one only to a client that supports it.
            $pair->clientConnection->initialize(new InitializeRequest(1, new ClientCapabilities(elicitation: new ElicitationCapabilities(form: new ElicitationFormCapabilities()))))->await();
            $pair->clientConnection->newSession(new NewSessionRequest('/tmp/project', []))->await();
            $response = $pair->clientConnection->prompt(new PromptRequest('s1', [new Text('take notes')]))->await();
            $pair->close();

            [$method, $request, $cancellation] = $client->calls[0] ?? [null, null, null];

            return [
                [$method, $request instanceof Form ? [$request->message, $request->sessionId, $request->requestedSchema->required] : null, $cancellation instanceof Cancellation],
                [\is_object($agent->answer) ? $agent->answer::class : null, $agent->answer instanceof Accept ? $agent->answer->content : null],
                $response->stopReason,
                [$agentRun->await(), $clientRun->await()],
            ];
        });

        $this->assertSame([CreateElicitationRequest::METHOD, ['Where should the notes go?', 's1', ['path']], true], $asked);
        $this->assertSame([Accept::class, ['path' => '/tmp/notes.md']], $answer, 'What the user filled in reached the agent.');
        $this->assertSame(StopReason::EndTurn, $stopReason);
    }

    public function testAnElicitationWithNoScopeIsRefusedByTheClientAndFailsTheCallOfTheAgent(): void
    {
        [$refusal, $asked, $ended] = Loop::run(static function (): array {
            [$pair, $agent, $client] = AgentClientPair::create(
                static fn (AgentConnection $connection): ElicitingAgent => new ElicitingAgent($connection, scoped: false),
                static fn (ClientConnection $connection): RecordingClient => new RecordingClient($connection, [
                    CreateElicitationRequest::METHOD => new Accept(content: ['path' => '/tmp/notes.md']),
                ]),
            );
            [$agentRun, $clientRun] = $pair->start();
            $pair->clientConnection->initialize(new InitializeRequest(1, new ClientCapabilities(elicitation: new ElicitationCapabilities(form: new ElicitationFormCapabilities()))))->await();
            $pair->clientConnection->newSession(new NewSessionRequest('/tmp/project', []))->await();
            $response = $pair->clientConnection->prompt(new PromptRequest('s1', [new Text('take notes')]))->await();
            $pair->close();

            $failure = $agent->failure;

            return [
                $failure instanceof JsonRpcException ? [$failure->error->code, $failure->error->data] : null,
                \count($client->calls),
                [$response->stopReason, $agentRun->await(), $clientRun->await()],
            ];
        });

        // The client answers Invalid params with the reason, before its client is asked anything, and the call of the
        // agent fails with that error.
        $this->assertSame([ErrorCode::InvalidParams, 'Form needs a sessionId or a requestId.'], $refusal);
        $this->assertSame(0, $asked, 'The client is not asked: the request is refused before its method is looked up.');
        $this->assertSame([StopReason::EndTurn, null, null], $ended);
    }

    #[DataProvider('sides')]
    public function testClosingOneSideEndsTheRunOfTheOther(string $side): void
    {
        $ended = Loop::run(static function () use ($side): array {
            [$pair] = AgentClientPair::create(
                static fn (AgentConnection $connection): MinimalAgent => new MinimalAgent($connection),
                static fn (ClientConnection $connection): MinimalClient => new MinimalClient($connection),
            );
            [$agentRun, $clientRun] = $pair->start();
            $pair->clientConnection->initialize(new InitializeRequest(1, new ClientCapabilities()))->await();

            ('client' === $side ? $pair->clientConnection : $pair->agentConnection)->close();

            return [$agentRun->await(), $clientRun->await()];
        });

        $this->assertSame([null, null], $ended);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function sides(): iterable
    {
        yield 'the client closes' => ['client'];

        yield 'the agent closes' => ['agent'];
    }
}
