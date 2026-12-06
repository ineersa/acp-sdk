# acp-sdk

Agent Client Protocol (ACP) SDK for PHP: agent and client sides.

Work in progress. This repository currently ships the **schema layer** (PHP
value objects for every type of [ACP v1](https://github.com/agentclientprotocol/agent-client-protocol),
generated from the official JSON schema), the **JSON-RPC layer** (a
newline-delimited transport over amp streams and one symmetric `Connection`)
and the **agent side** (an abstract `Agent` bound to the connection by
`AgentConnection`). The typed client side follows later.

## Requirements

- PHP 8.3 or later
- `amphp/amp` ^3, `amphp/byte-stream` ^2.1.2, `revolt/event-loop` ^1, `psr/log` ^3;
  `amphp/pipeline` before 1.2.1 and 1.2.2 are excluded, closing a connection over a pipe fails with them

## Installation

```bash
composer require ineersa/acp-sdk
```

## Schema values

Every type of the protocol lives under the `Ineersa\AcpSdk\Schema` namespace:

- plain objects are immutable classes with readonly properties, e.g. `ToolCallUpdate`;
- unions are an abstract base (`SessionUpdate`) with one final subclass per variant
  (`SessionUpdate\AgentMessageChunk`, ...) and an `Unknown…` subclass for data
  that matches no variant;
- enums are native backed enums, e.g. `ToolKind`.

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

- a required property that is missing or has the wrong type throws `\InvalidArgumentException`;
- an optional property with the wrong type is treated as absent (`null`);
- an unknown enum value is kept as the raw `string`/`int` next to the enum cases
  (`ToolKind::Read` or `'something_new'`) and serialized back as received;
- an unknown union variant is kept verbatim in `Union\UnknownUnion`, whose `$data`
  holds the original array, and serialized back as received;
- list items that fail to build are dropped; lists and maps that the schema marks
  as defaulting on `null` become an empty array;
- unknown properties are dropped.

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
- A handler throws `JsonRpcException` with a `Schema\Error` to answer with that
  error; any other exception becomes `-32603` without details, a
  `CancelledException` becomes `-32800`, an unknown method is answered with
  `-32601`, a malformed line with `-32700` or `-32600` and a message whose
  `jsonrpc` is not `"2.0"` with `-32600`. A result that cannot be encoded is
  answered with a bare `-32603`; a response that cannot be read is not
  answered and fails the request it seems to answer with `-32600`.
- A line longer than 4 MiB, the default maximum line length of `StreamTransport`
  (a constructor argument), ends the reads with an `Amp\ByteStream\StreamException`.
- `sendRequest()` returns an `Amp\Future` that resolves with the decoded
  result and fails with `JsonRpcException`, `CancelledException` or
  `ConnectionClosedException`; `sendNotification()` sends without expecting an
  answer. A send that fails closes the connection and throws the same
  `ConnectionClosedException`.
- Cancelling the `Cancellation` given to `sendRequest()` sends
  `$/cancel_request`; an incoming one cancels the cancellation of the matching
  handler, which is answered as cancelled.
- When the stream ends or `close()` is called, every pending request fails with
  one `ConnectionClosedException`, the running handlers are cancelled and no
  request can be sent anymore. On the end of the stream their answers are still
  sent before the transport is closed, waiting for the peer to read them;
  `close()` ends that wait, also while the standard input stays open.
- Answers are written outside the read loop: a peer that reads slowly does not
  stop the messages it sends from being handled.
- A `Psr\Log\LoggerInterface` given to the connection, a `NullLogger` by
  default, receives what cannot be answered in detail: a handler that throws
  anything but `JsonRpcException` at `error` with its method and exception; a
  notification handler answering with a `JsonRpcException`, which would vanish
  since a notification is never answered, and a message that cannot be read at
  `warning`. Only the reason, the length and the method and id of such a
  message are logged, never its content. What goes over the wire stays generic,
  and a logger that fails does not keep the connection from answering.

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
  `-32603` and is logged, like a result that cannot be encoded.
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

To upgrade: run `make fetch-schema tag=schema-vX.Y.Z`, then `make generate`, review
the diff and commit the schema and the generated code together.

## Development

```bash
make ci-stable   # composer update --prefer-stable, then cs, phpstan, tests, deptrac, check-generated
make ci-lowest   # the same with the lowest allowed development dependencies
```

## License

Apache-2.0. The vendored schema comes from
[agentclientprotocol/agent-client-protocol](https://github.com/agentclientprotocol/agent-client-protocol),
Apache-2.0, Copyright 2025 Zed Industries, Inc. and contributors.
