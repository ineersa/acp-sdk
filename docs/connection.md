# JSON-RPC connection

`Ineersa\AcpSdk\JsonRpc\Connection` is one end of a JSON-RPC 2.0 connection. The agent side and the client side
use the same class, over any `Ineersa\AcpSdk\Transport\Transport`. A transport is three methods: `receive()`
gives the next message or `null` at the end of the input, `send()` writes one message, and `close()` ends it.
`StreamTransport` carries one message per line over a pair of amp streams, and `StreamTransport::stdio()` uses
the standard input and output of the process.

The typed connections, `AgentConnection` and `ClientConnection`, register the methods of their side themselves; a
`Connection` on its own is for a protocol of your own, or for an extension method through `connection()`.

<!-- sample: docs/examples/rpc/over-stdio.php -->
```php
<?php

// The standard output carries the protocol alone: PHP reports to the standard error, from the first line on.
ini_set('display_errors', 'stderr');

require __DIR__.'/vendor/autoload.php';

use Ineersa\AcpSdk\JsonRpc\Connection;
use Ineersa\AcpSdk\Transport\StreamTransport;

// One end of a JSON-RPC 2.0 connection over the standard input and output of this process, one message per line.
$connection = new Connection(StreamTransport::stdio());

// A handler is given the params of the request and answers by returning the result. A notification is never answered.
// An empty array would go out as a list, `[]`: the capabilities are an object on the wire, so an empty one is given
// as an object.
$connection->register('initialize', static fn (array $params): array => [
    'protocolVersion' => 1,
    'agentCapabilities' => (object) [],
]);

// Reads what the peer sends for as long as the input lasts. Why it ended, when it failed, goes to the standard error,
// and the exit code says so: a line longer than the transport takes ends it so, for one.
try {
    $connection->run();
} catch (Throwable $e) {
    fwrite(STDERR, 'The connection ended: '.$e->getMessage().PHP_EOL);
    exit(1);
}
```

Pasted into a project like the programs of the [getting started](getting-started.md) page and run with
`php over-stdio.php`, it answers the line `{"jsonrpc":"2.0","id":1,"method":"initialize","params":{}}` with
`{"jsonrpc":"2.0","id":1,"result":{"protocolVersion":1,"agentCapabilities":{}}}`, and exits once its input ends
(`ExampleProgramsTest::testAConnectionOverTheStandardStreamsAnswersWithWhatItsHandlerReturns`). The handler gives
the empty capabilities as `(object) []`: an empty array would go out as a list, `[]`.

## Handlers

A handler receives `(array $params, Cancellation $cancellation)`, runs in its own fiber and returns the result of
the request; a notification is never answered (`ConnectionTest::testHandlersRunConcurrentlyAndADelayedHandlerDoesNotDelayTheOthers`).
Params are always sent as an object, `{}` when empty, and an empty result is sent as `{}` too. Messages are decoded
as arrays, so an empty JSON object and an empty JSON array are not told apart in what is received (see
[the limitation](schema-values.md)); a request without a `params` member reaches its
handler with an empty array (`ConnectionTest::testEmptyParamsAreSentAsAnEmptyObject`,
`ConnectionTest::testAnEmptyResultIsAnsweredAsAnEmptyObject`,
`ConnectionTest::testARequestWithoutParamsIsAcceptedAndTheHandlerReceivesAnEmptyArray`).

A method has one handler: `register()` throws `\InvalidArgumentException` when the method already has one, and
that one stays. Neither can a method of a typed connection be taken over
(`HandlerRegistrationTest::testASecondHandlerForAMethodIsRefusedWithTheMethodNamed`,
`HandlerRegistrationTest::testAMethodTheTypedConnectionRegistersCannotBeTakenOver`).

A request is answered with the id it came with, and a response settles a request only when the id is the same
value of the same type: `1` and `"1"` are two requests (`RequestIdTest`).

## Errors

A handler throws `JsonRpcException` with a `Schema\Error` to answer with that error; any other exception becomes
`-32603` without details, unless the request was cancelled, when it becomes `-32800` like a `CancelledException`
would, whether the handler noticed the cancellation or not. An unknown method is answered with `-32601`, a
malformed line with `-32700` or `-32600`, and a message whose `jsonrpc` is not `"2.0"` with `-32600`. A result that
cannot be encoded is answered with a bare `-32603`; a response that cannot be read is not answered and fails the
request it seems to answer with `-32600`.

