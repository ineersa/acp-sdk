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
