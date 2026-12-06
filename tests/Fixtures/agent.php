<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

/*
 * An agent to start as a process: it negotiates the protocol version, creates one session, and answers a prompt
 * after reporting one update. The extension method `fixture/info` tells where and how the process runs.
 */

use Amp\Cancellation;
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

final class FixtureAgent extends Agent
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
        return new NewSessionResponse(sessionId: 'fixture');
    }

    public function prompt(PromptRequest $request, Cancellation $cancellation): PromptResponse
    {
        $this->connection->sessionUpdate(new SessionNotification($request->sessionId, new AgentMessageChunk(new Text('Listing the files.'))));

        return new PromptResponse(StopReason::EndTurn);
    }

    public function cancel(CancelNotification $notification): void
    {
    }
}

fwrite(\STDERR, "The fixture agent is starting.\nThe fixture agent is listening.\n");

$connection = new AgentConnection(
    static fn (AgentConnection $connection): FixtureAgent => new FixtureAgent($connection),
    StreamTransport::stdio(),
);
$connection->connection()->register('fixture/info', static fn (array $params): array => [
    'cwd' => getcwd(),
    'environment' => getenv('ACP_FIXTURE') ?: null,
    'path' => getenv('PATH') ?: null,
    'argument' => $argv[1] ?? null,
]);
$connection->run();
// Without a trailing newline, as a last line often is.
fwrite(\STDERR, 'The fixture agent is done.');
