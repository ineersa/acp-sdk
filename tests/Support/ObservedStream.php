<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Support;

use Amp\ByteStream\WritableStream;
use Amp\DeferredFuture;
use Amp\Future;

/**
 * A stream over another one that tells, in order and as it happens, what is written through it: a test waits for
 * a write to be asked for, which on a pipe nobody reads is the moment the writer starts waiting.
 */
final class ObservedStream implements WritableStream
{
    /** @var list<string> what was written so far, a message with its newline each */
    public array $writes = [];

    /** @var array<int, array{int, DeferredFuture<null>}> the waits on a number of writes, each until that many were asked for */
    private array $waiters = [];

    public function __construct(
        private readonly WritableStream $inner,
    ) {
    }

    /**
     * Completes once at least that many writes were asked for.
     *
     * @return Future<null>
     */
    public function written(int $count): Future
    {
        $deferred = new DeferredFuture();
        if ($count <= \count($this->writes)) {
            $deferred->complete(null);
        } else {
            $this->waiters[] = [$count, $deferred];
        }

        return $deferred->getFuture();
    }

    public function write(string $bytes): void
    {
        $this->writes[] = $bytes;
        foreach ($this->waiters as $index => [$count, $deferred]) {
            if ($count <= \count($this->writes)) {
                unset($this->waiters[$index]);
                $deferred->complete(null);
            }
        }

        $this->inner->write($bytes);
    }

    public function end(): void
    {
        $this->inner->end();
    }

    public function isWritable(): bool
    {
        return $this->inner->isWritable();
    }

    public function isClosed(): bool
    {
        return $this->inner->isClosed();
    }

    public function close(): void
    {
        $this->inner->close();
    }

    public function onClose(\Closure $onClose): void
    {
        $this->inner->onClose($onClose);
    }
}
