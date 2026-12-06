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
use Ineersa\AcpSdk\Client\Client;
use Ineersa\AcpSdk\Client\ClientConnection;
use Ineersa\AcpSdk\Schema\RequestPermissionOutcome\Cancelled;
use Ineersa\AcpSdk\Schema\RequestPermissionRequest;
use Ineersa\AcpSdk\Schema\RequestPermissionResponse;
use Ineersa\AcpSdk\Schema\SessionNotification;

use function Amp\delay;

/**
 * A client whose permission request waits for the user, as one the agent cancels or the connection ends does.
 */
final class WaitingClient extends Client
{
    /** @var DeferredFuture<bool> completes once the permission request is waiting */
    private readonly DeferredFuture $waiting;

    public bool $cancelled = false;

    public function __construct(public readonly ClientConnection $connection)
    {
        $this->waiting = new DeferredFuture();
    }

    /**
     * @return Future<bool> completes once the permission request is waiting
     */
    public function waiting(): Future
    {
        return $this->waiting->getFuture();
    }

    public function sessionUpdate(SessionNotification $notification): void
    {
    }

    public function requestPermission(RequestPermissionRequest $request, Cancellation $cancellation): RequestPermissionResponse
    {
        $this->waiting->complete(true);

        try {
            delay(60, cancellation: $cancellation);
        } catch (CancelledException) {
            $this->cancelled = true;
        }

        return new RequestPermissionResponse(new Cancelled());
    }
}
