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
use Ineersa\AcpSdk\Schema\RequestPermissionOutcome\Selected;
use Ineersa\AcpSdk\Schema\RequestPermissionRequest;
use Ineersa\AcpSdk\Schema\RequestPermissionResponse;
use Ineersa\AcpSdk\Schema\SessionNotification;

use function Amp\delay;

/**
 * A client whose first permission request waits for the user until its cancellation is requested, and would allow it
 * anyway: what is answered then is required by the protocol, which is not up to the client.
 */
final class HesitatingClient extends Client
{
    /** @var DeferredFuture<null> completes once the user is asked for the first time */
    private readonly DeferredFuture $asked;

    private bool $firstTime = true;

    public bool $cancelled = false;

    /** @var list<RequestPermissionRequest> the permission requests received, in order */
    public array $permissions = [];

    public function __construct(public readonly ClientConnection $connection)
    {
        $this->asked = new DeferredFuture();
    }

    /**
     * Completes once the user is asked for the first time.
     *
     * @return Future<null>
     */
    public function asked(): Future
    {
        return $this->asked->getFuture();
    }

    public function sessionUpdate(SessionNotification $notification): void
    {
    }

    public function requestPermission(RequestPermissionRequest $request, Cancellation $cancellation): RequestPermissionResponse
    {
        $this->permissions[] = $request;

        if ($this->firstTime) {
            $this->firstTime = false;
            $this->asked->complete(null);

            try {
                // The user does not answer: the request waits until its cancellation is requested.
                delay(60, cancellation: $cancellation);
            } catch (CancelledException) {
                $this->cancelled = true;
            }
        }

        // What the user would have answered, given the time.
        return new RequestPermissionResponse(new Selected('allow'));
    }
}
