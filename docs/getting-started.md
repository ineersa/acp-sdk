# Getting started

A client and the agent it runs are two programs. Both are complete: paste them into the root of your project, where
Composer's `vendor/` directory is, and run the client as [below](#run-them). This page shows both whole, with what each
part does, then the little of amp the two need, and a longer tour.

## A client

A client is a class with two methods, `sessionUpdate` and `requestPermission`, bound to a `ClientConnection`. The
program starts the agent as a process, binds the client to a connection over its standard streams, and calls the
agent through that connection with typed methods, each returning an `Amp\Future`. The factory that builds the
client is given the connection, for a client that calls the agent from its methods; this one only listens. It prints
with `echo`: a client owns its standard output, which the protocol does not use.

<!-- sample: docs/examples/minimal-client.php -->
```php
<?php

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

## An agent

An agent is a class with four methods at least, bound to an `AgentConnection`. The program binds it to a connection
over the standard streams of its process and runs it for as long as the client keeps the connection.

Its standard output carries the protocol alone, so the program sends PHP's reports to the standard error on its first
line, and writes why the connection ended there too, when it failed. Nothing else may be written to the standard
output: what that means for an agent is under
[Stdout belongs to the protocol](agent.md#stdout-belongs-to-the-protocol).

<!-- sample: docs/examples/minimal-agent.php -->
```php
<?php

// The standard output carries the protocol alone: PHP reports to the standard error, from the first line on.
ini_set('display_errors', 'stderr');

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

// Reads what the client sends for as long as the input lasts. Why it ended, when it failed, goes to the standard error,
// and the exit code says so: a line longer than the transport takes ends it so, for one.
try {
    $connection->run();
} catch (Throwable $e) {
    fwrite(STDERR, 'The connection ended: '.$e->getMessage().PHP_EOL);
    exit(1);
}
```

## Run them

```bash
php minimal-client.php
```

It prints the three lines the [README](../README.md#getting-started) shows. The client runs the agent next to it.
To talk to another agent, give its command: `php minimal-client.php my-agent --stdio`.

## Amp, in one page

The SDK runs on amp v3. A call to the agent returns an `Amp\Future`, and `await()` gives its result. In the two
programs above, `await()` is called from the main script, where it runs the event loop until the future resolves;
inside a fiber it suspends that fiber alone and lets the loop run others. A handler of a connection, and so every
method of an agent and of a client, runs in a fiber of its own. What needs the loop for long while the script goes
on, such as the `run()` of the client's connection, is started in a fiber; the agent, which has nothing else to do,
calls `run()` from the main script, where it runs the loop until its input ends.

<!-- sample: docs/examples/fibers.php -->
```php
<?php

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

## The scripts of the other pages

The other pages show short scripts, each complete but for the line that loads an autoloader. One is run from the
root of a checkout of this repository, after `composer install`, with the autoloader loaded first:

```bash
php -r 'require "vendor/autoload.php"; require "docs/examples/fibers.php";'
```

## A complete example

[examples/symfony-ai](../examples/symfony-ai/README.md) is a project of its own to run: an agent that answers with a
model of any OpenAI-compatible API through Symfony AI, streaming and cancelling, and a terminal chat that drives it, or
any other ACP agent. It is checked by hand, not by the tests of this repository.

## A longer tour

The two programs above leave out what an agent and a client do beyond one turn. Four files show it: the classes
`TourAgent.php` and `TourClient.php`, and the programs `tour-agent.php` and `tour-client.php`, all under
`docs/examples/`. Each is shown whole on its page, the agent on [Agent](agent.md) and the client with the
program that runs it on [Client](client.md). Paste the four next to the two above and run:

```bash
php tour-client.php
```

Its transcript is on the [client](client.md#the-program-that-runs-the-tour) page. It shows a tool call the
client allows, a form the user is asked for, a turn cancelled by the client, a call the client gives up, and an
error of the agent's own. One rule of the transcript is worth knowing before you write an agent: a turn the user
cancels ends with `StopReason::Cancelled`, which the agent answers itself from `prompt()`; the `session/cancel`
notification reaches the agent's `cancel()`, which has to make the prompt return.
