<?php

use Ineersa\AcpSdk\Agent\Agent;
use Ineersa\AcpSdk\Agent\AgentConnection;
use Ineersa\AcpSdk\Agent\ProtocolVersion;
use Ineersa\AcpSdk\JsonRpc\JsonRpcException;
use Ineersa\AcpSdk\Schema\AgentCapabilities;
use Ineersa\AcpSdk\Schema\CancelNotification;
use Ineersa\AcpSdk\Schema\ClientCapabilities;
use Ineersa\AcpSdk\Schema\CloseSessionRequest;
use Ineersa\AcpSdk\Schema\CloseSessionResponse;
use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\CreateElicitationRequest\Form;
use Ineersa\AcpSdk\Schema\CreateElicitationResponse;
use Ineersa\AcpSdk\Schema\CreateElicitationResponse\Accept;
use Ineersa\AcpSdk\Schema\ElicitationCapabilities;
use Ineersa\AcpSdk\Schema\ElicitationFormCapabilities;
use Ineersa\AcpSdk\Schema\ElicitationPropertySchema;
use Ineersa\AcpSdk\Schema\ElicitationSchema;
use Ineersa\AcpSdk\Schema\Error;
use Ineersa\AcpSdk\Schema\ErrorCode;
use Ineersa\AcpSdk\Schema\InitializeRequest;
use Ineersa\AcpSdk\Schema\InitializeResponse;
use Ineersa\AcpSdk\Schema\NewSessionRequest;
use Ineersa\AcpSdk\Schema\NewSessionResponse;
use Ineersa\AcpSdk\Schema\PermissionOption;
use Ineersa\AcpSdk\Schema\PermissionOptionKind;
use Ineersa\AcpSdk\Schema\PromptRequest;
use Ineersa\AcpSdk\Schema\PromptResponse;
use Ineersa\AcpSdk\Schema\RequestPermissionOutcome\Cancelled;
use Ineersa\AcpSdk\Schema\RequestPermissionOutcome\Selected;
use Ineersa\AcpSdk\Schema\RequestPermissionRequest;
use Ineersa\AcpSdk\Schema\SessionNotification;
use Ineersa\AcpSdk\Schema\SessionUpdate;
use Ineersa\AcpSdk\Schema\SessionUpdate\AgentMessageChunk;
use Ineersa\AcpSdk\Schema\StopReason;
use Ineersa\AcpSdk\Schema\ToolCallStatus;
use Ineersa\AcpSdk\Schema\ToolCallUpdate;
use Ineersa\AcpSdk\Schema\ToolKind;
use Amp\Cancellation;
use Amp\CancelledException;
use Amp\CompositeCancellation;
use Amp\DeferredCancellation;
use function Amp\delay;

/**
 * An agent with one behaviour per prompt text, so that a client can tour what an agent does: "permission" runs a
 * tool call and asks the client to allow it, "elicitation" asks the user for a form when the client shows forms, and
 * anything else works until the client cancels the turn.
 */
final class TourAgent extends Agent
{
    /** @var array<string, DeferredCancellation> the running turn of each session, which cancel() ends */
    private array $turns = [];

    /** @var ClientCapabilities|null what the client said it can do, at initialize */
    private ?ClientCapabilities $client = null;

    public function __construct(private readonly AgentConnection $connection)
    {
    }

    public function initialize(InitializeRequest $request): InitializeResponse
    {
        // Kept: what a turn may ask the client for is what it said here that it can do.
        $this->client = $request->clientCapabilities;

        return new InitializeResponse(ProtocolVersion::negotiate($request->protocolVersion), new AgentCapabilities());
    }

    public function newSession(NewSessionRequest $request, Cancellation $cancellation): NewSessionResponse
    {
        return new NewSessionResponse(sessionId: 'tour');
    }

    public function prompt(PromptRequest $request, Cancellation $cancellation): PromptResponse
    {
        // A turn can be ended two ways, and whatever waits in it should see both: by a $/cancel_request of the
        // client, which requests the cancellation given here, and by a session/cancel, which arrives through
        // cancel() below and requests the one kept for the turn.
        $turn = new DeferredCancellation();
        $this->turns[$request->sessionId] = $turn;
        $cancellation = new CompositeCancellation($cancellation, $turn->getCancellation());

        // The catch is around the whole turn, not around one wait: the cancellation lands wherever the turn waits,
        // for the client to allow a tool call or to answer a form as much as in work of the agent's own. A cancelled
        // turn is no failure: it ends with the stop reason "cancelled".
        try {
            return new PromptResponse(stopReason: match ($this->textOf($request)) {
                'permission' => $this->runATool($request->sessionId, $cancellation),
                'elicitation' => $this->askWhoIsThere($request->sessionId, $cancellation),
                default => $this->workUntilCancelled($request->sessionId, $cancellation),
            });
        } catch (CancelledException) {
            return new PromptResponse(stopReason: StopReason::Cancelled);
        } finally {
            // The turn is over: a session/cancel that comes now has nothing to end.
            unset($this->turns[$request->sessionId]);
        }
    }

    public function cancel(CancelNotification $notification): void
    {
        // Ends the turn of the session: prompt() sees it through the cancellation it waits on.
        ($this->turns[$notification->sessionId] ?? null)?->cancel();
    }

