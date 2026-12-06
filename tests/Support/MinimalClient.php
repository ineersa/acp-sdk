<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Support;

use Amp\Cancellation;
use Ineersa\AcpSdk\Client\Client;
use Ineersa\AcpSdk\Client\ClientConnection;
use Ineersa\AcpSdk\Schema\RequestPermissionOutcome\Selected;
use Ineersa\AcpSdk\Schema\RequestPermissionRequest;
use Ineersa\AcpSdk\Schema\RequestPermissionResponse;
use Ineersa\AcpSdk\Schema\SessionNotification;

/**
 * A client with only the baseline methods: it keeps the session updates, allows every permission request, and every
 * optional method keeps the default behaviour of the base class.
 */
final class MinimalClient extends Client
{
    /** @var list<SessionNotification> the session updates received, in order */
    public array $updates = [];

    /** @var list<RequestPermissionRequest> the permission requests received, in order */
    public array $permissions = [];

    public function __construct(public readonly ClientConnection $connection)
    {
    }

    public function sessionUpdate(SessionNotification $notification): void
    {
        $this->updates[] = $notification;
    }

    public function requestPermission(RequestPermissionRequest $request, Cancellation $cancellation): RequestPermissionResponse
    {
        $this->permissions[] = $request;

        return new RequestPermissionResponse(new Selected($request->options[0]->optionId));
    }
}
