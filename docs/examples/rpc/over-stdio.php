<?php

require __DIR__.'/vendor/autoload.php';

use Ineersa\AcpSdk\JsonRpc\Connection;
use Ineersa\AcpSdk\Transport\StreamTransport;
use Revolt\EventLoop;
use function Amp\async;

// One end of a JSON-RPC 2.0 connection over the standard input and output of this process, one message per line.
$connection = new Connection(StreamTransport::stdio());

// A handler is given the params of the request and answers by returning the result. A notification is never answered.
// An empty array would go out as a list, `[]`: the capabilities are an object on the wire, so an empty one is given
// as an object.
$connection->register('initialize', static fn (array $params): array => [
    'protocolVersion' => 1,
    'agentCapabilities' => (object) [],
]);

// run() reads what the peer writes, in a fiber of its own, until its input ends. The loop ends with it.
async($connection->run(...));
EventLoop::run();
