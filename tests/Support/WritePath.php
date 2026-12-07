<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Support;

use Amp\ByteStream\ReadableResourceStream;
use Amp\ByteStream\WritableResourceStream;
use Amp\DeferredCancellation;
use Amp\Future;
use Ineersa\AcpSdk\JsonRpc\Connection;
use Ineersa\AcpSdk\Transport\StreamTransport;

use function Amp\async;

/**
 * One cell of the write path: a line, in a state, to which something happens, over sockets a peer reads or not.
 *
 * A cell is played inside the event loop and reports what it saw, by the names of the table: EXPECTED says what
 * every cell that can occur comes to, and what is done then; IMPOSSIBLE says why another cannot occur.
 */
final class WritePath
{
    public const WRITTEN = 'written';
    public const BEING_WRITTEN = 'being written';
    public const QUEUED = 'queued behind another write';
    public const STATES = [self::WRITTEN, self::BEING_WRITTEN, self::QUEUED];

    public const REQUEST = 'request';
    public const NOTIFICATION = 'notification';
    public const RESPONSE = 'response';
    public const KINDS = [self::REQUEST, self::NOTIFICATION, self::RESPONSE];

    public const CLOSE = 'close()';
    public const EOF = 'the end of the input';
    public const CANCEL = "the caller's cancellation";
    public const DROP = 'the connection dropped without close()';
    public const REFUSED = 'the peer closing its read end';
    public const NEVER = 'the peer never reading';
    public const EVENTS = [self::CLOSE, self::EOF, self::CANCEL, self::DROP, self::REFUSED, self::NEVER];

    public const FAILED = 'ConnectionClosedException';
    public const CANCELLED = 'CancelledException';
    public const RESOLVED = 'resolved';
    public const PENDING = 'pending';
    public const ANSWERED = 'answered';

    public const RETURNED = 'returned';
    public const WAITING = 'waiting';
    public const NOT_RUNNING = 'not running';

    public const THUS = 'nothing more is done';
    public const THEN_CLOSE = 'close() is called';
    public const THEN_PROBE = 'a request is given afterwards';

    /**
     * What every cell that can occur comes to once the event has happened: what becomes of the caller of the line,
     * of run(), and what is done then, since a line that waits for the peer to read waits until the connection is
     * closed.
     *
     * @var array<string, array<string, array<string, array{string, string, string}>>>
     */
    public const EXPECTED = [
        self::WRITTEN => [
            self::REQUEST => [
                self::CLOSE => [self::FAILED, self::RETURNED, self::THUS],
                self::EOF => [self::FAILED, self::RETURNED, self::THUS],
                self::CANCEL => [self::CANCELLED, self::WAITING, self::THEN_CLOSE],
                self::DROP => [self::FAILED, self::NOT_RUNNING, self::THUS],
                self::REFUSED => [self::PENDING, self::WAITING, self::THEN_PROBE],
                self::NEVER => [self::PENDING, self::WAITING, self::THEN_CLOSE],
            ],
            self::NOTIFICATION => [
                self::CLOSE => [self::RESOLVED, self::RETURNED, self::THUS],
                self::EOF => [self::RESOLVED, self::RETURNED, self::THUS],
                self::DROP => [self::RESOLVED, self::NOT_RUNNING, self::THUS],
                self::REFUSED => [self::RESOLVED, self::WAITING, self::THEN_PROBE],
                self::NEVER => [self::RESOLVED, self::WAITING, self::THEN_CLOSE],
            ],
            self::RESPONSE => [
                self::CLOSE => [self::ANSWERED, self::RETURNED, self::THUS],
                self::EOF => [self::ANSWERED, self::RETURNED, self::THUS],
                self::REFUSED => [self::ANSWERED, self::WAITING, self::THEN_PROBE],
                self::NEVER => [self::ANSWERED, self::WAITING, self::THEN_CLOSE],
            ],
        ],
        self::BEING_WRITTEN => self::NOT_WRITTEN_YET,
        self::QUEUED => self::NOT_WRITTEN_YET,
    ];

    /**
     * A line being written, or waiting behind one that is, when the peer does not read: the two come to the same.
     * A request that failed is not waited for, and what else was given is.
     *
     * @var array<string, array<string, array{string, string, string}>>
     */
    private const NOT_WRITTEN_YET = [
        self::REQUEST => [
            self::CLOSE => [self::FAILED, self::RETURNED, self::THUS],
            self::EOF => [self::FAILED, self::RETURNED, self::THUS],
            self::CANCEL => [self::CANCELLED, self::WAITING, self::THEN_CLOSE],
            self::DROP => [self::FAILED, self::NOT_RUNNING, self::THUS],
            self::REFUSED => [self::FAILED, self::RETURNED, self::THUS],
            self::NEVER => [self::PENDING, self::WAITING, self::THEN_CLOSE],
        ],
        self::NOTIFICATION => [
            self::CLOSE => [self::FAILED, self::RETURNED, self::THUS],
            self::EOF => [self::PENDING, self::WAITING, self::THEN_CLOSE],
            self::REFUSED => [self::FAILED, self::RETURNED, self::THUS],
            self::NEVER => [self::PENDING, self::WAITING, self::THEN_CLOSE],
        ],
        self::RESPONSE => [
            self::CLOSE => [self::ANSWERED, self::RETURNED, self::THUS],
            self::EOF => [self::PENDING, self::WAITING, self::THEN_CLOSE],
            self::REFUSED => [self::ANSWERED, self::RETURNED, self::THUS],
            self::NEVER => [self::PENDING, self::WAITING, self::THEN_CLOSE],
        ],
    ];

