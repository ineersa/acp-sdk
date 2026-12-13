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
