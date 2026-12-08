<?php

use Amp\ByteStream\Pipe;
use Ineersa\AcpSdk\JsonRpc\Connection;
use Ineersa\AcpSdk\JsonRpc\JsonRpcException;
use Ineersa\AcpSdk\Schema\Error;
use Ineersa\AcpSdk\Schema\ErrorCode;
use Ineersa\AcpSdk\Transport\StreamTransport;
use Psr\Log\AbstractLogger;
use Revolt\EventLoop;
use function Amp\async;

// Two connections over in-memory pipes, the two ends of what would be one pair of standard streams.
$toServer = new Pipe(1 << 20);
$fromServer = new Pipe(1 << 20);

// What a connection cannot answer in detail goes to its logger. Without one, nothing is logged.
$logger = new class() extends AbstractLogger {
    /**
     * @param array<string, mixed> $context
     */
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        // The placeholders of the message are filled from the context, as every PSR-3 logger does.
        $text = [];
        foreach ($context as $name => $value) {
            $text['{'.$name.'}'] = \is_string($value) ? $value : get_debug_type($value);
        }
        echo 'logged at ', $level, ': ', strtr((string) $message, $text), PHP_EOL;
    }
};

$server = new Connection(new StreamTransport($toServer->getSource(), $fromServer->getSink()), $logger);
$client = new Connection(new StreamTransport($fromServer->getSource(), $toServer->getSink()));

// A handler answers a request by returning. To refuse, it throws a JsonRpcException carrying the error to send.
$server->register('thing/find', static function (array $params): array {
    throw new JsonRpcException(new Error(ErrorCode::ResourceNotFound, 'There is no such thing.', ['lookedFor' => 'thing']));
});

// Anything else a handler throws is a bug in the handler: the peer gets a bare internal error, the log gets the cause.
$server->register('thing/broken', static function (array $params): array {
    throw new RuntimeException('A detail the peer must not see: the password was hunter2');
});

async($server->run(...));
async($client->run(...));

// Each of the three calls fails with a JsonRpcException carrying the error the server answered with.
foreach (['thing/find', 'thing/broken', 'thing/unknown'] as $method) {
    try {
        $client->sendRequest($method)->await();
    } catch (JsonRpcException $exception) {
        echo $method, ': ', $exception->getCode(), ' ', $exception->error->message, ' ', json_encode($exception->error->data), PHP_EOL;
    }
}

$client->close();
EventLoop::run();
