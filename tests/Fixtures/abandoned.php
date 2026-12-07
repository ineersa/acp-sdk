<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

/*
 * An agent to start as a process, whose turn runs until it is cancelled. A client that goes away while a prompt runs
 * ends the agent's input, which cancels the turn, so the answer it then gives meets an output nobody reads anymore.
 * Once its connection is over, the agent tells in the file ACP_MARKER names what its standard descriptors still are.
 */

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\DeferredFuture;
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

require dirname(__DIR__, 2).'/vendor/autoload.php';

/**
 * What a standard descriptor still leads to: a pipe, which is what the standard streams of a process started with
 * pipes are, or whatever took its number once it was closed, which is told too when the stream itself is gone.
 *
 * @param resource $stream
 */
function descriptorKind($stream): string
{
    if (!is_resource($stream)) {
        return 'closed';
    }

    $stat = fstat($stream);

    return false === $stat ? 'closed' : sprintf('%04o', $stat['mode'] & 0170000);
}

final class AbandonedAgent extends Agent
{
    /** Whether the turn was cancelled, which is how the agent answered the prompt. */
    public bool $cancelled = false;

    /**
     * @param DeferredFuture<null> $never
     */
    public function __construct(
        private readonly AgentConnection $connection,
        private readonly DeferredFuture $never,
    ) {
    }

    public function initialize(InitializeRequest $request): InitializeResponse
    {
        return new InitializeResponse(ProtocolVersion::negotiate($request->protocolVersion), new AgentCapabilities());
    }

    public function newSession(NewSessionRequest $request, Cancellation $cancellation): NewSessionResponse
    {
        return new NewSessionResponse(sessionId: 'fixture');
    }

    public function prompt(PromptRequest $request, Cancellation $cancellation): PromptResponse
    {
        // Tells the client that the turn began, so that it may go away certain of it, then runs until it is
        // cancelled: a prompt cancelled ends with the cancelled stop reason, not with an error.
        $this->connection->sessionUpdate(new SessionNotification($request->sessionId, new AgentMessageChunk(new Text('Working.'))));

        try {
            $this->never->getFuture()->await($cancellation);
        } catch (CancelledException) {
            $this->cancelled = true;
        }

        return new PromptResponse(StopReason::Cancelled);
    }

    public function cancel(CancelNotification $notification): void
    {
        // A client that goes away ends the turn through the input, not through session/cancel.
    }
}

/** @var DeferredFuture<null> $never nothing completes it, so a turn runs until it is cancelled */
$never = new DeferredFuture();
/** @var ArrayObject<string, AbandonedAgent> $created */
$created = new ArrayObject();
$connection = new AgentConnection(
    static function (AgentConnection $connection) use ($created, $never): Agent {
        return $created['agent'] = new AbandonedAgent($connection, $never);
    },
    StreamTransport::stdio(),
);
$connection->run();
$agent = $created['agent'] ?? throw new RuntimeException('The agent was not created.');

// An agent that goes on working once its client is gone needs other descriptors, which take the numbers that are
// free: were the output closed, this one would take its place, and the output would tell about it.
$later = fopen('/dev/null', 'r');
if (false === $later) {
    throw new RuntimeException('A descriptor could not be opened to take a number that was freed.');
}
$descriptors = [
    'cancelled' => $agent->cancelled,
    'input' => descriptorKind(\STDIN),
    'output' => descriptorKind(\STDOUT),
];
fclose($later);

$marker = getenv('ACP_MARKER');
if (is_string($marker)) {
    file_put_contents($marker, json_encode($descriptors, \JSON_THROW_ON_ERROR));
}