    /**
     * A line this long never fits in a socket nobody reads, the writer staying in it, and stays under the maximum
     * length of a line the stream transport reads, since the peer asks for a response of this size.
     */
    private const BIG = 2 << 20;

    private const SMALL = 1024;

    /** Enough turns of the loop for whatever an event started to have run: each one polls the sockets once. */
    private const TURNS = 4;

    public function __construct(
        private readonly string $state,
        private readonly string $kind,
        private readonly string $event,
        private readonly bool $peerReads = false,
    ) {
    }

    public static function name(string $state, string $kind, string $event): string
    {
        return "a $state line, a $kind, $event";
    }

    /**
     * What the line is to the transport when the cell begins: taken, or being written, or not given to it yet.
     */
    public static function lineIs(string $state): ?string
    {
        return match ($state) {
            self::WRITTEN => 'written',
            self::BEING_WRITTEN => 'under way',
            default => null,
        };
    }

    /**
     * @return array{string, string, string}
     */
    public static function expected(string $state, string $kind, string $event): array
    {
        return self::EXPECTED[$state][$kind][$event] ?? throw new \LogicException(self::name($state, $kind, $event).' is not a cell.');
    }

    /**
     * What the cell comes to once what is done then was done: a line that still waited ends as the connection
     * closes, a request or a notification failing and a response being given up, whatever else came to one standing.
     *
     * @param array{string, string, string} $expected
     *
     * @return array{string, string}
     */
    public static function afterwards(array $expected, string $kind): array
    {
        [$caller, $run, $then] = $expected;
        if (self::THUS !== $then) {
            $caller = match ($caller) {
                self::PENDING => self::RESPONSE === $kind ? self::ANSWERED : self::FAILED,
                default => $caller,
            };
            $run = self::RETURNED;
        }

        return [$caller, $run];
    }

    /**
     * Every cell that cannot occur, with why.
     *
     * @return array<string, string>
     */
    public static function impossible(): array
    {
        $why = [];
        foreach (self::STATES as $state) {
            foreach ([self::NOTIFICATION, self::RESPONSE] as $kind) {
                $why[self::name($state, $kind, self::CANCEL)] = 'Only a request has a caller whose cancellation can be requested.';
            }

            $why[self::name($state, self::RESPONSE, self::DROP)] = 'A response is written by run(), which holds the connection as long as it runs: the connection cannot be dropped meanwhile.';
        }

        foreach ([self::BEING_WRITTEN, self::QUEUED] as $state) {
            $why[self::name($state, self::NOTIFICATION, self::DROP)] = 'The caller of a notification waits inside the connection for its own write, which holds the connection: it cannot be dropped meanwhile.';
        }

        return $why;
    }

