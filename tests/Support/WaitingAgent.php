<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Support;

use Amp\Cancellation;
use Amp\CancelledException;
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

use function Amp\delay;

/**
 * An agent whose prompt waits for its cancellation, as a long turn does.
 */
final class WaitingAgent extends Agent
{
    public bool $cancelled = false;
    /** @var DeferredFuture<bool> */
    private readonly DeferredFuture $started;
    /** @var DeferredFuture<null> completes once the prompt method has returned */
    private readonly DeferredFuture $finished;
    private ?Cancellation $cancellation = null;

    public function __construct(public readonly AgentConnection $connection)
    {
        $this->started = new DeferredFuture();
        $this->finished = new DeferredFuture();
    }

    /**
     * @return Future<null> completes once the prompt method has returned, however it ended
     */
    public function finished(): Future
    {
        return $this->finished->getFuture();
    }

    /**
     * @return Future<bool> completes once the prompt method is running
     */
    public function started(): Future
    {
        return $this->started->getFuture();
    }

    /**
     * Whether the cancellation of the running prompt has been requested.
     */
    public function promptIsCancelled(): bool
    {
        return $this->cancellation?->isRequested() ?? false;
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
        $this->cancellation = $cancellation;
        $this->started->complete(true);

        try {
            delay(60, cancellation: $cancellation);
        } catch (CancelledException) {
            $this->cancelled = true;

            return new PromptResponse(stopReason: StopReason::Cancelled);
        } finally {
            $this->finished->complete(null);
        }

        return new PromptResponse(stopReason: StopReason::EndTurn);
    }

    public function cancel(CancelNotification $notification): void
    {
    }
}
