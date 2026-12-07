<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\JsonRpc;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\DeferredCancellation;
use Amp\DeferredFuture;
use Amp\Future;
use Ineersa\AcpSdk\Schema\CancelRequestNotification;
use Ineersa\AcpSdk\Schema\Error;
use Ineersa\AcpSdk\Schema\ErrorCode;
use Ineersa\AcpSdk\Transport\Transport;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use function Amp\async;

/**
 * One end of a JSON-RPC 2.0 connection over a transport; the agent side and the client side use the same class.
 *
 * What cannot be answered in detail goes to the logger: an invalid incoming message is logged and answered with a
 * bare error. A handler that throws a JsonRpcException is answered with its error; one that throws anything else
 * is answered with a bare internal error and logged, unless its request was cancelled, when it is answered as
 * cancelled and not logged.
 */
final class Connection
{
    /**
     * Notification asking the peer to stop working on a request; its params carry the request id as `requestId`.
     */
    public const CANCEL_REQUEST = CancelRequestNotification::METHOD;

    /** @var array<string, callable(array<string, mixed>, Cancellation): array<string, mixed>> */
    private array $handlers = [];

    /** @var array<string, array{future: DeferredFuture<mixed>, subscription: ?array{Cancellation, string}}> */
    private array $pending = [];

    /**
     * The fibers started for the peer, by ticket: the cancellation of a handler, null for a direct answer, and
     * the future that completes once it has answered.
     *
     * @var array<int, array{?DeferredCancellation, Future<mixed>}>
     */
    private array $running = [];

    private readonly OutboundQueue $outgoing;

    /** @var array<string, int> the ticket of the handler answering each incoming request that can be cancelled */
    private array $incoming = [];

    private int $nextId = 1;
    private int $nextTicket = 1;
    private bool $closed = false;
    private bool $draining = false;
    private ?ConnectionClosedException $closedException = null;

    /**
     * @param LoggerInterface $logger receives the exceptions thrown by the handlers and the invalid incoming messages
     */
    public function __construct(
        private readonly Transport $transport,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
        // The queue is given this connection weakly: given it itself, it would keep alive a connection dropped
        // without close(), and with it its transport. Whoever waits for a line to be written holds the connection; a
        // pending request is failed once the connection is destroyed, see __destruct().
        $connection = \WeakReference::create($this);
        $this->outgoing = new OutboundQueue(static function (string $line) use ($connection): void {
            $connection->get()?->send($line);
        });
    }

    /**
     * Registers the handler of a request or notification method.
     *
     * The handler receives the params and a cancellation that is requested when the peer cancels the request
     * or the connection closes. Its return value is the result of a request; for a notification it is ignored.
     * Every call runs in its own fiber, so a slow handler does not delay the other messages.
     *
     * @param callable(array<string, mixed>, Cancellation): array<string, mixed> $handler
     */
    public function register(string $method, callable $handler): void
    {
        $this->handlers[$method] = $handler;
    }

    /**
     * Sends a request.
     *
     * @param array<string, mixed> $params
     *
     * @return Future<mixed> resolves with the decoded result; fails with JsonRpcException when the peer answers
     *                       with an error, with CancelledException when the cancellation is requested and with
     *                       ConnectionClosedException when the connection closes first or the request cannot be
     *                       written. Call ignore() on it when it is not awaited.
     *
     * @throws ConnectionClosedException when the connection is closed or its input has ended
     * @throws \InvalidArgumentException when the params cannot be encoded
     */
    public function sendRequest(string $method, array $params = [], ?Cancellation $cancellation = null): Future
    {
        if (null !== $cancellation && $cancellation->isRequested()) {
            return Future::error(new CancelledException());
        }

        if ($this->closed || $this->draining) {
            throw $this->closedException();
        }

        $id = $this->nextId++;
        $key = self::key($id);
        $deferred = new DeferredFuture();
        $subscription = null;
        if (null !== $cancellation) {
            $subscription = [$cancellation, $cancellation->subscribe(function (CancelledException $exception) use ($id, $key, $deferred): void {
                if (!isset($this->pending[$key])) {
                    return; // The answer arrived first.
                }

                $this->forget($key);
                $deferred->error($exception);

                try {
                    // Queued without being waited for: the fiber that cancels is not held by the output.
                    $this->queue(self::encode(new Notification(self::CANCEL_REQUEST, ['requestId' => $id])));
                } catch (ConnectionClosedException|\InvalidArgumentException) {
                    // The peer is gone, or the id cannot be written: there is nothing left to cancel.
                }
            })];
        }

        $this->pending[$key] = ['future' => $deferred, 'subscription' => $subscription];
        try {
            // Nothing waits for the write of a request: what its caller waits for is the answer.
            $this->queue(self::encode(new Request($id, $method, $params)), $key);
        } catch (\Throwable $exception) {
            $this->forget($key);
            // close() may have failed the request already; its future is never handed out.
            $deferred->getFuture()->ignore();

            throw $exception;
        }

        // The request is written in its turn: the future is returned at once, so that a caller can give up waiting
        // while the output is still not taken.
        return $deferred->getFuture();
    }

