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
use function Amp\Future\awaitFirst;

/**
 * What a connection sends, given to the transport in the order it was given and without holding whoever gave it.
 *
 * The queue knows the order, the single writer and who waits for which write. Whether the connection is closed is
 * the connection's: it is told of a line the transport refused, and it fails whoever waits with one exception of
 * its own. Nothing the queue keeps holds the connection, so that a write waiting for the peer holds neither.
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

    /** @var ?string the key of the request the line being written asks for, null for any other line */
    private ?string $underWay = null;

    /** true once the line being written asks for a request that failed, which nobody is left to be told by */
    private bool $abandoned = false;

    /**
     * @var DeferredFuture<null>|null completed once nothing that matters is left, a line under way aside; made anew
     *                                for what is given after that, which is something left again
     */
    private ?DeferredFuture $nothingLeft = null;

    /**
     * @param \Closure(string): void           $send    writes a line to the transport, and throws once the transport refuses it
     * @param \Closure(\Throwable): \Throwable $refused is told of a line the transport refused, with what it threw, and gives
     *                                                  what whoever waits for the write of a line fails with
     */
    public function __construct(
        private readonly \Closure $send,
        private readonly \Closure $refused,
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
        // Something is left again, whatever was left before: the writer may still be in a line abandoned.
        $this->nothingLeft = null;
        $this->writer ??= async($this->write(...));
    }

    /**
     * The lines asking for a request are not written anymore, their requests having failed: what waits for them
     * fails with the exception. Whatever else was given is still written.
     *
     * A request line the transport holds already cannot be taken back. Nobody is left to be told by it, so it is
     * not waited for anymore: written() returns once nothing else is left, whether or not the transport is done
     * with it.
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

        if (null !== $this->underWay) {
            $this->abandoned = true;
            $this->tellNothingLeft();
        }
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
        if (null === $this->writer) {
            return;
        }

        if ($this->abandoned && [] === $this->lines) {
            return;
        }

        $this->nothingLeft ??= new DeferredFuture();
        awaitFirst([$this->writer, $this->nothingLeft->getFuture()]);
    }

    /**
     * Writes the queued lines one by one, so that they reach the transport in the order they were given.
     */
    private function write(): void
    {
        try {
            while (null !== $entry = array_shift($this->lines)) {
                $this->underWay = $entry[1];
                $this->abandoned = false;

                try {
                    ($this->send)($entry[0]);
                    $entry[2]?->complete(null);
                } catch (\Throwable $exception) {
                    // The request of a request line is failed by the connection closing, with the exception every
                    // pending request shares; who waits for the write of any other line fails with what the
                    // transport threw. The connection is told before, whether or not anyone waits for the line.
                    $failure = $this->refuse($exception);
                    $entry[2]?->error($failure);
                }
            }
        } finally {
            $this->writer = null;
            $this->underWay = null;
            $this->abandoned = false;
        }
    }

    /**
     * Tells the connection, and gives what the write of the line fails with.
     */
    private function refuse(\Throwable $exception): \Throwable
    {
        try {
            return ($this->refused)($exception);
        } catch (\Throwable) {
            // Closing failed as well: what the transport threw is what is known.
            return $exception;
        }
    }

    /**
     * Says that nothing is left once a line under way is abandoned, when nothing else was given.
     */
    private function tellNothingLeft(): void
    {
        if ([] === $this->lines) {
            $this->nothingLeft?->complete(null);
        }
    }
}