The script shows each of them on the wire and in the log; it is run as the
[getting started](getting-started.md#the-scripts-of-the-other-pages) page says.

<!-- sample: docs/examples/rpc/a-failing-handler.php -->
```php
<?php

use Amp\ByteStream\Pipe;
use Ineersa\AcpSdk\JsonRpc\Connection;
use Ineersa\AcpSdk\JsonRpc\JsonRpcException;
use Ineersa\AcpSdk\Schema\Error;
use Ineersa\AcpSdk\Schema\ErrorCode;
use Ineersa\AcpSdk\Transport\StreamTransport;
use Psr\Log\AbstractLogger;
use Revolt\EventLoop;
use function Amp\async;

// Two connections over in-memory pipes, the two ends of what would be one pair of standard streams.
$toServer = new Pipe(1 << 20);
$fromServer = new Pipe(1 << 20);

// What a connection cannot answer in detail goes to its logger. Without one, nothing is logged.
$logger = new class() extends AbstractLogger {
    /**
     * @param array<string, mixed> $context
     */
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        // The placeholders of the message are filled from the context, as every PSR-3 logger does.
        $text = [];
        foreach ($context as $name => $value) {
            $text['{'.$name.'}'] = \is_string($value) ? $value : get_debug_type($value);
        }
        echo 'logged at ', $level, ': ', strtr((string) $message, $text), PHP_EOL;
    }
};

$server = new Connection(new StreamTransport($toServer->getSource(), $fromServer->getSink()), $logger);
$client = new Connection(new StreamTransport($fromServer->getSource(), $toServer->getSink()));

// A handler answers a request by returning. To refuse, it throws a JsonRpcException carrying the error to send.
$server->register('thing/find', static function (array $params): array {
    throw new JsonRpcException(new Error(ErrorCode::ResourceNotFound, 'There is no such thing.', ['lookedFor' => 'thing']));
});

// Anything else a handler throws is a bug in the handler: the peer gets a bare internal error, the log gets the cause.
$server->register('thing/broken', static function (array $params): array {
    throw new RuntimeException('A detail the peer must not see: the password was hunter2');
});

async($server->run(...));
async($client->run(...));

// Each of the three calls fails with a JsonRpcException carrying the error the server answered with.
foreach (['thing/find', 'thing/broken', 'thing/unknown'] as $method) {
    try {
        $client->sendRequest($method)->await();
    } catch (JsonRpcException $exception) {
        echo $method, ': ', $exception->getCode(), ' ', $exception->error->message, ' ', json_encode($exception->error->data), PHP_EOL;
    }
}

$client->close();
EventLoop::run();
```

<!-- output: docs/examples/rpc/a-failing-handler.php -->
```text
thing/find: -32002 There is no such thing. {"lookedFor":"thing"}
logged at error: A handler failed: A detail the peer must not see: the password was hunter2
thing/broken: -32603 Internal error null
thing/unknown: -32601 Method not found null
```

The ways of failing are `ErrorMappingTest::testADedicatedExceptionIsAnsweredWithItsCodeMessageAndData`,
`ErrorMappingTest::testAnyOtherExceptionBecomesAnInternalErrorWithoutDetails` and
`ErrorMappingTest::testMalformedLinesAreAnsweredWithTheRightError`, which holds the unknown method's `-32601` and the
malformed lines; a result that cannot be encoded is
`ErrorMappingTest::testAResultThatCannotBeEncodedBecomesAnInternalError`, a cancellation before its handler started
is `ErrorMappingTest::testARequestCancelledBeforeItsHandlerStartedIsAnsweredAsCancelledWhateverTheHandlerThrows`, and
a response that cannot be read is
`ConnectionTest::testAnUnreadableResponseIsNotAnsweredAndFailsTheRequestItSeemsToAnswer`.

The fifteen examples of the JSON-RPC 2.0 specification's seventh section are pinned one by one, each with its
verdict (`SpecificationTableTest::testAnExampleOfTheSpecification`). One departure from them is deliberate: batches
are not supported. A line holding an array is not opened, and one `-32600` `Invalid Request` with a `null` id is
answered.

## Sending

`sendRequest()` returns an `Amp\Future` that resolves with the decoded result and fails with `JsonRpcException`,
`CancelledException` or `ConnectionClosedException`; `sendNotification()` sends without expecting an answer.
`sendRequest()` returns its future at once, without waiting for its line to be written, so that a request to a peer
that reads nothing can be given up on; `sendNotification()` waits for its own write
(`ConnectionTest::testCancellingARequestFailsItBeforeTheCancelNotificationIsWritten`). What is sent reaches the
transport in the order it was given. A write the transport refuses closes the connection: every pending request,
the one whose line it was included, fails with `ConnectionClosedException`, the calls waiting for their own write
throw it, and so does the next `sendRequest()`
(`ConnectionTest::testAFailedWriteClosesTheConnectionFailsTheRequestAndRefusesTheNext`).

What happens to a line in every state a write can be in, when the connection is closed, when the input ends, when
the caller cancels, when the connection is dropped without `close()`, and when the peer closes its read end or
never reads, is a table of played cells: `WritePathTest::testALineEndsWellWhateverHappensToIt`, and
`WritePathTest::testEveryCellIsPlayedOrListedWithItsReason` holds that each cell is either played or listed with
the reason it cannot be.

A line longer than 16 MiB, the default maximum line length of `StreamTransport`, ends the reads with an
`Amp\ByteStream\StreamException`, which `run()` throws
(`StreamTransportTest::testALineLongerThanTheLimitEndsTheReadsWithAStreamException`,
`ExampleProgramsTest::testTheMinimalAgentReportsALineLongerThanItTakesOnItsStderrAndExitsWithAFailure`); how to set the limit is under
[A line on the wire](process-transport.md#a-line-on-the-wire).

## Cancellation

Cancelling the `Cancellation` given to `sendRequest()` sends `$/cancel_request`
(`CancellationTest::testCancellingAnOutgoingRequestSendsACancelNotificationAndFailsTheRequest`); an incoming one
cancels the cancellation of the matching handler
(`CancellationTest::testAnIncomingCancelNotificationCancelsTheHandler`), which is answered as cancelled if it
fails without giving an error of its own, and with its result if it returns.

## Closing

When the stream ends or `close()` is called, every pending request fails with one `ConnectionClosedException`
(`ConnectionTest::testClosingFailsEveryPendingRequestWithOneSharedException`), the running handlers are cancelled
and no request can be sent anymore. On the end of the stream their answers, and anything else given to be sent,
are still written before the transport is closed, waiting for the peer to read them
(`ConnectionTest::testTheEndOfTheStreamCancelsTheRunningHandlersButStillSendsTheirAnswers`); `close()` ends that
wait. The line of a request that failed is not waited for, though the transport may still hold it: nothing is left
to be told by it (`WritePathTest::testARequestStillWrittenWhenTheInputEndsIsNotWaitedFor`).

<!-- sample: docs/examples/rpc/the-end-of-the-input.php -->
```php
<?php

use Amp\ByteStream\Pipe;
use Amp\Cancellation;
use Ineersa\AcpSdk\JsonRpc\Connection;
use Ineersa\AcpSdk\JsonRpc\ConnectionClosedException;
use Ineersa\AcpSdk\Transport\StreamTransport;
use Revolt\EventLoop;
use function Amp\async;
use function Amp\delay;

// Two connections over in-memory pipes, the two ends of what would be one pair of standard streams.
$toAgent = new Pipe(1 << 20);
$fromAgent = new Pipe(1 << 20);
$agent = new Connection(new StreamTransport($toAgent->getSource(), $fromAgent->getSink()));
$client = new Connection(new StreamTransport($fromAgent->getSource(), $toAgent->getSink()));

// A client that never answers, as one whose user walked away.
$client->register('fs/read_text_file', static function (array $params, Cancellation $cancellation): array {
    delay(60, cancellation: $cancellation);

    return ['content' => 'too late'];
});

async($agent->run(...));
async($client->run(...));

// The agent asks the client to read a file, and waits for the answer.
$reading = $agent->sendRequest('fs/read_text_file', ['path' => 'README.md']);

// The client goes away: the input of the agent's connection ends. A call still waiting for its answer fails.
$toAgent->getSink()->end();

try {
    $reading->await();
} catch (ConnectionClosedException $exception) {
    echo 'the call failed with: ', $exception->getMessage(), PHP_EOL;
}

// The loop runs until both run() calls have returned. From then on nothing can be sent.
EventLoop::run();

try {
    $agent->sendRequest('session/prompt');
} catch (ConnectionClosedException $exception) {
    echo 'a new call throws: ', $exception->getMessage(), PHP_EOL;
}
```

<!-- output: docs/examples/rpc/the-end-of-the-input.php -->
```text
the call failed with: The connection is closed.
a new call throws: The connection is closed.
```

With `StreamTransport::stdio()` the standard descriptors are never closed: a write waiting for the output is
released on closing (`StandardOutputTest::testClosingReleasesAWriteWaitingForTheOutputWithoutClosingTheDescriptor`),
and a write that fails because the peer went away fails those waiting for it, the descriptors staying with the
process (`StandardOutputTest::testAnOutputThatIsGoneRefusesWhatIsWrittenToIt`). A message a read returned after
`close()` was called is not dispatched (`ConnectionTest::testAMessageAReadReturnedAfterTheCloseIsNotDispatched`),
and a `Connection` dropped without `close()` does what `close()` does: it fails its pending requests, cancels the
running handlers and closes its transport, which releases a write waiting for the peer
(`ConnectionTest::testAConnectionDroppedWithoutBeingClosedFailsTheRequestsPendingInIt`,
`ProcessTransportExitTest::testAConnectionDroppedWithoutBeingClosedTakesItsTransportWithIt`).

Answers are written outside the read loop: a peer that reads slowly does not stop the messages it sends from
being handled (`ConnectionTest::testAnAnswerThatWaitsForThePeerDoesNotStopTheReading`).

## Logging

A `Psr\Log\LoggerInterface` given to the connection, a `NullLogger` by default, receives what cannot be answered
in detail: a handler that throws anything but `JsonRpcException` at `error` with its method and exception, unless
its request was cancelled; a notification handler answering with a `JsonRpcException`, which would vanish since a
notification is never answered, and a message that cannot be read at `warning`. Only the reason, the length and
the method and id of such a message are logged, never its content. What goes over the wire stays generic, and a
logger that fails does not keep the connection from answering (`ConnectionLoggerTest`).
