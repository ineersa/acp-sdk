# Client

`Ineersa\AcpSdk\Client\Client` is the contract of the client side of ACP v1: one typed method per method the agent
can call, taking and returning the schema values of the same name. `ClientConnection` binds an implementation to
the connection it creates from a transport, routes every incoming request to its method and gives the client typed
calls to the agent.

The smallest client is the one of the [getting started](getting-started.md#a-client) page: two methods,
`sessionUpdate` and `requestPermission`. This page says what a client is asked, how it calls the agent, how it
cancels a turn, and follows a longer one: the tour client.

## What a client is asked

- `sessionUpdate` and `requestPermission` are abstract. Every other method answers `-32601` until it is
  overridden, except `completeElicitation`, a notification, which is simply ignored
  (`ClientRoutingTest::testAMethodTheClientDoesNotImplementAnswersMethodNotFound`,
  `ClientRoutingTest::testANotificationTheClientDoesNotImplementIsSimplyIgnored`). Each method reaches the client
  as the value of its method (`ClientRoutingTest::testEveryMethodReachesTheClientAsItsDtos`).
- The factory receives the `ClientConnection` so the client can call the agent from its methods; `run()` and
  `close()` are delegated, and `connection()` returns the `Connection` underneath for methods outside the protocol
  (`ClientRoutingTest::testAMethodOutsideTheProtocolIsServedThroughTheConnectionUnderneath`).
- The params of a request are built with the `fromArray()` of its DTO; a failure answers `-32602` with the reason
  as `data` (`ClientRoutingTest::testParamsThatDoNotBuildTheRequestAnswerInvalidParamsWithTheReason`). What a
  method returns is sent as its `jsonSerialize()` gives it. A `JsonRpcException` is answered with its error
  (`ClientRoutingTest::testAMethodMayAnswerWithAJsonRpcError`) and a `CancelledException` with `-32800`; anything
  else becomes `-32603` and is logged, like a result that cannot be encoded, unless the request was cancelled, when
  it becomes `-32800` and is not logged
  (`ClientRoutingTest::testAFailureOfAMethodIsLoggedAndAnsweredAsABareInternalError`).
- `requestPermission`, `waitForTerminalExit` and `createElicitation` receive the `Cancellation` of their request,
  which a `$/cancel_request` of the agent
  (`ClientRoutingTest::testACancelRequestReachesTheRunningPermissionRequest`), a cancelled turn (see
  [Cancelling a turn](#cancelling-a-turn)) or the closing of the connection requests
  (`ClientRoutingTest::testClosingTheConnectionCancelsTheRunningPermissionRequest`): a method waiting for the user
  should wait on it.

## Calling the agent

- `initialize`, `authenticate`, `logout`, `newSession`, `loadSession`, `resumeSession`, `listSessions`,
  `closeSession`, `deleteSession`, `prompt`, `setSessionMode` and `setSessionConfigOption` return an `Amp\Future`
  that resolves with the response DTO (`ClientCallsTest::testEachCallSendsItsDtoAndBuildsItsTypedAnswer`); `cancel()`
  sends the `session/cancel` notification.
- A future fails with `JsonRpcException` when the agent answers with an error, such as `auth_required` (`-32000`)
  from `newSession()` when the agent wants the client to authenticate first
  (`ClientCallsTest::testAnAnswerThatIsAnErrorFailsTheCallWithIt`), with `InvalidArgumentException` when its result
  does not build the response, and with `ConnectionClosedException` when the connection closes; once it is closed,
  the methods throw that exception instead of returning a future
  (`ClientCallsTest::testACallOnAClosedConnectionThrows`). A result that is a JSON array fails the call: the
  object-versus-list distinction is lost at decode (see
  [the limitation](schema-values.md)), and a typed call needs an object
  (`ClientCallsTest::testAnAnswerThatIsAJsonArrayFailsTheCall`).
- The last argument of a request method is the `Cancellation` of the wait: requested, it sends `$/cancel_request` to
  the agent and fails the future with `CancelledException`
  (`ClientCallsTest::testCancellingACallSendsACancelRequestAndFailsTheCall`).
- `initialize()` answers the `protocolVersion` the agent settled on: the one asked for when the agent supports it,
  the latest it supports otherwise. The protocol says to disconnect when it is not one the client speaks, as the
  example in the [getting started](getting-started.md#a-client) page does.
- Its request says what the client can do, and what an agent may ask it for: the protocol says an agent **MUST NOT**
  request a mode the client has not advertised, where an omitted or `null` mode is not advertised, so a client that
  shows forms says so (`TourTest::testTheTourClientAdvertisesTheFormElicitation`). An agent that keeps the rule
  asks before it requests a form (`TourTest::testAFormIsNotAskedForWhenTheClientDidNotAdvertiseIt`).
- The examples await their futures from the main script, which runs the event loop until each of them resolves;
  inside a fiber, `await()` suspends as usual.

## Cancelling a turn

`cancel()` ends the turn of a session from the client's side, before the `session/cancel` notification is written,
since that write waits for the agent to read it: every permission request still pending in that turn is answered
with the `cancelled` outcome, as the protocol requires, whatever the client would answer, and the `Cancellation`
given to `requestPermission` is requested, so a client waiting for the user stops waiting
(`ClientRoutingTest::testACancelledTurnAnswersThePermissionRequestWaitingForTheUserAsCancelled`,
`ClientBackpressureTest::testAClientWaitingForTheUserIsToldTheTurnIsCancelledWhileSessionCancelStillWaitsToBeWritten`).
A permission request arriving once the turn is cancelled is answered the same way without asking the client
(`ClientRoutingTest::testAPermissionAskedForInATurnAlreadyCancelledIsAnsweredAsCancelledWithoutAskingTheUser`); the
next `prompt()` starts a turn of its own, and a permission request of another session is not touched
(`ClientRoutingTest::testAPermissionRequestOfAnotherSessionIsNotTouchedByACancelledTurn`).

## The tour client

A client that decides on its own, so that no one has to be at the keyboard: it prints what the agent says, cancels
a turn once the agent says it is working, allows one tool call and refuses the others, and fills in a form, which it
says it can do at `initialize`.

<!-- sample: docs/examples/TourClient.php -->
```php
<?php

use Ineersa\AcpSdk\Client\Client;
use Ineersa\AcpSdk\Client\ClientConnection;
use Ineersa\AcpSdk\Schema\CancelNotification;
use Ineersa\AcpSdk\Schema\ClientCapabilities;
use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\CreateElicitationRequest;
use Ineersa\AcpSdk\Schema\CreateElicitationRequest\Form;
use Ineersa\AcpSdk\Schema\CreateElicitationResponse;
use Ineersa\AcpSdk\Schema\CreateElicitationResponse\Accept;
use Ineersa\AcpSdk\Schema\CreateElicitationResponse\Decline;
use Ineersa\AcpSdk\Schema\ElicitationCapabilities;
use Ineersa\AcpSdk\Schema\ElicitationFormCapabilities;
use Ineersa\AcpSdk\Schema\RequestPermissionOutcome\Cancelled;
use Ineersa\AcpSdk\Schema\RequestPermissionOutcome\Selected;
use Ineersa\AcpSdk\Schema\RequestPermissionRequest;
use Ineersa\AcpSdk\Schema\RequestPermissionResponse;
use Ineersa\AcpSdk\Schema\SessionNotification;
use Ineersa\AcpSdk\Schema\SessionUpdate\AgentMessageChunk;
use Ineersa\AcpSdk\Schema\SessionUpdate\ToolCallUpdate;
use Ineersa\AcpSdk\Schema\ToolCallStatus;
use Amp\Cancellation;

/**
 * A client that decides on its own, so that no one has to be at the keyboard: it prints what the agent says, cancels
 * a turn once the agent says it is working, allows one tool call and refuses the others, and fills in a form, which
 * it says it can do at initialize.
 */
final class TourClient extends Client
{
    /**
     * What this client can do, said to the agent at initialize. The protocol forbids an agent from asking for a mode
     * the client did not say it could show: this client shows forms, so it says so.
     */
    public static function capabilities(): ClientCapabilities
    {
        return new ClientCapabilities(elicitation: new ElicitationCapabilities(form: new ElicitationFormCapabilities()));
    }

    public function __construct(private readonly ClientConnection $connection)
    {
    }

    public function sessionUpdate(SessionNotification $notification): void
    {
        $update = $notification->update;

        if ($update instanceof AgentMessageChunk && $update->content instanceof Text) {
            echo '  agent: ', $update->content->text, PHP_EOL;

            // A turn is cancelled from the client's side with session/cancel, as a client sends it when the user
            // presses Escape. It is called from a fiber, since the call waits for its line to be written.
            if (str_starts_with($update->content->text, 'Working')) {
                $this->connection->cancel(new CancelNotification($notification->sessionId));
            }
        } elseif ($update instanceof ToolCallUpdate) {
            // A property that may be omitted, or be a null the agent wrote, is read by asking for what it holds.
            $title = $update->title;
            $status = $update->status;
            echo '  tool call ', $update->toolCallId, ': ', \is_string($title) ? $title : '(untitled)', ', ', $status instanceof ToolCallStatus ? $status->value : 'of a status unknown here', PHP_EOL;
        }
    }

    public function requestPermission(RequestPermissionRequest $request, Cancellation $cancellation): RequestPermissionResponse
    {
        // The options are the agent's, and the user picks one. A client that waits for the user waits on the
        // cancellation too: it is requested once the turn is cancelled, and the request is answered as cancelled.
        foreach ($request->options as $option) {
            echo '  permission option: ', $option->name, PHP_EOL;
        }

        // This client decides alone: the tool call titled "ls" is allowed by picking its "allow" option.
        $toolCall = $request->toolCall;

        return 'ls' === $toolCall->title
            ? new RequestPermissionResponse(new Selected('allow'))
            : new RequestPermissionResponse(new Cancelled());
    }

    public function createElicitation(CreateElicitationRequest $request, Cancellation $cancellation): CreateElicitationResponse
    {
        // Each variant carries the message, but the type given here is the union's: ask for the variant first.
        if (!$request instanceof Form) {
            return new Decline();
        }

        echo '  the agent asks: ', $request->message, PHP_EOL;

        // A real client shows the form and waits for the user, on the cancellation too. This one answers at once.
        return new Accept(content: ['name' => 'Ada']);
    }
}
```

In it, `sessionUpdate()` calls `cancel()` from a fiber, since that call waits for its line to be written; a
notification handler runs in one, as every handler does. A property that may be omitted, or be a `null` the agent
wrote, is read by asking for what it holds (`\is_string($title)`, `$status instanceof ToolCallStatus`); see
[Omitted and null](schema-values.md#omitted-and-null). And the request of an elicitation is typed as the union's
base: ask for the variant first, as `createElicitation()` does before reading the message of a form.

## The program that runs the tour

<!-- sample: docs/examples/tour-client.php -->
```php
<?php

require __DIR__.'/vendor/autoload.php';
require __DIR__.'/TourClient.php';

use Ineersa\AcpSdk\Client\ClientConnection;
use Ineersa\AcpSdk\JsonRpc\JsonRpcException;
use Ineersa\AcpSdk\Schema\CloseSessionRequest;
use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\InitializeRequest;
use Ineersa\AcpSdk\Schema\ListSessionsRequest;
use Ineersa\AcpSdk\Schema\NewSessionRequest;
use Ineersa\AcpSdk\Schema\PromptRequest;
use Ineersa\AcpSdk\Schema\StopReason;
use Ineersa\AcpSdk\Transport\ProcessTransport;
use Amp\CancelledException;
use Amp\DeferredCancellation;
use function Amp\async;

// The agent is a command, spoken to over its standard input and output.
$transport = ProcessTransport::start([PHP_BINARY, __DIR__.'/tour-agent.php']);
$connection = new ClientConnection(
    static fn (ClientConnection $connection): TourClient => new TourClient($connection),
    $transport,
);

try {
    // Reads what the agent writes, in its own fiber, while the lines below call it.
    async($connection->run(...))->ignore();

    // Every connection starts with initialize, saying what this client can do.
    $initialized = $connection->initialize(new InitializeRequest(1, TourClient::capabilities()))->await();
    echo 'The agent speaks protocol version ', $initialized->protocolVersion, PHP_EOL;

    // Then a session is created, and every prompt runs in it.
    $session = $connection->newSession(new NewSessionRequest(cwd: getcwd() ?: sys_get_temp_dir(), mcpServers: []))->await();
    $sessionId = $session->sessionId;

    // Three turns. Each call returns once the agent's prompt() returned.
    foreach (['permission', 'elicitation', 'cancel'] as $prompt) {
        echo 'Turn "', $prompt, '":', PHP_EOL;

        $response = $connection->prompt(new PromptRequest($sessionId, [new Text($prompt)]))->await();
        $stopReason = $response->stopReason;
        echo '  stopped: ', $stopReason instanceof StopReason ? $stopReason->value : $stopReason, PHP_EOL;
    }

    // The last argument of a call is the cancellation of the wait: requested, $/cancel_request goes to the agent
    // and the call fails with a CancelledException.
    $canceller = new DeferredCancellation();
    $listing = $connection->listSessions(new ListSessionsRequest(), $canceller->getCancellation());
    $canceller->cancel();

    try {
        $listing->await();
    } catch (CancelledException) {
        echo 'Listing the sessions was given up by this client.', PHP_EOL;
    }

    // An agent that answers with an error fails the call with a JsonRpcException carrying it.
    try {
        $connection->closeSession(new CloseSessionRequest($sessionId))->await();
    } catch (JsonRpcException $exception) {
        echo 'Closing the session failed: ', $exception->getCode(), ' ', $exception->error->message, PHP_EOL;
    }

    $transport->close();
    echo 'The agent exited with ', $transport->exitCode()->await(), PHP_EOL;
} finally {
    // However this ends: the input of the agent is ended, and an agent still running after 5 seconds is killed.
    $transport->close();
}
```

<!-- output: docs/examples/tour-client.php -->
```text
The agent speaks protocol version 1
Turn "permission":
  agent: I will list the files.
  tool call ls-1: ls, pending
  permission option: Allow once
  permission option: Reject once
  tool call ls-1: ls, completed
  agent: The directory holds one file: README.md.
  stopped: end_turn
Turn "elicitation":
  the agent asks: Who am I talking to?
  agent: Hello, Ada!
  stopped: end_turn
Turn "cancel":
  agent: Working, until you cancel...
  stopped: cancelled
Listing the sessions was given up by this client.
Closing the session failed: -32002 This agent keeps no session to close.
The agent exited with 0
```

What the transcript shows, one turn at a time, is `ExampleProgramsTest::testTheTourRunsItsCourse`. A client that
cancels a turn while the agent waits for a permission ends it as cancelled, whether through `cancel()` or through
the cancellation of the `prompt()` call (`AgentAndClientTest::testAClientCancellingATurnWhileTheAgentWaitsForAPermissionEndsItAsCancelled`,
`AgentAndClientTest::testAClientCancelsAPromptThroughTheCancellationOfItsCall`), and a client and an agent run a
prompt turn from `initialize` to `close` in `AgentAndClientTest::testAClientRunsAPromptTurnAgainstAnAgentFromInitializeToClose`.
