<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Support;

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
use Ineersa\AcpSdk\Schema\PermissionOption;
use Ineersa\AcpSdk\Schema\PermissionOptionKind;
use Ineersa\AcpSdk\Schema\PromptRequest;
use Ineersa\AcpSdk\Schema\PromptResponse;
use Ineersa\AcpSdk\Schema\RequestPermissionOutcome\Cancelled;
use Ineersa\AcpSdk\Schema\RequestPermissionOutcome\Selected;
use Ineersa\AcpSdk\Schema\RequestPermissionRequest;
use Ineersa\AcpSdk\Schema\SessionNotification;
use Ineersa\AcpSdk\Schema\SessionUpdate\AgentMessageChunk;
use Ineersa\AcpSdk\Schema\StopReason;
use Ineersa\AcpSdk\Schema\ToolCallUpdate;

/**
 * An agent whose prompt reports progress and asks the client for a decision through its connection.
 */
final class AskingAgent extends Agent
{
    public string $chosen = '';

    public function __construct(public readonly AgentConnection $connection)
    {
    }

    public function initialize(InitializeRequest $request): InitializeResponse
    {
        return new InitializeResponse(ProtocolVersion::negotiate($request->protocolVersion), new AgentCapabilities());
    }

    public function newSession(NewSessionRequest $request, Cancellation $cancellation): NewSessionResponse
    {
        return new NewSessionResponse(sessionId: 's1');
    }

    public function prompt(PromptRequest $request, Cancellation $cancellation): PromptResponse
    {
        $this->connection->sessionUpdate(new SessionNotification($request->sessionId, new AgentMessageChunk(new Text('Shall I list the files?'))));

        $permission = $this->connection->requestPermission(new RequestPermissionRequest(
            $request->sessionId,
            new ToolCallUpdate(toolCallId: 't1', title: 'ls'),
            [
                new PermissionOption('allow', 'Allow', PermissionOptionKind::AllowOnce),
                new PermissionOption('deny', 'Deny', PermissionOptionKind::RejectOnce),
            ],
        ))->await();

        // A permission the client cancelled is a turn cancelled: nothing was run.
        $cancelled = $permission->outcome instanceof Cancelled;
        $this->chosen = match (true) {
            $permission->outcome instanceof Selected => $permission->outcome->optionId,
            $cancelled => 'cancelled',
            default => 'none',
        };

        return new PromptResponse($cancelled ? StopReason::Cancelled : StopReason::EndTurn);
    }

    public function cancel(CancelNotification $notification): void
    {
    }
}