    /**
     * Sends a notification; the peer never answers it.
     *
     * @param array<string, mixed> $params
     *
     * @throws ConnectionClosedException when the connection is closed
     */
    public function sendNotification(string $method, array $params = []): void
    {
        $this->enqueue(new Notification($method, $params))->await();
    }

    /**
     * Reads messages until the stream ends or the connection is closed, then closes the connection.
     *
     * On the end of the stream no request can be sent anymore and the handlers still running are cancelled as on
     * close(), but their answers are sent before the transport is closed. Call it from a fiber while the event
     * loop runs; it returns once the connection is closed and the handlers started for the peer have finished.
     */
    public function run(): void
    {
        try {
            while (null !== ($line = $this->transport->receive())) {
                if ($this->closed) {
                    // Closed while the message was being read: it is not dispatched.
                    break;
                }

                $this->handle($line);
            }

            $this->draining = true;
            $this->stop();
            foreach ($this->running as $running) {
                $running[1]->await();
            }
            // What is still to be written goes out before the transport is closed.
            $this->outgoing->written();
        } finally {
            $this->close();
        }
    }

    /**
     * Closes the transport, fails every pending outgoing request with one connection-closed exception and
     * requests the cancellation of the handlers still running.
     */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        $this->stop();
        $this->transport->close();
    }

    public function __destruct()
    {
        // Dropped without close(), the connection fails its pending requests as close() does: whoever holds nothing
        // but the future of a request is told, instead of waiting for an answer that cannot come.
        $this->stop();
    }

    /**
     * Fails every pending outgoing request and requests the cancellation of the handlers still running.
     */
    private function stop(): void
    {
        $exception = $this->closedException();

        foreach ($this->pending as $key => $pending) {
            unset($this->pending[$key]);
            if (null !== $pending['subscription']) {
                $pending['subscription'][0]->unsubscribe($pending['subscription'][1]);
            }
            $pending['future']->error($exception);
        }

        foreach ($this->running as $running) {
            $running[0]?->cancel($exception);
        }

        // A request that was not written yet is not written: it was failed above. Once closed, nothing else is
        // written either: what waits for those writes is released.
        if ($this->closed) {
            $this->outgoing->close($exception);
        } else {
            $this->outgoing->dropRequests($exception);
        }
    }

    /**
     * @param string|int|null $id the id to answer, null when the request cannot be identified
     */
    private static function invalidRequest(string|int|null $id): ErrorResponse
    {
        return new ErrorResponse($id, new Error(ErrorCode::InvalidRequest, 'Invalid request'));
    }

    /**
     * Reports to the logger; a logger that fails must not keep the connection from answering.
     *
     * @param array<string, mixed> $context
     */
    private function log(string $level, string $message, array $context): void
    {
        try {
            $this->logger->log($level, $message, $context);
        } catch (\Throwable) {
            // There is nothing left to report a failing logger to.
        }
    }

    /**
     * What may be logged about a message that cannot be read: its method and id when they have the type the wire
     * gives them, and its length. The message itself is payload, which is not for the logs.
     *
     * @param array<string, mixed> $data
     *
     * @return array{method?: string, id?: string|int, bytes: int}
     */
    private static function envelope(string $line, array $data): array
    {
        $context = [];
        $method = $data['method'] ?? null;
        $id = $data['id'] ?? null;
        if (\is_string($method)) {
            $context['method'] = self::excerpt($method);
        }
        if (\is_int($id) || \is_string($id)) {
            $context['id'] = \is_int($id) ? $id : self::excerpt($id);
        }
        $context['bytes'] = \strlen($line);

        return $context;
    }

    /**
     * The start of a long value, cut between characters, with control characters made visible: a value that comes
     * from the peer must not forge lines in the logs.
     */
    private static function excerpt(string $value): string
    {
        $value = addcslashes($value, "\0..\37\177");

        if (\strlen($value) <= 200) {
            return $value;
        }

        return (string) preg_replace('/[\x80-\xFF]+\z/', '', substr($value, 0, 200)).'...';
    }

    private function handle(string $line): void
    {
        try {
            /** @var array<string, mixed> $data */
            $data = json_decode($line, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            $this->log('warning', 'Invalid message: {reason}', ['reason' => $exception->getMessage(), 'bytes' => \strlen($line)]);
            $this->respond(new ErrorResponse(null, new Error(ErrorCode::ParseError, 'Parse error')));

            return;
        }

        if (!\is_array($data)) {
            $this->log('warning', 'Invalid message: {reason}', ['reason' => 'The message is not an object.', 'bytes' => \strlen($line)]);
            $this->respond(self::invalidRequest(null));

            return;
        }

        try {
            $message = Message::fromArray($data);
        } catch (\InvalidArgumentException $exception) {
            $id = $data['id'] ?? null;
            $context = ['reason' => $exception->getMessage()] + self::envelope($line, $data);

            if (\array_key_exists('result', $data) || \array_key_exists('error', $data)) {
                // An unreadable response is never answered, which would be a response to a response: the request
                // it seems to answer fails instead of waiting forever.
                $this->log('warning', 'Invalid response: {reason}', $context);
                if (\is_int($id) || \is_string($id)) {
                    $this->settle($id, null, new Error(ErrorCode::InvalidRequest, 'Invalid response'));
                }

                return;
            }

            $this->log('warning', 'Invalid request: {reason}', $context);
            $this->respond(self::invalidRequest(\is_int($id) || \is_string($id) ? $id : null));

            return;
        }

        $this->dispatch($message);
    }

    private function dispatch(Request|Notification|Response|ErrorResponse $message): void
    {
        if ($message instanceof Request || $message instanceof Notification) {
            $this->handleMethod($message);
        } elseif (null !== $message->id) {
            $this->settle($message->id, $message instanceof Response ? $message->result : null, $message instanceof ErrorResponse ? $message->error : null);
        }
    }

    /**
     * Completes the outgoing request with this id; a response to an unknown id is ignored.
     */
    private function settle(string|int $id, mixed $result, ?Error $error = null): void
    {
        $key = self::key($id);
        $pending = $this->pending[$key] ?? null;
        if (null === $pending) {
            return;
        }

        $this->forget($key);
        if (null !== $error) {
            $pending['future']->error(new JsonRpcException($error));
        } else {
            $pending['future']->complete($result);
        }
    }

    /**
     * Forgets an outgoing request and stops following the cancellation of its caller.
     */
    private function forget(string $key): void
    {
        $pending = $this->pending[$key] ?? null;
        if (null === $pending) {
            return;
        }

        unset($this->pending[$key]);
        if (null !== $pending['subscription']) {
            $pending['subscription'][0]->unsubscribe($pending['subscription'][1]);
        }
    }

    private function handleMethod(Request|Notification $message): void
    {
        $request = $message instanceof Request ? $message : null;
        $params = $message->params ?? [];

        if (null === $request && self::CANCEL_REQUEST === $message->method) {
            $requestId = $params['requestId'] ?? null;
            if (\is_int($requestId) || \is_string($requestId)) {
                $ticket = $this->incoming[self::key($requestId)] ?? null;
                if (null !== $ticket) {
                    $this->running[$ticket][0]?->cancel();
                }
            }

            return;
        }

        $handler = $this->handlers[$message->method] ?? null;
        if (null === $handler) {
            if (null !== $request) {
                $this->respond(new ErrorResponse($request->id, new Error(ErrorCode::MethodNotFound, 'Method not found')));
            }

            return;
        }

        $canceller = new DeferredCancellation();
        $idKey = null !== $request && null !== $request->id ? self::key($request->id) : null;
        $this->start($this->nextTicket++, $idKey, $canceller, async($this->serve(...), $handler, $message->method, $params, $canceller, $request));
    }

    /**
     * Runs the handler of a request or notification and answers the request.
     *
     * @param callable(array<string, mixed>, Cancellation): array<string, mixed> $handler
     * @param string                                                             $method  the method the handler answers
     * @param array<string, mixed>                                               $params
     */
    private function serve(callable $handler, string $method, array $params, DeferredCancellation $canceller, ?Request $request): void
    {
        try {
            $result = $handler($params, $canceller->getCancellation());
            $response = null === $request ? null : new Response($request->id, $result);
        } catch (JsonRpcException $exception) {
            if (null === $request) {
                // A notification is never answered, so the error would vanish.
                $this->log('warning', 'A notification handler failed: {reason}', ['method' => $method, 'code' => $exception->error->code, 'reason' => $exception->error->message]);
            }
            $response = null === $request ? null : new ErrorResponse($request->id, $exception->error);
        } catch (\Throwable $exception) {
            // A handler that throws anything but a JsonRpcException once its request was cancelled is answered as
            // cancelled, whatever it throws: such an exception is answered with its error, cancelled or not.
            // The cancellation is asked for here and not kept from a subscription: one requested before the handler
            // started reports itself to a subscription only once the handler is over.
            $cancelled = $canceller->getCancellation()->isRequested() || $exception instanceof CancelledException;
            if (!$cancelled) {
                $this->log('error', 'A handler failed: {reason}', ['method' => $method, 'reason' => $exception->getMessage(), 'exception' => $exception]);
            }
            $response = null === $request ? null : new ErrorResponse($request->id, new Error(
                $cancelled ? ErrorCode::RequestCancelled : ErrorCode::InternalError,
                $cancelled ? 'Request cancelled' : 'Internal error',
            ));
        }

        if (null !== $response) {
            $this->answer($response);
        }
    }

    /**
     * Tracks a fiber started for the peer until it has answered.
     *
     * @param Future<mixed> $future completes once the fiber has answered
     */
    private function start(int $ticket, ?string $idKey, ?DeferredCancellation $canceller, Future $future): void
    {
        $this->running[$ticket] = [$canceller, $future];
        if (null !== $idKey) {
            $this->incoming[$idKey] = $ticket;
        }

        $future->ignore()->finally(function () use ($ticket, $idKey): void {
            unset($this->running[$ticket]);
            if (null !== $idKey && ($this->incoming[$idKey] ?? null) === $ticket) {
                unset($this->incoming[$idKey]);
            }
        });
    }

    /**
     * Answers outside the read loop, so that a write waiting for the peer to read does not stop the reading.
     */
    private function respond(Response|ErrorResponse $response): void
    {
        $this->start($this->nextTicket++, null, null, async($this->answer(...), $response));
    }

    /**
     * Sends a response; a response that cannot be encoded is answered with an internal error instead.
     */
    private function answer(Response|ErrorResponse $response): void
    {
        try {
            $this->enqueue($response)->await();
        } catch (ConnectionClosedException) {
            // Nothing can be answered anymore.
        } catch (\InvalidArgumentException $exception) {
            // Whatever cannot be encoded is replaced by an internal error, which always can.
            $this->log('error', 'A response could not be encoded: {reason}', ['id' => $response->id, 'reason' => $exception->getMessage()]);
            $this->answer(new ErrorResponse($response->id, new Error(ErrorCode::InternalError, 'Internal error')));
        }
    }

    /**
     * Queues a notification or a response, written in its turn.
     *
     * @return Future<null> completes once the message is written and fails once the transport refused anything,
     *                      which closes the connection
     *
     * @throws ConnectionClosedException when the connection is closed
     * @throws \InvalidArgumentException when the message cannot be encoded
     */
    private function enqueue(Notification|Response|ErrorResponse $message): Future
    {
        if ($this->closed) {
            throw $this->closedException();
        }

        $written = new DeferredFuture();
        $this->outgoing->add(self::encode($message), written: $written);

        return $written->getFuture();
    }

    /**
     * Queues a line, to be written in its turn.
     *
     * @param ?string $key the outgoing request a request line asks for, null for any other line
     *
     * @throws ConnectionClosedException when the connection is closed
     */
    private function queue(string $line, ?string $key = null): void
    {
        if ($this->closed) {
            throw $this->closedException();
        }

        $this->outgoing->add($line, $key);
    }

    /**
     * @throws \InvalidArgumentException when the message cannot be encoded
     */
    private static function encode(Request|Notification|Response|ErrorResponse $message): string
    {
        try {
            return json_encode($message, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $exception) {
            throw new \InvalidArgumentException('The message cannot be encoded: '.$exception->getMessage(), 0, $exception);
        }
    }

    /**
     * @throws ConnectionClosedException when the transport refuses the line, which closes the connection
     */
    private function send(string $line): void
    {
        if ($this->closed) {
            throw $this->closedException();
        }

        try {
            $this->transport->send($line);
        } catch (\Throwable $exception) {
            $closedException = $this->closedException ??= new ConnectionClosedException('The connection is closed.', 0, $exception);
            $this->close();
            throw $closedException;
        }
    }

    private function closedException(): ConnectionClosedException
    {
        return $this->closedException ??= new ConnectionClosedException('The connection is closed.');
    }

    private static function key(int|string $id): string
    {
        return \is_int($id) ? "i{$id}" : "s{$id}";
    }
}