    /**
     * Plays the cell.
     *
     * @return array<string, mixed> what it came to, by the names of the table
     */
    public function play(): array
    {
        return Loop::run(function (): array {
            [$out, $peerIn] = self::pair();
            [$in, $peerOut] = self::pair();
            $transport = new ProbedTransport(new StreamTransport(new ReadableResourceStream($in), new WritableResourceStream($out)));
            $peer = new PeerEnd($peerIn);
            $transport->onClosing = $peer->closing(...);
            $connection = new Connection($transport);
            $alive = \WeakReference::create($connection);
            /** @var \ArrayObject<string, string> $told */
            $told = new \ArrayObject();
            $canceller = new DeferredCancellation();

            if (self::DROP !== $this->event) {
                $this->watch($told, 'run', async($connection->run(...)));
            }
            if (self::QUEUED === $this->state) {
                $connection->sendRequest('block', ['pad' => str_repeat('x', self::BIG), 'mark' => 'blocker'])->ignore();
                self::turns(2);
            }
            $this->give($connection, $told, $canceller, $peerOut);
            self::turns(3);
            $standing = $transport->standing('line');

            switch ($this->event) {
                case self::CLOSE:
                    $connection->close();
                    break;
                case self::EOF:
                    stream_socket_shutdown($peerOut, \STREAM_SHUT_WR);
                    break;
                case self::CANCEL:
                    $canceller->cancel();
                    break;
                case self::DROP:
                    $connection = null;
                    break;
                case self::REFUSED:
                    $peer->close();
                    break;
            }
            self::turns(self::TURNS);
            $seen = [
                'the line is' => $standing,
                'the caller' => $this->caller($told, $transport),
                'run()' => $this->running($told, self::DROP === $this->event),
            ];

            [, , $then] = self::expected($this->state, $this->kind, $this->event);
            if ($this->peerReads) {
                for ($turns = 0; self::PENDING === $this->caller($told, $transport) && 512 > ++$turns;) {
                    $peer->take();
                    self::turns(1);
                }
                $seen['turns of the peer reading'] = $turns;
            } else {
                if (null !== $connection && self::THEN_CLOSE === $then) {
                    $connection->close();
                } elseif (null !== $connection && self::THEN_PROBE === $then) {
                    $this->watch($told, 'afterwards', $connection->sendRequest('probe'));
                }
            }
            self::turns(self::TURNS);
            $seen['then the caller'] = $this->caller($told, $transport);
            $seen['then run()'] = $this->running($told, self::DROP === $this->event);
            $seen['the request given afterwards'] = $told['afterwards'] ?? self::PENDING;

            // Whatever the cell came to, the connection is closed before it is dropped.
            $connection?->close();
            self::turns(self::TURNS);
            $connection = null;

            $left = [
                'the connection is alive' => null !== $alive->get(),
                'the transport is closed' => $transport->closed,
                'written after the close' => $peer->writtenAfterClosing(),
            ];

            // What the cell left open is closed here, so that it fails on what it left instead of keeping the loop
            // alive for ever.
            $transport->close();
            self::turns(self::TURNS);

            return $seen + $left;
        });
    }

    /**
     * Gives the line of the cell.
     *
     * @param \ArrayObject<string, string> $told
     * @param resource                     $peerOut what the peer writes to the connection
     */
    private function give(Connection $connection, \ArrayObject $told, DeferredCancellation $canceller, mixed $peerOut): void
    {
        $params = ['pad' => str_repeat('x', self::WRITTEN === $this->state ? self::SMALL : self::BIG), 'mark' => 'line'];
        if (self::REQUEST === $this->kind) {
            $this->watch($told, 'caller', $connection->sendRequest('ask', $params, $canceller->getCancellation()));

            return;
        }

        if (self::NOTIFICATION === $this->kind) {
            $this->watch($told, 'caller', async($connection->sendNotification(...), 'tell', $params));

            return;
        }

        // A response: the peer asks for what it is given back.
        $connection->register('echo', static fn (array $params): array => $params);
        // A line nobody reads yet does not fit in the socket: what it does not take is written turn by turn.
        stream_set_blocking($peerOut, false);
        $line = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'echo', 'params' => $params], \JSON_THROW_ON_ERROR)."\n";
        while ('' !== $line) {
            $line = substr($line, (int) fwrite($peerOut, $line));
            self::turns(1);
        }
    }

    /**
     * @param \ArrayObject<string, string> $told
     * @param Future<mixed>                $future
     */
    private function watch(\ArrayObject $told, string $name, Future $future): void
    {
        $future
            ->map(static fn (mixed $value): string => self::RESOLVED)
            ->catch(static fn (\Throwable $exception): string => (new \ReflectionClass($exception))->getShortName())
            ->map(static function (string $how) use ($told, $name): void {
                $told[$name] = $how;
            })
            ->ignore();
    }

    /**
     * @param \ArrayObject<string, string> $told
     */
    private function caller(\ArrayObject $told, ProbedTransport $transport): string
    {
        if (self::RESPONSE === $this->kind) {
            // The answer of a handler ends with the write of its response, which nothing outside awaits: it is over
            // once that write ended, or once run() returned, which it does only once every answer is over. A response
            // dropped without being given to the transport is told by the latter alone.
            $standing = $transport->standing('line');
            $over = (null !== $standing && 'under way' !== $standing) || self::RESOLVED === ($told['run'] ?? null);

            return $over ? self::ANSWERED : self::PENDING;
        }

        return $told['caller'] ?? self::PENDING;
    }

    /**
     * @param \ArrayObject<string, string> $told
     */
    private function running(\ArrayObject $told, bool $dropped): string
    {
        if ($dropped) {
            return self::NOT_RUNNING;
        }

        $how = $told['run'] ?? self::WAITING;

        return self::RESOLVED === $how ? self::RETURNED : $how;
    }

    /**
     * @return array{resource, resource} two sockets connected the UNIX way
     */
    private static function pair(): array
    {
        $pair = stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, 0);
        if (false === $pair) {
            throw new \RuntimeException('Two sockets could not be paired.');
        }

        [$first, $second] = $pair;

        return [$first, $second];
    }

    private static function turns(int $count): void
    {
        for ($left = $count; 0 < $left; --$left) {
            Loop::turn();
        }
    }
}
