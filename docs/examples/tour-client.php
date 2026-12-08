<?php

require __DIR__.'/vendor/autoload.php';
require __DIR__.'/TourClient.php';

use Ineersa\AcpSdk\Client\ClientConnection;
use Ineersa\AcpSdk\JsonRpc\JsonRpcException;
use Ineersa\AcpSdk\Schema\ClientCapabilities;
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

    // Every connection starts with initialize.
    $initialized = $connection->initialize(new InitializeRequest(1, new ClientCapabilities()))->await();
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
