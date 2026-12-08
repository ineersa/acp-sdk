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
use Ineersa\AcpSdk\Schema\CreateElicitationRequest\Form;
use Ineersa\AcpSdk\Schema\CreateElicitationResponse;
use Ineersa\AcpSdk\Schema\ElicitationPropertySchema\StringType;
use Ineersa\AcpSdk\Schema\ElicitationSchema;
use Ineersa\AcpSdk\Schema\ElicitationSchemaType;
use Ineersa\AcpSdk\Schema\InitializeRequest;
use Ineersa\AcpSdk\Schema\InitializeResponse;
use Ineersa\AcpSdk\Schema\NewSessionRequest;
use Ineersa\AcpSdk\Schema\NewSessionResponse;
use Ineersa\AcpSdk\Schema\PromptRequest;
use Ineersa\AcpSdk\Schema\PromptResponse;
use Ineersa\AcpSdk\Schema\StopReason;

/**
 * An agent whose prompt asks the user for a form through its connection.
 */
final class ElicitingAgent extends Agent
{
    public ?CreateElicitationResponse $answer = null;

    /** what made the call fail, when a client refuses the elicitation */
    public ?\Throwable $failure = null;

    public function __construct(
        public readonly AgentConnection $connection,
        public readonly bool $scoped = true,
    ) {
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
        try {
            $this->answer = $this->connection->createElicitation(new Form(
                message: 'Where should the notes go?',
                requestedSchema: new ElicitationSchema(type: ElicitationSchemaType::Object, properties: ['path' => new StringType(title: 'Path')], required: ['path']),
                sessionId: $this->scoped ? $request->sessionId : null,
            ))->await();
        } catch (\Throwable $failure) {
            $this->failure = $failure;
        }

        return new PromptResponse(StopReason::EndTurn);
    }

    public function cancel(CancelNotification $notification): void
    {
    }
}
