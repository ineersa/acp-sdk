<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Support;

use Amp\ByteStream\ReadableStream;
use Amp\ByteStream\ResourceStream;
use Amp\Cancellation;
use Amp\DeferredFuture;

/**
 * A stream over a resource holding everything already, as the output of a process that exited does, which reads
 * nothing by itself: a read waits until it is cancelled, as the read of a stream nothing arrives on waits.
 *
 * @implements \IteratorAggregate<int, string>
 */
final class HeldStream implements ResourceStream, ReadableStream, \IteratorAggregate
{
    /** @var resource */
    private $resource;

    /** @var list<\Closure> */
    private array $onClose = [];

    private bool $closed = false;

    /**
     * @param resource $resource
     */
    public function __construct($resource)
    {
        $this->resource = $resource;
    }

    public function read(?Cancellation $cancellation = null): null
    {
        // Nothing completes the future, so only a cancellation ends the read.
        (new DeferredFuture())->getFuture()->await($cancellation);

        return null;
    }

    public function reference(): void
    {
    }

    public function unreference(): void
    {
    }

    /**
     * @return resource
     */
    public function getResource()
    {
        return $this->resource;
    }

    /**
     * @return \Traversable<int, string>
     */
    public function getIterator(): \Traversable
    {
        return new \ArrayIterator([]);
    }

    public function onClose(\Closure $onClose): void
    {
        $this->onClose[] = $onClose;
    }

    public function isReadable(): bool
    {
        return !$this->closed;
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    public function close(): void
    {
        $this->closed = true;

        foreach ($this->onClose as $callback) {
            $callback();
        }

        $this->onClose = [];
    }
}
