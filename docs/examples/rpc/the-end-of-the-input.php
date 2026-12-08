<?php

use Amp\ByteStream\Pipe;
use Amp\Cancellation;
use Ineersa\AcpSdk\JsonRpc\Connection;
use Ineersa\AcpSdk\JsonRpc\ConnectionClosedException;
use Ineersa\AcpSdk\Transport\StreamTransport;
use Revolt\EventLoop;
use function Amp\async;
use function Amp\delay;

// Two connections over in-memory pipes, the two ends of what would be one pair of standard streams.
$toAgent = new Pipe(1 << 20);
$fromAgent = new Pipe(1 << 20);
$agent = new Connection(new StreamTransport($toAgent->getSource(), $fromAgent->getSink()));
$client = new Connection(new StreamTransport($fromAgent->getSource(), $toAgent->getSink()));

// A client that never answers, as one whose user walked away.
$client->register('fs/read_text_file', static function (array $params, Cancellation $cancellation): array {
    delay(60, cancellation: $cancellation);

    return ['content' => 'too late'];
});

async($agent->run(...));
async($client->run(...));

// The agent asks the client to read a file, and waits for the answer.
$reading = $agent->sendRequest('fs/read_text_file', ['path' => 'README.md']);

// The client goes away: the input of the agent's connection ends. A call still waiting for its answer fails.
$toAgent->getSink()->end();

try {
    $reading->await();
} catch (ConnectionClosedException $exception) {
    echo 'the call failed with: ', $exception->getMessage(), PHP_EOL;
}

// The loop runs until both run() calls have returned. From then on nothing can be sent.
EventLoop::run();

try {
    $agent->sendRequest('session/prompt');
} catch (ConnectionClosedException $exception) {
    echo 'a new call throws: ', $exception->getMessage(), PHP_EOL;
}
