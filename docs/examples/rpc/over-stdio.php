<?php

// The standard output carries the protocol alone: PHP reports to the standard error, from the first line on.
ini_set('display_errors', 'stderr');

require __DIR__.'/vendor/autoload.php';

use Ineersa\AcpSdk\JsonRpc\Connection;
use Ineersa\AcpSdk\Transport\StreamTransport;

// One end of a JSON-RPC 2.0 connection over the standard input and output of this process, one message per line.
$connection = new Connection(StreamTransport::stdio());

// A handler is given the params of the request and answers by returning the result. A notification is never answered.
// An empty array would go out as a list, `[]`: the capabilities are an object on the wire, so an empty one is given
// as an object.
$connection->register('initialize', static fn (array $params): array => [
    'protocolVersion' => 1,
    'agentCapabilities' => (object) [],
]);

// Reads what the peer sends for as long as the input lasts. Why it ended, when it failed, goes to the standard error,
// and the exit code says so: a line longer than the transport takes ends it so, for one.
try {
    $connection->run();
} catch (Throwable $e) {
    fwrite(STDERR, 'The connection ended: '.$e->getMessage().PHP_EOL);
    exit(1);
}
