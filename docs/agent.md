# Agent

`Ineersa\AcpSdk\Agent\Agent` is the contract of the agent side of ACP v1: one typed method per method the client
can call, taking and returning the schema values of the same name. `AgentConnection` binds an implementation to the
`Connection` it creates from a transport, routes every incoming request to its method and gives the agent typed
calls to the client.

The smallest agent is the one of the [getting started](../README.md#an-agent) page. This page says what its four
methods are given, what a failure becomes, how it calls the client, and follows a longer one: the tour agent.

## What an agent is asked

- `initialize`, `newSession`, `prompt` and the `session/cancel` notification are abstract; every other method has a
  default that answers `-32601` until it is overridden
  (`AgentRoutingTest::testAMethodTheAgentDoesNotImplementAnswersMethodNotFound`). Each reaches the agent as the
  value of its method (`AgentRoutingTest::testEveryMethodReachesTheAgentAsItsDtos`).
- The factory receives the `AgentConnection` so the agent can call the client from its methods; `run()` and
  `close()` are delegated, and `connection()` returns the `Connection` underneath for methods outside the protocol
  (`AgentRoutingTest::testAMethodOutsideTheProtocolIsServedThroughTheConnectionUnderneath`).
- The params of a request are built with the `fromArray()` of its DTO; a failure answers `-32602` with the reason
  as `data` (`AgentRoutingTest::testParamsThatDoNotBuildTheRequestAnswerInvalidParamsWithTheReason`). What a
  method returns is sent as its `jsonSerialize()` gives it. A `JsonRpcException` is answered with its error
  (`AgentRoutingTest::testAMethodMayAnswerWithAJsonRpcError`) and a `CancelledException` with `-32800`; anything
  else becomes `-32603` and is logged, like a result that cannot be encoded, unless the request was cancelled, when
  it becomes `-32800` and is not logged
  (`AgentRoutingTest::testAFailureOfAMethodIsLoggedAndAnsweredAsABareInternalError`).
- `newSession`, `loadSession`, `resumeSession` and `prompt` receive the `Cancellation` of their request, which a
  `$/cancel_request` of the peer (`AgentRoutingTest::testACancelRequestReachesTheRunningPrompt`) or the closing of
  the connection (`AgentRoutingTest::testClosingTheConnectionCancelsTheRunningPrompt`) cancels. `session/cancel`
  only reaches `cancel()`: a prompt that stops because the user cancelled it answers `StopReason::Cancelled` itself,
  as the tour agent's does (`AgentAndClientTest::testAClientEndsATurnWithACancelNotification`).
- `ProtocolVersion::LATEST` is the latest protocol version the SDK supports; `ProtocolVersion::negotiate()` keeps
  the version the client asks for when it is supported and answers the latest one otherwise
  (`ProtocolVersionTest::testTheClientKeepsItsVersionWhenItIsSupportedAndGetsTheLatestOtherwise`).

## Calling the client

`sessionUpdate()` and `completeElicitation()` send notifications. `requestPermission()`, `readTextFile()`,
`writeTextFile()`, `createTerminal()`, `terminalOutput()`, `waitForTerminalExit()`, `killTerminal()`,
`releaseTerminal()` and `createElicitation()` return an `Amp\Future` that resolves with the response DTO
(`AgentCallsTest::testEachCallSendsItsDtoAndBuildsItsTypedAnswer`). The request methods take the `Cancellation` of
the wait as their last argument: requested, it sends `$/cancel_request` to the client and fails the future with
`CancelledException` (`AgentCallsTest::testCancellingACallSendsACancelRequestAndFailsTheCall`). A future also fails
with `JsonRpcException` when the client answers with an error
(`AgentCallsTest::testAnErrorAnswerFailsTheCallWithItsError`), with `InvalidArgumentException` when its result does
not build the response and with `ConnectionClosedException` when the connection closes; once it is closed, the
methods throw that exception instead of returning a future (`AgentCallsTest::testACallOnAClosedConnectionThrows`).

Nothing in the SDK checks an elicitation on its way out: `createElicitation()` sends the request as it was built,
and an elicitation with neither a `sessionId` nor a `requestId` is refused by the client with `-32602` before the
client looks for a handler, which fails the agent's call with that error
(`AgentAndClientTest::testAnElicitationWithNoScopeIsRefusedByTheClientAndFailsTheCallOfTheAgent`). An agent that
asks for one gives a scope.

## The tour agent

An agent with one behaviour per prompt text, so that a client can tour what an agent does: "permission" reports a
tool call and asks the client to allow it, "elicitation" asks the user for a form, and anything else works until the
client cancels the turn.

<!-- sample: docs/examples/TourAgent.php -->
```php
use Ineersa\AcpSdk\Agent\Agent;
use Ineersa\AcpSdk\Agent\AgentConnection;
use Ineersa\AcpSdk\Agent\ProtocolVersion;
use Ineersa\AcpSdk\JsonRpc\JsonRpcException;
use Ineersa\AcpSdk\Schema\AgentCapabilities;
use Ineersa\AcpSdk\Schema\CancelNotification;
use Ineersa\AcpSdk\Schema\CloseSessionRequest;
use Ineersa\AcpSdk\Schema\CloseSessionResponse;
use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\CreateElicitationRequest\Form;
use Ineersa\AcpSdk\Schema\CreateElicitationResponse;
use Ineersa\AcpSdk\Schema\CreateElicitationResponse\Accept;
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
 * tool call and asks the client to allow it, "elicitation" asks the user for a form, and anything else works until
 * the client cancels the turn.
 */
final class TourAgent extends Agent
{
    /** @var array<string, DeferredCancellation> the running turn of each session, which cancel() ends */
    private array $turns = [];

    public function __construct(private readonly AgentConnection $connection)
    {
    }

    public function initialize(InitializeRequest $request): InitializeResponse
    {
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

        return new PromptResponse(stopReason: match ($this->textOf($request)) {
            'permission' => $this->runATool($request->sessionId, $cancellation),
            'elicitation' => $this->askWhoIsThere($request->sessionId, $cancellation),
            default => $this->workUntilCancelled($request->sessionId, $cancellation),
        });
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

        if (!$answer->outcome instanceof Selected) {
            $this->reportToolCall($sessionId, new ToolCallUpdate(toolCallId: 'ls-1', status: ToolCallStatus::Failed, title: 'ls'));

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

        try {
            // What a turn waits for: here a minute, of which nothing lets a second pass.
            delay(60, cancellation: $cancellation);
        } catch (CancelledException) {
            // A cancelled turn is no failure: it ends with the stop reason "cancelled".
            return StopReason::Cancelled;
        }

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
```

Three things in it are worth reading twice:

- **Two ways a turn ends.** A `$/cancel_request` of the client requests the `Cancellation` given to `prompt()`. A
  `session/cancel` notification only reaches `cancel()`, which ends the turn through a `DeferredCancellation` of
  the agent's own. The two are joined in a `CompositeCancellation`, so whatever a turn waits for sees both, and the
  turn answers `StopReason::Cancelled` rather than failing.
- **Two classes of one definition.** A tool call is `ToolCallUpdate`, which the permission request holds, and
  `SessionUpdate\ToolCallUpdate`, the session update tagged `tool_call_update`. `reportToolCall()` makes the second
  from the first one's data.
- **A content that may not be a map.** The content of an accepted elicitation is `mixed`: a map, a `null` the
  client wrote, or nothing. The agent asks for what it holds before reading it (see
  [Omitted and null](schema-values.md#omitted-and-null)).

Bound to the standard streams, it is the program a client runs:

<!-- sample: docs/examples/tour-agent.php -->
```php
require __DIR__.'/vendor/autoload.php';
require __DIR__.'/TourAgent.php';

use Ineersa\AcpSdk\Agent\AgentConnection;
use Ineersa\AcpSdk\Transport\StreamTransport;
use Revolt\EventLoop;
use function Amp\async;

// Binds the agent to the standard input and output of this process.
$connection = new AgentConnection(
    static fn (AgentConnection $connection): TourAgent => new TourAgent($connection),
    StreamTransport::stdio(),
);

// Reads what the client sends, in its own fiber, for as long as the input lasts.
async($connection->run(...));
EventLoop::run();
```

How a prompt turn reaches the agent and asks the client through the connection is
`AgentRoutingTest::testAPromptTurnReportsProgressAndAsksTheClientThroughTheConnection`; the tour itself, from
`initialize` to the exit of the agent, is `ExampleProgramsTest::testTheTourRunsItsCourse`.
