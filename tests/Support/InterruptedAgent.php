<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Support;

use Amp\Cancellation;
use Amp\DeferredFuture;
use Amp\Future;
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

/**
 * An agent whose prompt runs until its cancel() is called, as a turn the user interrupts does.
 */
final class InterruptedAgent extends Agent
{
    /** @var DeferredFuture<bool> completes once the prompt method is running */
    private readonly DeferredFuture $started;

    /** @var DeferredFuture<bool> completes when the turn is asked to end */
    private readonly DeferredFuture $end;

    private bool $cancelRequested = false;

    public function __construct(public readonly AgentConnection $connection)
    {
        $this->started = new DeferredFuture();
        $this->end = new DeferredFuture();
    }

    /**
     * @return Future<bool> completes once the prompt method is running
     */
    public function started(): Future
    {
        return $this->started->getFuture();
    }

    /**
     * Whether the turn was asked to end from the outside, which is how the prompt method learns it.
     */
    public function cancelRequested(): bool
    {
        return $this->cancelRequested;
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
        $this->started->complete(true);
        $this->end->getFuture()->await();

        return new PromptResponse($this->cancelRequested ? StopReason::Cancelled : StopReason::EndTurn);
    }

    public function cancel(CancelNotification $notification): void
    {
        $this->cancelRequested = true;
        $this->end->complete(true);
    }
}
