# acp-sdk

Agent Client Protocol (ACP) SDK for PHP: agent and client sides.

An agent and a client of [ACP v1](https://github.com/agentclientprotocol/agent-client-protocol), spoken to over
newline-delimited JSON-RPC 2.0 on amp v3, with a value object for every type of the protocol, generated from the
official JSON schema. The package is at 0.x; what changes from one version to the next is written in
[UPGRADE.md](UPGRADE.md).

## Supported protocol

ACP v1, from the stable schema. The code under `src/Schema/` is generated from the official JSON schema at the tag
`schema-v1.35.0` of
[agentclientprotocol/agent-client-protocol](https://github.com/agentclientprotocol/agent-client-protocol), vendored
under `resources/schema/v1/`. `ProtocolVersion::LATEST` is 1. The unstable v1 schema and v2 are not supported.
The tag is held by `VendoredSchemaTest::testSourceRecordsAnUpstreamRelease`, which refuses one that is not
`schema-v1.x.y`, and the version by `ProtocolVersionTest::testTheLatestVersionIsTheStableProtocolVersion1`; and
`ExamplesTest::testTheReadmeNamesTheSchemaTagTheCodeIsGeneratedFrom` holds this page to the tag `source.json`
records.

## What is in the package

- `Ineersa\AcpSdk\Schema`: a value object for every type of the protocol, generated from the official JSON schema
  (see [Supported protocol](#supported-protocol));
- `Ineersa\AcpSdk\JsonRpc` and `Ineersa\AcpSdk\Transport`: one symmetric `Connection` over any `Transport`, with
  `StreamTransport` for one message per line over a pair of amp streams, and `ProcessTransport` to run an agent as
  a subprocess;
- `Ineersa\AcpSdk\Agent`: the abstract `Agent`, bound to a connection by `AgentConnection`;
- `Ineersa\AcpSdk\Client`: the abstract `Client`, bound to a connection by `ClientConnection`.

## Stability

The package is before 1.0.

- A minor version (0.1 to 0.2) may break compatibility. Each break is listed in [UPGRADE.md](UPGRADE.md), with what
  to change.
- A patch version (0.2.0 to 0.2.1) changes no public behaviour.
- A class or a method marked `@internal` is not public API, and may change in any version.
- A new method of the protocol arrives in a minor version. [UPGRADE.md](UPGRADE.md) says whether an implementation
  of `Agent` or of `Client` has to add anything for it.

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

## Getting started

A client and the agent it runs are two programs. Both are complete: paste them into the root of your project, where
Composer's `vendor/` directory is.

### A client

A client is a class with two methods, `sessionUpdate` and `requestPermission`, bound to a `ClientConnection`. The
program starts the agent as a process, binds the client to a connection over its standard streams, and calls the
agent through that connection with typed methods, each returning an `Amp\Future`. The factory that builds the
client is given the connection, for a client that calls the agent from its methods; this one only listens.

<!-- sample: docs/examples/minimal-client.php -->
```php
require __DIR__.'/vendor/autoload.php';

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
use Ineersa\AcpSdk\Schema\StopReason;
use Ineersa\AcpSdk\Transport\ProcessTransport;
use Amp\Cancellation;
use function Amp\async;

final class PrintingClient extends Client
{
    public function sessionUpdate(SessionNotification $notification): void
    {
        $update = $notification->update;
        if ($update instanceof AgentMessageChunk && $update->content instanceof Text) {
            echo $update->content->text, PHP_EOL;
        }
    }

    public function requestPermission(RequestPermissionRequest $request, Cancellation $cancellation): RequestPermissionResponse
    {
        // A real client asks the user here, waiting on the cancellation too. This one allows the first option
        // the agent offers, and cancels the request when there is none to pick.
        return isset($request->options[0])
            ? new RequestPermissionResponse(new Selected($request->options[0]->optionId))
            : new RequestPermissionResponse(new Cancelled());
    }
}

// The agent is a command, spoken to over its standard input and output.
// Give it on the command line (php minimal-client.php my-agent --stdio); without one, the agent next to this file is run.
/** @var list<string> $arguments */
$arguments = array_slice($_SERVER['argv'], 1);
$command = [] === $arguments ? [PHP_BINARY, __DIR__.'/minimal-agent.php'] : $arguments;

$transport = ProcessTransport::start($command);
$connection = new ClientConnection(
    static fn (): PrintingClient => new PrintingClient(),
    $transport,
);

try {
    // Reads what the agent writes, in its own fiber, while the lines below call it.
    async($connection->run(...))->ignore();

    $initialized = $connection->initialize(new InitializeRequest(1, new ClientCapabilities()))->await();
    if (1 !== $initialized->protocolVersion) {
        // The agent settled on a version this client does not speak: it is not spoken to any further.
        throw new RuntimeException('The agent speaks protocol version '.$initialized->protocolVersion.', not 1.');
    }

    $session = $connection->newSession(new NewSessionRequest(cwd: getcwd() ?: sys_get_temp_dir(), mcpServers: []))->await();

    $stopped = $connection->prompt(new PromptRequest($session->sessionId, [new Text('Hello!')]))->await();
    $stopReason = $stopped->stopReason;

    echo 'The turn ended: ', $stopReason instanceof StopReason ? $stopReason->value : $stopReason, PHP_EOL;

    // Closing ends the input of the agent, which asks it to exit. exitCode() answers once it did and once all it
    // wrote to its stderr was logged.
    $transport->close();
    echo 'The agent exited with ', $transport->exitCode()->await(), PHP_EOL;
} finally {
    // However this ends: the input of the agent is ended, and an agent still running after 5 seconds is killed.
    $transport->close();
}
```

### An agent

An agent is a class with four methods at least, bound to an `AgentConnection`. The program binds it to a connection
over the standard streams of its process and runs the loop for as long as the client keeps the connection.

<!-- sample: docs/examples/minimal-agent.php -->
```php
require __DIR__.'/vendor/autoload.php';

use Ineersa\AcpSdk\Agent\Agent;
use Ineersa\AcpSdk\Agent\AgentConnection;
use Ineersa\AcpSdk\Agent\ProtocolVersion;
use Ineersa\AcpSdk\Schema\AgentCapabilities;
use Ineersa\AcpSdk\Schema\CancelNotification;
use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\InitializeRequest;
use Ineersa\AcpSdk\Schema\InitializeResponse;
use Ineersa\AcpSdk\Schema\NewSessionRequest;
use Ineersa\AcpSdk\Schema\NewSessionResponse;
use Ineersa\AcpSdk\Schema\PromptRequest;
use Ineersa\AcpSdk\Schema\PromptResponse;
use Ineersa\AcpSdk\Schema\SessionNotification;
use Ineersa\AcpSdk\Schema\SessionUpdate\AgentMessageChunk;
use Ineersa\AcpSdk\Schema\StopReason;
use Ineersa\AcpSdk\Transport\StreamTransport;
use Amp\Cancellation;
use Revolt\EventLoop;
use function Amp\async;

final class EchoAgent extends Agent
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
        return new NewSessionResponse(sessionId: 'echo');
    }

    public function prompt(PromptRequest $request, Cancellation $cancellation): PromptResponse
    {
        foreach ($request->prompt as $block) {
            if ($block instanceof Text) {
                // A session update is a notification: nobody answers it, and the call returns once its line is written.
                $this->connection->sessionUpdate(new SessionNotification(
                    $request->sessionId,
                    new AgentMessageChunk(new Text('You said: '.$block->text)),
                ));
            }
        }

        return new PromptResponse(stopReason: StopReason::EndTurn);
    }

    public function cancel(CancelNotification $notification): void
    {
        // A prompt here ends at once, so there is nothing to stop.
    }
}

// The client speaks to this process over its standard input and output.
$connection = new AgentConnection(
    static fn (AgentConnection $connection): EchoAgent => new EchoAgent($connection),
    StreamTransport::stdio(),
);

// Reads what the client sends, in its own fiber, for as long as the input lasts.
async($connection->run(...));
EventLoop::run();
```

### Run them

```bash
php minimal-client.php
```

<!-- output: docs/examples/minimal-client.php -->
```text
You said: Hello!
The turn ended: end_turn
The agent exited with 0
```

The client runs the agent next to it. To talk to another agent, give its command:
`php minimal-client.php my-agent --stdio`.

### Amp, in one page

The SDK runs on amp v3. A call to the agent returns an `Amp\Future`, and `await()` gives its result. In the two
programs above, `await()` is called from the main script, where it runs the event loop until the future resolves;
inside a fiber it suspends that fiber alone and lets the loop run others. A handler of a connection, and so every
method of an agent and of a client, runs in a fiber of its own. What needs the loop for long, such as the `run()`
of a connection, is started in a fiber; the loop is run from the main script, and returns once nothing is left to do.

<!-- sample: docs/examples/fibers.php -->
```php
use Revolt\EventLoop;
use function Amp\async;
use function Amp\delay;

// async() gives a closure a fiber of its own. It does not run at once: the event loop runs it when it next ticks.
$work = async(function (): string {
    echo 'the fiber started', PHP_EOL;
    delay(0); // Suspends this fiber alone, until the next tick of the loop: nothing else waits for it.
    echo 'the fiber went on', PHP_EOL;

    return 'done';
});

echo 'the main script went on', PHP_EOL;

// await() outside every fiber, as in a script, runs the event loop until the future is resolved.
$result = $work->await();
echo 'the future resolved with ', $result, PHP_EOL;

// Whatever needs the loop for long, such as the run() of a connection, is started in a fiber; the loop is then run
// here, and returns once nothing is left to do.
async(function (): void {
    echo 'a second fiber started', PHP_EOL;
});
EventLoop::run();
echo 'the loop came to an end', PHP_EOL;
```

<!-- output: docs/examples/fibers.php -->
```text
the main script went on
the fiber started
the fiber went on
the future resolved with done
a second fiber started
the loop came to an end
```

### The scripts of the other pages

The other pages show short scripts, each complete but for the line that loads an autoloader. One is run from the
root of a checkout of this repository, after `composer install`, with the autoloader loaded first:

```bash
php -r 'require "vendor/autoload.php"; require "docs/examples/fibers.php";'
```

### A longer tour

The two programs above leave out what an agent and a client do beyond one turn. Four files show it: the classes
`TourAgent.php` and `TourClient.php`, and the programs `tour-agent.php` and `tour-client.php`, all under
`docs/examples/`. Each is shown whole on its page, the agent on [Agent](docs/agent.md) and the client with the
program that runs it on [Client](docs/client.md). Paste the four next to the two above and run:

```bash
php tour-client.php
```

Its transcript is on the [client](docs/client.md#the-program-that-runs-the-tour) page. It shows a tool call the
client allows, a form the user is asked for, a turn cancelled by the client, a call the client gives up, and an
error of the agent's own. One rule of the transcript is worth knowing before you write an agent: a turn the user
cancels ends with `StopReason::Cancelled`, which the agent answers itself from `prompt()`; the `session/cancel`
notification reaches the agent's `cancel()`, which has to make the prompt return.

## The documentation

| Page | What it covers |
| --- | --- |
| [Schema values](docs/schema-values.md) | building and reading a value, tolerance towards other protocol versions, omitted and `null`, the `{}` and `[]` limitation |
| [JSON-RPC connection](docs/connection.md) | handlers, errors, sending, cancellation, closing, logging |
| [Agent](docs/agent.md) | what an agent is asked, calling the client, the tour agent |
| [Client](docs/client.md) | what a client is asked, calling the agent, cancelling a turn, the tour client |
| [Process transport](docs/process-transport.md) | running an agent as a subprocess |
| [Testing an agent or a client](docs/testing.md) | in-process, with PHPUnit, the SDK and amp |
| [Schema and wire fixtures](docs/schema.md) | the generated code, regenerating, the fixtures upstream wrote |

Every statement those pages make is held by a test, and the page names it.

## Development

```bash
make ci-stable   # composer update --prefer-stable, then cs, phpstan, tests, deptrac, check-generated
make ci-lowest   # the same with the lowest allowed development dependencies
```

The pages show samples that are files under `docs/examples/` and `tests/Unit/Docs/`, and
`tests/Unit/Docs/ExamplesTest.php` holds each page to the file it shows: after changing a sample, paste it again
under the comment that names it.

## License

Apache-2.0. The vendored schema and the wire fixtures under `tests/Fixtures/wire/` come from
[agentclientprotocol/agent-client-protocol](https://github.com/agentclientprotocol/agent-client-protocol),
Apache-2.0, Copyright 2025 Zed Industries, Inc. and contributors.
