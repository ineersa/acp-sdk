<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Support;

use Amp\ByteStream\Pipe;
use Ineersa\AcpSdk\JsonRpc\Connection;
use Ineersa\AcpSdk\Transport\StreamTransport;

/**
 * Two connections joined by in-memory pipes: what one sends, the other receives.
 */
final class ConnectionPair
{
    /**
     * @return array{Connection, Connection}
     */
    public static function create(): array
    {
        $toSecond = new Pipe(1 << 20);
        $toFirst = new Pipe(1 << 20);

        return [
            new Connection(new StreamTransport($toFirst->getSource(), $toSecond->getSink())),
            new Connection(new StreamTransport($toSecond->getSource(), $toFirst->getSink())),
        ];
    }
}
