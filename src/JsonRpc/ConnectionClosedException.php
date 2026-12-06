<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\JsonRpc;

/**
 * The connection is closed: thrown by the send methods and into every request that was still awaiting its answer.
 */
final class ConnectionClosedException extends \RuntimeException
{
}
