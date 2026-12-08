# acp-sdk

Agent Client Protocol (ACP) SDK for PHP: agent and client sides.

Work in progress. This repository currently ships the **schema layer** (PHP
value objects for every type of [ACP v1](https://github.com/agentclientprotocol/agent-client-protocol),
generated from the official JSON schema), the **JSON-RPC layer** (a
newline-delimited transport over amp streams and one symmetric `Connection`),
the **agent side** (an abstract `Agent` bound to the connection by
`AgentConnection`) and the **client side** (an abstract `Client` bound by
`ClientConnection`, and `ProcessTransport` to run an agent as a subprocess).

## Requirements

- PHP 8.3 or later
- `amphp/amp` ^3, `amphp/byte-stream` ^2.1.2, `amphp/process` ^2.1.2, `revolt/event-loop` ^1, `psr/log` ^3;
  `amphp/pipeline` before 1.2.1 and 1.2.2 are excluded, closing a connection over a pipe fails with them,
  and killing a process makes `amphp/process` before 2.1.2 write `Killed` to its stderr
- `ext-posix` to run an agent with `ProcessTransport` on POSIX (suggested)

## Installation

```bash
composer require ineersa/acp-sdk
```

What changes from one version of the SDK to the next is written in [UPGRADE.md](UPGRADE.md).

## Schema values

Every type of the protocol lives under the `Ineersa\AcpSdk\Schema` namespace:

- plain objects are immutable classes with readonly properties, e.g. `ToolCallUpdate`;
- unions are an abstract base (`SessionUpdate`) with one final subclass per variant
  (`SessionUpdate\AgentMessageChunk`, ...) and an `Unknown…` subclass for data
  that matches no variant;
- enums are native backed enums, e.g. `ToolKind`;
- a property that may be omitted and may be `null` is typed `T|JsonNull|null`: `null` is an omitted member and
  `JsonNull::VALUE` a `null` the peer wrote (see [Omitted and null](#omitted-and-null)).

Build a value from decoded JSON with `fromArray()` and turn it back into
JSON-serializable data with `jsonSerialize()`:

```php
use Ineersa\AcpSdk\Schema\SessionUpdate;
use Ineersa\AcpSdk\Schema\SessionUpdate\AgentMessageChunk;
use Ineersa\AcpSdk\Schema\ToolCallUpdate;

$update = ToolCallUpdate::fromArray(json_decode($json, true, flags: JSON_THROW_ON_ERROR));
$wire = json_encode($update, JSON_THROW_ON_ERROR);

// Unions pick their variant from the discriminator property:
$sessionUpdate = SessionUpdate::fromArray(['sessionUpdate' => 'agent_message_chunk', /* ... */]);
assert($sessionUpdate instanceof AgentMessageChunk);
```

The `_meta` property is exposed as `$meta` and written back as `_meta`.

### Tolerance towards other protocol versions

A peer may send data that this version of the schema does not know. `fromArray()`
follows these rules instead of failing on it:

- a required property that is missing or has the wrong type throws `\InvalidArgumentException`; the one that
  also accepts `null` (`CancelRequestNotification::$requestId`) must be there, its value alone may be `null`
  (see [Omitted and null](#omitted-and-null));
- an optional property with the wrong type is treated as absent (`null`);
- an unknown enum value is kept as the raw `string`/`int` next to the enum cases
  (`ToolKind::Read` or `'something_new'`) and serialized back as received;
- a union is read by the variant its tag selects (`'form'` gives
  `CreateElicitationRequest\Form`), or, when that tag is a string no variant knows, by the variant
  that takes any tag (`CreateElicitationRequest\Other`), and otherwise, also for a tag that is not
  a string, by the first variant without a tag that accepts the data
  (`McpServer\Stdio` for `{"type": "acp", "name": "s", "command": "x"}`). The rules above apply to
  that variant, and one more does: a value that is an instance of none of the alternatives a variant
  folds in is refused (an elicitation needs a `sessionId` or a `requestId`). A variant without a tag
  writes the value back without the tag it came with;
- a value that no variant takes is kept verbatim in the union's `Unknown…` subclass
  (`SessionUpdate\UnknownSessionUpdate` for a session update), whose `$data` holds
  the original array, and serialized back as received, an empty object in it aside
  (see the limitation below);
- list items that fail to build are dropped; a list or a map that the schema marks
  as defaulting on `null` becomes an empty array when the peer writes `null`, and, when it
  is required, also when the peer leaves it out;
- unknown properties are dropped.

### Omitted and null

Where the schema lets a property be omitted and be `null`, the two do not always mean the same: of
`SessionUpdate\SubagentUpdate::$title` it says "Omitted means unchanged. `null` clears it." Such a property is
typed `string|JsonNull|null`:

- `null` is an omitted member, as before;
- `JsonNull::VALUE` is a `null` the peer wrote: `fromArray()` keeps it, and `jsonSerialize()` writes it as `null`
  again. It is read back with the class's `wasNull()`, which is the same as comparing the property with
  `JsonNull::VALUE`.

```php
use Ineersa\AcpSdk\JsonNull;
use Ineersa\AcpSdk\Schema\SessionUpdate;
use Ineersa\AcpSdk\Schema\SessionUpdate\SubagentUpdate;

// Sending:
new SubagentUpdate(sessionId: 'sess_1');                          // no `title` member
new SubagentUpdate(sessionId: 'sess_1', title: null);             // the same: `null` omits the member
new SubagentUpdate(sessionId: 'sess_1', title: JsonNull::VALUE);  // "title": null, which clears it

// Reading:
$update = SessionUpdate::fromArray(['sessionUpdate' => 'subagent_update', 'sessionId' => 'sess_1', 'title' => null]);
assert($update instanceof SubagentUpdate);
$update->wasNull('title');  // true: the peer wrote `"title": null`
\is_string($update->title); // false: there is no title
```

**What this means for a reader of decoded values.** A nullable property of a value built by `fromArray()` can
hold `JsonNull::VALUE`, so `null !== $update->title` no longer means "there is a title": it holds for a `null`
the peer wrote as well. Ask for what the property holds: `\is_string($update->title)` for the title, or
`$update->capabilities instanceof SubagentSessionCapabilities` for the capabilities, and `$update->wasNull('title')`
for a `null` the peer wrote. `wasNull()`, which a class has when it has a nullable property, takes the PHP name of
the property (`meta` for `_meta`) and throws `\InvalidArgumentException` for a name the class does not have or a
property that may not be null.

`CancelRequestNotification::$requestId` is required and accepts `null`: it has no default and is always written.
`new CancelRequestNotification(requestId: null)` is `{"requestId": null}`, and `fromArray([])` throws.

A property that may be omitted but may not be `null` in the schema keeps the type it had (`?T`, or `mixed`), and
a `null` the peer wrote on it is read as an omitted member.

### A known limitation: `{}` and `[]`

Incoming JSON is decoded to PHP arrays, so an empty JSON object and an empty
JSON list arrive as the same value, `[]`. A `mixed` value, such as the `rawInput`
or `rawOutput` of a tool call, is written back as it was decoded, a `null` being
treated as absent: an empty object goes back out as a list. This tool call:

```json
{"sessionUpdate":"tool_call","toolCallId":"t","title":"T","rawInput":{}}
```

read with `fromArray()` and written with `jsonSerialize()` again has
`"rawInput":[]`. An object whose keys are `0`, `1`, ... arrives as a list as well,
so a result of that shape is refused for a typed call (`The result of <method> must
be an object.`).

What the SDK shapes itself is not affected: an empty `params` or `result` goes
out as `{}`, and so does the `_meta` of a value the SDK builds. Inside a value
it keeps verbatim, an unknown union variant for one, an empty object is still
written as a list. To send an empty object in a `mixed` value, give it as
`(object) []` or `new \stdClass()`.

## JSON-RPC connection

`Ineersa\AcpSdk\JsonRpc\Connection` is one end of a JSON-RPC 2.0 connection;
the agent side and the client side use the same class over any
`Ineersa\AcpSdk\Transport\Transport`. `StreamTransport` carries one message
per line over a pair of amp streams, and `StreamTransport::stdio()` uses the
standard input and output of the process:

```php
use Ineersa\AcpSdk\JsonRpc\Connection;
use Ineersa\AcpSdk\Transport\StreamTransport;
use Revolt\EventLoop;
use function Amp\async;

$connection = new Connection(StreamTransport::stdio());

$connection->register('initialize', static fn (array $params): array => [
    'protocolVersion' => 1,
    'agentCapabilities' => [],
]);

async($connection->run(...));
EventLoop::run();
```

- A handler receives `(array $params, Cancellation $cancellation)`, runs in its
  own fiber and returns the result of the request; a notification is never
  answered. Params are always sent as an object, `{}` when empty, and an empty
  result is sent as `{}` too. Messages are decoded as arrays, so an empty JSON
  object and an empty JSON array are not told apart in what is received.
- A method has one handler: `register()` throws `\InvalidArgumentException` when
  the method already has one, and that one stays. `AgentConnection` and
  `ClientConnection` register the methods of their side themselves, so what is
  left to register through `connection()` is an extension method.
- A handler throws `JsonRpcException` with a `Schema\Error` to answer with that
  error; any other exception becomes `-32603` without details, unless the
  request was cancelled, when it becomes `-32800` like a `CancelledException`
  would, whether the handler noticed the cancellation or not. An unknown
  method is answered with `-32601`, a malformed line with `-32700` or `-32600`,
  and a message whose `jsonrpc` is not `"2.0"` with `-32600`. A result that
  cannot be encoded is answered with a bare `-32603`; a response that cannot
  be read is not answered and fails the request it seems to answer with
  `-32600`.
- A line longer than 4 MiB, the default maximum line length of `StreamTransport`
  (a constructor argument), ends the reads with an `Amp\ByteStream\StreamException`.
- `sendRequest()` returns an `Amp\Future` that resolves with the decoded
  result and fails with `JsonRpcException`, `CancelledException` or
  `ConnectionClosedException`; `sendNotification()` sends without expecting an
  answer. `sendRequest()` returns its future at once, without waiting for its
  line to be written, so that a request to a peer that reads nothing can be
  given up on; `sendNotification()` waits for its own write. What is sent
  reaches the transport in the order it was given. A write the transport
  refuses closes the connection: every pending request, the one whose line it
  was included, fails with `ConnectionClosedException`, the calls waiting for
  their own write throw it, and so does the next `sendRequest()`.
- Cancelling the `Cancellation` given to `sendRequest()` sends
  `$/cancel_request`; an incoming one cancels the cancellation of the matching
  handler, which is answered as cancelled if it fails without giving an error
  of its own, and with its result if it returns.
- When the stream ends or `close()` is called, every pending request fails with
  one `ConnectionClosedException`, the running handlers are cancelled and no
  request can be sent anymore. On the end of the stream their answers, and
  anything else given to be sent, are still written before the transport is
  closed, waiting for the peer to read them; `close()` ends that wait. The
  line of a request that failed is not waited for, though the transport may
  still hold it: nothing is left to be told by it. With
  `StreamTransport::stdio()` the standard descriptors are never closed: a
  write waiting for the output is released on closing, and a write that fails
  because the peer went away fails those waiting for it, the descriptors
  staying with the process. A message a read returned after `close()` was
  called is not dispatched, and a `Connection` dropped without `close()` does
  what `close()` does: it fails its pending requests, cancels the running
  handlers and closes its transport, which releases a write waiting for the
  peer.
- Answers are written outside the read loop: a peer that reads slowly does not
  stop the messages it sends from being handled.
- A `Psr\Log\LoggerInterface` given to the connection, a `NullLogger` by
  default, receives what cannot be answered in detail: a handler that throws
  anything but `JsonRpcException` at `error` with its method and exception,
  unless its request was cancelled; a notification handler answering with a
  `JsonRpcException`, which would vanish since a notification is never
  answered, and a message that cannot be read at `warning`. Only the reason,
  the length and the method and id of such a message are logged, never its
  content. What goes over the wire stays generic, and a logger that fails does
  not keep the connection from answering.

## Agent

`Ineersa\AcpSdk\Agent\Agent` is the contract of the agent side of ACP v1:
one typed method per method the client can call, taking and returning the
schema values of the same name. `AgentConnection` binds an implementation to
the `Connection` it creates from a transport, routes every incoming request to
its method and gives the agent typed calls to the client:

```php
use Ineersa\AcpSdk\Agent\Agent;
use Ineersa\AcpSdk\Agent\AgentConnection;
use Ineersa\AcpSdk\Agent\ProtocolVersion;
use Ineersa\AcpSdk\Schema\AgentCapabilities;
use Ineersa\AcpSdk\Schema\CancelNotification;
use Ineersa\AcpSdk\Schema\InitializeRequest;
use Ineersa\AcpSdk\Schema\InitializeResponse;
use Ineersa\AcpSdk\Schema\NewSessionRequest;
use Ineersa\AcpSdk\Schema\NewSessionResponse;
use Ineersa\AcpSdk\Schema\PromptRequest;
use Ineersa\AcpSdk\Schema\PromptResponse;
use Ineersa\AcpSdk\Schema\StopReason;
use Ineersa\AcpSdk\Transport\StreamTransport;
use Amp\Cancellation;
use Revolt\EventLoop;
use function Amp\async;

final class MyAgent extends Agent
{
    public function __construct(private readonly AgentConnection $connection)
    {
    }

    public function initialize(InitializeRequest $request): InitializeResponse
    {
        return new InitializeResponse(
            ProtocolVersion::negotiate($request->protocolVersion),
            new AgentCapabilities(),
        );
    }

    public function newSession(NewSessionRequest $request, Cancellation $cancellation): NewSessionResponse
    {
        return new NewSessionResponse(sessionId: '...');
    }

    public function prompt(PromptRequest $request, Cancellation $cancellation): PromptResponse
    {
        // The client is reached through the connection with typed calls, e.g.
        // $this->connection->sessionUpdate(...) or ->requestPermission(...).

        return new PromptResponse(stopReason: StopReason::EndTurn);
    }

    public function cancel(CancelNotification $notification): void
    {
    }
}

$agentConnection = new AgentConnection(
    static fn (AgentConnection $connection): MyAgent => new MyAgent($connection),
    StreamTransport::stdio(),
);

async($agentConnection->run(...));
EventLoop::run();
```

- `initialize`, `newSession`, `prompt` and the `session/cancel` notification
  are abstract; every other method has a default that answers `-32601` until
  it is overridden. The factory receives the `AgentConnection` so the agent can
  call the client from its methods; `run()` and `close()` are delegated, and
  `connection()` returns the `Connection` underneath for methods outside the
  protocol.
- The params of a request are built with the `fromArray()` of its DTO; a
  failure answers `-32602` with the reason as `data`. What a method returns is
  sent as its `jsonSerialize()` gives it. A `JsonRpcException` is answered with
  its error and a `CancelledException` with `-32800`; anything else becomes
  `-32603` and is logged, like a result that cannot be encoded, unless the
  request was cancelled, when it becomes `-32800` and is not logged.
- `newSession`, `loadSession`, `resumeSession` and `prompt` receive the
  `Cancellation` of their request, which a `$/cancel_request` of the peer or
  the closing of the connection cancels. `session/cancel` only reaches
  `cancel()`: a prompt that stops because the user cancelled it answers
  `StopReason::Cancelled` itself.
- `ProtocolVersion::LATEST` is the latest protocol version the SDK supports;
  `ProtocolVersion::negotiate()` keeps the version the client asks for when it
  is supported and answers the latest one otherwise.
- `sessionUpdate()` and `completeElicitation()` send notifications.
  `requestPermission()`, `readTextFile()`, `writeTextFile()`, `createTerminal()`,
  `terminalOutput()`, `waitForTerminalExit()`, `killTerminal()`,
  `releaseTerminal()` and `createElicitation()` return an `Amp\Future` that
  resolves with the response DTO. The request methods take the
  `Cancellation` of the wait as their last argument: requested, it sends
  `$/cancel_request` to the client and fails the future with
  `CancelledException`. A future also fails with `JsonRpcException` when the
  client answers with an error, with `InvalidArgumentException` when its
  result does not build the response and with `ConnectionClosedException`
  when the connection closes; once it is closed, the methods throw that
  exception instead of returning a future.

## Client

`Ineersa\AcpSdk\Client\Client` is the contract of the client side of ACP v1:
one typed method per method the agent can call, taking and returning the
schema values of the same name. `ClientConnection` binds an implementation to
the connection it creates from a transport, routes every incoming request to
its method and gives the client typed calls to the agent:

```php
use Ineersa\AcpSdk\Client\Client;
use Ineersa\AcpSdk\Client\ClientConnection;
use Ineersa\AcpSdk\Schema\ClientCapabilities;
use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\InitializeRequest;
use Ineersa\AcpSdk\Schema\NewSessionRequest;
use Ineersa\AcpSdk\Schema\PromptRequest;
use Ineersa\AcpSdk\Schema\RequestPermissionOutcome\Cancelled;
use Ineersa\AcpSdk\Schema\RequestPermissionOutcome\Selected;
use Ineersa\AcpSdk\Schema\RequestPermissionRequest;
use Ineersa\AcpSdk\Schema\RequestPermissionResponse;
use Ineersa\AcpSdk\Schema\SessionNotification;
use Ineersa\AcpSdk\Schema\SessionUpdate\AgentMessageChunk;
use Ineersa\AcpSdk\Transport\ProcessTransport;
use Amp\Cancellation;
use function Amp\async;

final class MyClient extends Client
{
    public function __construct(private readonly ClientConnection $connection)
    {
    }

    public function sessionUpdate(SessionNotification $notification): void
    {
        $update = $notification->update;
        if ($update instanceof AgentMessageChunk && $update->content instanceof Text) {
            echo $update->content->text, PHP_EOL;
        }
    }

    public function requestPermission(RequestPermissionRequest $request, Cancellation $cancellation): RequestPermissionResponse
    {
        // The options are the agent's, in no particular order: they are shown, and the user picks one.
        foreach ($request->options as $index => $option) {
            echo '  ', $index, ' ', $option->name, PHP_EOL;
        }

        $picked = (int) readline('Pick an option: ');

        // Nothing was picked, or there was nothing to pick from: the request is cancelled, not granted.
        return isset($request->options[$picked])
            ? new RequestPermissionResponse(new Selected($request->options[$picked]->optionId))
            : new RequestPermissionResponse(new Cancelled());
    }
}

// The agent is a command, spoken to over its standard input and output.
$transport = ProcessTransport::start(['my-agent', '--stdio']);
$clientConnection = new ClientConnection(
    static fn (ClientConnection $connection): MyClient => new MyClient($connection),
    $transport,
);

try {
    async($clientConnection->run(...))->ignore();

    $initialized = $clientConnection->initialize(new InitializeRequest(1, new ClientCapabilities()))->await();
    if (1 !== $initialized->protocolVersion) {
        // The agent did not take the version asked for and offers another one: it is not spoken to.
        throw new RuntimeException('The agent speaks protocol version '.$initialized->protocolVersion.'.');
    }

    $session = $clientConnection->newSession(new NewSessionRequest(cwd: getcwd(), mcpServers: []))->await();
    $clientConnection->prompt(new PromptRequest($session->sessionId, [new Text('List the files')]))->await();

    $clientConnection->close();

    // Once everything the agent wrote to its stderr was logged.
    $exitCode = $transport->exitCode()->await();
    echo 'The agent exited with ', $exitCode, PHP_EOL;
} finally {
    // However this ends, the input of the agent is ended, and the agent is killed after its grace period.
    $transport->close();
}
```

- `sessionUpdate` and `requestPermission` are abstract. Every other method
  answers `-32601` until it is overridden, except `completeElicitation`, a
  notification, which is simply ignored. The factory receives the
  `ClientConnection` so the client can call the agent from its methods;
  `run()` and `close()` are delegated, and `connection()` returns the
  `Connection` underneath for methods outside the protocol.
- The params of a request are built with the `fromArray()` of its DTO; a
  failure answers `-32602` with the reason as `data`. What a method returns is
  sent as its `jsonSerialize()` gives it. A `JsonRpcException` is answered with
  its error and a `CancelledException` with `-32800`; anything else becomes
  `-32603` and is logged, like a result that cannot be encoded, unless the
  request was cancelled, when it becomes `-32800` and is not logged.
- `requestPermission`, `waitForTerminalExit` and `createElicitation` receive
  the `Cancellation` of their request, which a `$/cancel_request` of the agent,
  a cancelled turn (see `cancel()`) or the closing of the connection requests:
  a method waiting for the user should wait on it.
- `initialize`, `authenticate`, `logout`, `newSession`, `loadSession`,
  `resumeSession`, `listSessions`, `closeSession`, `deleteSession`, `prompt`,
  `setSessionMode` and `setSessionConfigOption` return an `Amp\Future` that
  resolves with the response DTO; `cancel()` sends the `session/cancel`
  notification. A future fails with `JsonRpcException` when the agent answers
  with an error, such as `auth_required` (`-32000`) from `newSession()` when the
  agent wants the client to authenticate first, with
  `InvalidArgumentException` when its result does not build the response and
  with `ConnectionClosedException` when the connection closes; once it is
  closed, the methods throw that exception instead of returning a future.
- `initialize()` answers the `protocolVersion` the agent settled on: the one
  asked for when the agent supports it, the latest it supports otherwise. The
  protocol says to disconnect when it is not one the client speaks, as the
  example does.
- The last argument of a request method is the `Cancellation` of the wait:
  requested, it sends `$/cancel_request` to the agent and fails the future with
  `CancelledException`.
- `cancel()` ends the turn of a session from the client's side, before the
  `session/cancel` notification is written, since that write waits for the
  agent to read it: every permission request still pending in that turn is
  answered with the `cancelled` outcome, as the protocol requires, whatever
  the client would answer, and the `Cancellation` given to `requestPermission`
  is requested, so a client waiting for the user stops waiting. A permission
  request arriving once the turn is cancelled is answered the same way without
  asking the client; the next `prompt()` starts a turn of its own.
- The example awaits its futures from the main script, which runs the event
  loop until each of them resolves; inside a fiber, `await()` suspends as usual.

## Process transport

`Ineersa\AcpSdk\Transport\ProcessTransport` runs an agent as a subprocess and
carries the protocol over its standard input and output:

- `ProcessTransport::start()` takes the command, either as an array whose
  arguments are each escaped for the shell or as a string run as it is, with
  the shell of POSIX systems parsing it, then a working directory, an
  environment added to the one the command inherits, a
  `Psr\Log\LoggerInterface` and the exit grace period in seconds, 5 by
  default. It needs `ext-posix` on POSIX.
- What the process writes to its stderr is never dropped: each line goes to
  the logger at `info`, in the order it was written however long the logger
  takes (it may suspend inside `log()`), or to the error log of PHP when there
  is none; a logger that fails does not keep the stderr from being read. A
  process that ends with an exit code other than 0 is reported at `warning`.
- `close()` ends the input of the process, which is how an agent is asked to
  exit, and kills the process once the grace period has passed without it
  exiting. A transport that is dropped without being closed is closed the same
  way, also while its logger is still being handed a line, which is still
  forwarded; a copy cannot be made of it.
- `exitCode()` returns an `Amp\Future` that resolves with the exit code,
  whether the process ended by itself or was killed, once everything the
  process wrote to its stderr was handed to the logger.
- Once the process has exited, what it left in its output is still delivered,
  then the reads end and the stderr is closed without waiting for the ends of
  the pipes: a process the agent started may have inherited them and keep them
  open for good. At most a mebibyte of its output and of its stderr is read
  past the exit, so what such a process writes from then on is neither read
  nor forwarded.

## Generated code

`src/Schema/` is generated; never edit it by hand.

| Command | Purpose |
| --- | --- |
| `php tools/generate-schema.php` or `make generate` | regenerate `src/Schema/` from `resources/schema/v1/schema.json` |
| `php tools/generate-schema.php --check` or `make check-generated` | exit with 1 when the generated code is stale (run in CI) |
| `php tools/fetch-schema.php schema-vX.Y.Z` or `make fetch-schema tag=schema-vX.Y.Z` | vendor another schema release |

The vendored schema lives in `resources/schema/v1/` (`schema.json`, `meta.json`
and the upstream `LICENSE`); `source.json` next to them records the tag, the
commit and the SHA-256 of each file. Generation works offline from this copy.

The generator lives under `tools/Generator/`: `Model/` is what the schema says, `Interpret/` turns a
schema document into the model and `Render/` turns the model into PHP. `tools/generate-schema.php`
only runs it; it needs the development dependencies installed (`composer install`), because its
classes are autoloaded through the `autoload-dev` section of `composer.json`.

To upgrade: run `make fetch-schema tag=schema-vX.Y.Z`, then `make generate`, review
the diff and commit the schema and the generated code together.

## Wire fixtures

The tests also read what upstream wrote. `tests/Fixtures/wire/` holds the messages and values of the
Agent Client Protocol's documentation, of the schema crate's v1 tests and of its schema tests, taken from
the commit `resources/schema/v1/source.json` names and not edited. Two manifests say of each where it
comes from, what upstream states of it and what the vendored schema says; `NOTICE` says how they were
taken.

- `manifest.json` is written by the fetch tool. It holds the fixtures of the documentation pages
  (`docs/`) and of the schema tests' scope table (`scope/`).
- `frozen.json` is kept by hand. It holds those of the schema crate's tests (`rust/` and `dispatch/`),
  which were taken once at commit `065b579`. A later schema update adds or corrects them by hand,
  against upstream; no tool writes there.
- The `scope/` fixtures are constants restated by hand from one table of the Node schema tests. The
  fetch refuses to write when upstream's lines of that table have changed (`Scope::AS_READ`).

`tests/Support/WireDifferences.php` lists every fixture the SDK reads differently today, with its
cause, to be fixed by a later change or by design, and with every difference: what the SDK writes back
differs from what went in exactly where the list says, and nowhere else. When a fix makes one of its
entries false, a test fails until the entry is deleted.

After a re-pin, run `php tools/fetch-wire-fixtures.php` or `make fetch-wire-fixtures`; it needs the
network. It refreshes `docs/` and `scope/` and leaves everything else alone. It stops before writing
anything when the tree lacks a source (the documentation pages or the licence), when the tree is not
the pinned commit's where the pin is a hash, or when the Node scope table it reads is not the one it
read.

## Development

```bash
make ci-stable   # composer update --prefer-stable, then cs, phpstan, tests, deptrac, check-generated
make ci-lowest   # the same with the lowest allowed development dependencies
```

## License

Apache-2.0. The vendored schema and the wire fixtures under `tests/Fixtures/wire/` come from
[agentclientprotocol/agent-client-protocol](https://github.com/agentclientprotocol/agent-client-protocol),
Apache-2.0, Copyright 2025 Zed Industries, Inc. and contributors.
