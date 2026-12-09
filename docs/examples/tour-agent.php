<?php

require __DIR__.'/vendor/autoload.php';
require __DIR__.'/TourAgent.php';

use Ineersa\AcpSdk\Agent\AgentConnection;
use Ineersa\AcpSdk\Transport\StreamTransport;
use Revolt\EventLoop;
use function Amp\async;

// Binds the agent to the standard input and output of this process.
$connection = new AgentConnection(
    static fn (AgentConnection $connection): TourAgent => new TourAgent($connection),
    StreamTransport::stdio(),
);

// Reads what the client sends, in its own fiber, for as long as the input lasts.
async($connection->run(...));
EventLoop::run();