    public function closeSession(CloseSessionRequest $request): CloseSessionResponse
    {
        // To answer with an error of the agent's own, throw a JsonRpcException: the client's call fails with it.
        throw new JsonRpcException(new Error(ErrorCode::ResourceNotFound, 'This agent keeps no session to close.'));
    }

    /**
     * Reports a tool call, asks the client to allow it, and reports how it went.
     */
    private function runATool(string $sessionId, Cancellation $cancellation): StopReason
    {
        $this->say($sessionId, 'I will list the files.');

        $toolCall = new ToolCallUpdate(toolCallId: 'ls-1', kind: ToolKind::Execute, status: ToolCallStatus::Pending, title: 'ls', rawInput: ['path' => '.']);
        $this->reportToolCall($sessionId, $toolCall);

        $allowed = new PermissionOption(optionId: 'allow', name: 'Allow once', kind: PermissionOptionKind::AllowOnce);
        $rejected = new PermissionOption(optionId: 'reject', name: 'Reject once', kind: PermissionOptionKind::RejectOnce);
        $answer = $this->connection->requestPermission(new RequestPermissionRequest($sessionId, $toolCall, [$allowed, $rejected]), $cancellation)->await();

        // The "cancelled" outcome is the schema's for a turn the client cancelled before the user answered, and it
        // can reach the agent before or after the session/cancel itself: the turn ends as cancelled either way.
        if ($answer->outcome instanceof Cancelled) {
            return StopReason::Cancelled;
        }

        // The outcome is the option the user picked, by its id, of the two offered above. Only "allow" allows: a
        // client that picked "reject" has answered too, and the tool call is not run.
        $outcome = $answer->outcome;
        if (!$outcome instanceof Selected || 'allow' !== $outcome->optionId) {
            $this->reportToolCall($sessionId, new ToolCallUpdate(toolCallId: 'ls-1', status: ToolCallStatus::Failed, title: 'ls'));
            $this->say($sessionId, 'The tool call was not allowed, so it did not run.');

            return StopReason::EndTurn;
        }

        $this->reportToolCall($sessionId, new ToolCallUpdate(toolCallId: 'ls-1', status: ToolCallStatus::Completed, title: 'ls'));
        $this->say($sessionId, 'The directory holds one file: README.md.');

        return StopReason::EndTurn;
    }

    /**
     * Asks the user for a form through the client, and greets whoever was named.
     */
    private function askWhoIsThere(string $sessionId, Cancellation $cancellation): StopReason
    {
        // The protocol forbids asking a client for a mode it did not say it could show, at initialize. A property
        // that may be omitted, or be a null the client wrote, is read by asking for what it holds.
        $elicitation = $this->client?->elicitation;
        if (!$elicitation instanceof ElicitationCapabilities || !$elicitation->form instanceof ElicitationFormCapabilities) {
            $this->say($sessionId, 'This client does not show forms, so I cannot ask who is here.');

            return StopReason::EndTurn;
        }

        // The form is asked for as a JSON schema of one property. Each property of it is a value of the
        // ElicitationPropertySchema union, read from a schema like this one or built as one of its variants.
        $answer = $this->connection->createElicitation(new Form(
            message: 'Who am I talking to?',
            requestedSchema: new ElicitationSchema(type: 'object', properties: ['name' => ElicitationPropertySchema::fromArray(['type' => 'string'])]),
            sessionId: $sessionId,
        ), $cancellation)->await();

        if (!$answer instanceof Accept) {
            return StopReason::EndTurn;
        }

        // The content is a map, or a null the client wrote, or nothing: ask for what it holds, and for what the name
        // holds in it.
        $content = $answer->content;
        $name = \is_array($content) && \is_string($content['name'] ?? null) ? $content['name'] : 'stranger';
        $this->say($sessionId, 'Hello, '.$name.'!');

        return StopReason::EndTurn;
    }

    /**
     * Works until the turn is cancelled, as a prompt that runs long does.
     */
    private function workUntilCancelled(string $sessionId, Cancellation $cancellation): StopReason
    {
        $this->say($sessionId, 'Working, until you cancel...');

        // What a turn waits for: here a minute, of which nothing lets a second pass.
        delay(60, cancellation: $cancellation);

        return StopReason::EndTurn;
    }

    /**
     * Reports a tool call as the session update of its kind.
     */
    private function reportToolCall(string $sessionId, ToolCallUpdate $toolCall): void
    {
        // A tool call is one schema definition and two classes: ToolCallUpdate, which the permission request holds,
        // and SessionUpdate\ToolCallUpdate, the update tagged "tool_call_update". One is made from the other's data.
        $this->connection->sessionUpdate(new SessionNotification(
            $sessionId,
            SessionUpdate\ToolCallUpdate::fromArray(['sessionUpdate' => 'tool_call_update'] + $toolCall->jsonSerialize()),
        ));
    }

    private function say(string $sessionId, string $text): void
    {
        $this->connection->sessionUpdate(new SessionNotification($sessionId, new AgentMessageChunk(new Text($text))));
    }

    private function textOf(PromptRequest $request): string
    {
        $text = '';
        foreach ($request->prompt as $block) {
            if ($block instanceof Text) {
                $text .= $block->text;
            }
        }

        return $text;
    }
}
