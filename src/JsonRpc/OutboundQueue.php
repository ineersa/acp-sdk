<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\JsonRpc;

use Amp\DeferredFuture;
use Amp\Future;

use function Amp\async;

/**
 * What a connection sends, given to its transport in the order it was given and without holding whoever gave it.
 *
 * A request is only queued, since its caller waits for the answer and not for the write; a notification or a
 * response waits for its own write, so that who gave it knows when it is out. One fiber writes what is queued, as
 * a write waits for the peer to read: nothing given later overtakes it. A line the transport refuses fails whoever
 * waits for its write; the connection closes then, and hands over the exception whoever waits behind it fails with.
 *
 * @internal for Connection
 */
final class OutboundQueue
{
    /**
     * What waits to be written, in the order it was given: the line, the key of the outgoing request it asks for,
     * and the completion of its write, which only what waits for that holds.
     *
     * @var list<array{string, ?string, ?DeferredFuture<null>}>
     */
    private array $lines = [];

    /** @var Future<mixed>|null the fiber writing the lines, while there are some */
    private ?Future $writer = null;

    /**
     * @param \Closure(string): void $send writes a line to the transport, and throws once the transport refuses it
     */
    public function __construct(
        private readonly \Closure $send,
    ) {
    }

    /**
     * Queues a line, to be written in its turn.
     *
     * @param ?string               $key     the outgoing request a request line asks for, null for any other line
     * @param ?DeferredFuture<null> $written completed once the line is written and failed once the transport refuses
     *                                       it, by which who waits for the write is told; null when nothing does
     */
    public function add(string $line, ?string $key = null, ?DeferredFuture $written = null): void
    {
        $this->lines[] = [$line, $key, $written];
        $this->writer ??= async($this->write(...));
    }

    /**
     * The lines asking for a request are not written anymore, their requests having failed: what waits for them
     * fails with the exception. Whatever else was given is still written.
     */
    public function dropRequests(\Throwable $exception): void
    {
        $kept = [];
        foreach ($this->lines as [$line, $key, $written]) {
            if (null !== $key) {
                $written?->error($exception);
            } else {
                $kept[] = [$line, $key, $written];
            }
        }

        $this->lines = $kept;
    }

    /**
     * Nothing is written anymore: what waits for a write fails with the exception.
     */
    public function close(\Throwable $exception): void
    {
        $lines = $this->lines;
        $this->lines = [];
        foreach ($lines as [, , $written]) {
            $written?->error($exception);
        }
    }

    /**
     * Waits until what was queued is written, or refused.
     */
    public function written(): void
    {
        $this->writer?->await();
    }

    /**
     * Writes the queued lines one by one, so that they reach the transport in the order they were given.
     */
    private function write(): void
    {
        while (null !== $entry = array_shift($this->lines)) {
            try {
                ($this->send)($entry[0]);
                $entry[2]?->complete(null);
            } catch (\Throwable $exception) {
                // The request of a request line is failed by the connection closing, with the exception every pending
                // request shares; who waits for the write of any other line fails with what the transport threw.
                $entry[2]?->error($exception);
            }
        }

        $this->writer = null;
    }
}
