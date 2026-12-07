<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Ineersa\AcpSdk\JsonRpc\Connection;
use Ineersa\AcpSdk\Transport\StreamTransport;
use Revolt\EventLoop;

require dirname(__DIR__, 2).'/vendor/autoload.php';

// An agent whose answer does not fit what a pipe holds, which closes its connection while that answer waits.
$connection = new Connection(StreamTransport::stdio());
$close = static function () use ($connection): void {
    $connection->close();
};
$closeOnceWriting = static function () use ($close): void {
    EventLoop::defer($close);
};
$connection->register('big', static function () use ($closeOnceWriting): array {
    // The answer is written once this handler returned, and suspends in the output, which takes nothing of it. A
    // callback deferred from here runs after that writing started, and one deferred from it after it suspended.
    EventLoop::defer($closeOnceWriting);

    return ['text' => str_repeat('x', 1 << 20)];
});
$connection->run();
