<?php

// The standard output carries the protocol alone: PHP reports to the standard error, from the first line on.
ini_set('display_errors', 'stderr');

require __DIR__.'/vendor/autoload.php';
require __DIR__.'/TourAgent.php';

use Ineersa\AcpSdk\Agent\AgentConnection;
use Ineersa\AcpSdk\Transport\StreamTransport;

// Binds the agent to the standard input and output of this process.
$connection = new AgentConnection(
    static fn (AgentConnection $connection): TourAgent => new TourAgent($connection),
    StreamTransport::stdio(),
);

// Reads what the client sends for as long as the input lasts. Why it ended, when it failed, goes to the standard error,
// and the exit code says so: a line longer than the transport takes ends it so, for one.
try {
    $connection->run();
} catch (Throwable $e) {
    fwrite(STDERR, 'The connection ended: '.$e->getMessage().PHP_EOL);
    exit(1);
}
