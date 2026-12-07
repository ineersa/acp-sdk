<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Transport;

use Amp\ByteStream\ClosedException;
use Amp\ByteStream\WritableStream;
use Amp\DeferredFuture;
use Amp\Future;
use Revolt\EventLoop;

use function Amp\Future\await;

/**
 * The standard output of the current process as a stream that is never closed.
 *
 * A write the output does not take yet waits for it, and is released by close() without the descriptor being closed,
 * which through the event loop aborts the process at its end. It is written through a watcher of its own for that
 * reason: the stream amp gives for the output releases a waiting write only by closing the descriptor.
 *
 * @internal for StreamTransport::stdio()
 */
final class StandardOutput implements WritableStream
{
    /**
     * The bytes offered to the output at a time.
     */
    private const int CHUNK = 8192;

    /** @var resource|null */
    private $stream;

    /** @var list<array{string, int, DeferredFuture<null>}> what waits to be written, from which byte, and for it, in order */
    private array $waiting = [];

    /** @var list<\Closure> */
    private array $onClose = [];

    private ?string $watcher = null;

    private bool $closed = false;

    /**
     * @param resource $stream an open stream, made non-blocking here, such as STDOUT
     *
     * @throws \InvalidArgumentException when the stream is not an open stream
     */
    public function __construct($stream)
    {
        if (!\is_resource($stream)) {
            throw new \InvalidArgumentException('The output must be an open stream.');
        }

        stream_set_blocking($stream, false);
        stream_set_write_buffer($stream, 0);
        $this->stream = $stream;
    }

    public function __destruct()
    {
        $this->stopWatching();
    }

    /**
     * @throws ClosedException when the stream is closed, or the output cannot be written to anymore
     */
    public function write(string $bytes): void
    {
        if ($this->closed) {
            throw new ClosedException('The stream is closed.');
        }

        if ('' === $bytes) {
            return;
        }

        $written = new DeferredFuture();
        $this->waiting[] = [$bytes, 0, $written];
        $this->offer();
        $written->getFuture()->await();
    }

    /**
     * Ends the stream once what was given is written, what is given while this waits included, and closes it then:
     * the descriptor stays open. A write the output refuses fails this, the stream being closed all the same.
     */
    public function end(): void
    {
        try {
            // What is given while this waits is written too.
            while ([] !== $this->waiting) {
                await(array_map(static fn (array $waiting): Future => $waiting[2]->getFuture(), $this->waiting));
            }
        } finally {
            $this->close();
        }
    }

    public function isWritable(): bool
    {
        return !$this->closed && \is_resource($this->stream);
    }

    public function isClosed(): bool
    {
        return $this->closed || !\is_resource($this->stream);
    }

    /**
     * Releases what waits to be written; the descriptor stays open, it belongs to the process.
     */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        $this->release(new ClosedException('The stream was closed while a write waited for the output.'));
    }

    public function onClose(\Closure $onClose): void
    {
        if ($this->closed) {
            $onClose();

            return;
        }

        $this->onClose[] = $onClose;
    }

    /**
     * Writes what the output takes now and has the rest written once it takes more. An output that refused a write
     * refuses them from now on: a write that failed, which returns false, is not one the output had no room for yet,
     * which writes nothing.
     */
    private function offer(): void
    {
        if (!\is_resource($this->stream)) {
            // The stream was closed elsewhere: the output is gone, as is the pipe of a reader that closed it.
            $this->closed = true;
            $this->release(new ClosedException('The output cannot be written to anymore.'));

            return;
        }

        while ([] !== $this->waiting) {
            [$bytes, $offset, $written] = $this->waiting[0];

            $count = $this->put(substr($bytes, $offset, self::CHUNK));
            if (false === $count) {
                // The output is gone, as is the pipe of a reader that closed it.
                $this->closed = true;
                $this->release(new ClosedException('The output cannot be written to anymore.'));

                return;
            }

            if (0 === $count) {
                // The output is full: the rest is written once it takes something.
                $this->watcher ??= EventLoop::onWritable($this->stream, $this->offer(...));

                return;
            }

            $offset += $count;
            if (\strlen($bytes) > $offset) {
                // The rest is written from where the output stopped taking it: what waits is never copied.
                $this->waiting[0] = [$bytes, $offset, $written];

                continue;
            }

            array_shift($this->waiting);
            $written->complete(null);
        }

        $this->stopWatching();
    }

    /**
     * Fails what waits to be written with one exception, stops watching the output and tells it was closed.
     */
    private function release(ClosedException $exception): void
    {
        $this->stopWatching();

        $waiting = $this->waiting;
        $this->waiting = [];
        foreach ($waiting as [, , $written]) {
            $written->error($exception);
        }

        $onClose = $this->onClose;
        $this->onClose = [];
        foreach ($onClose as $callback) {
            $callback();
        }
    }

    /**
     * Writes to the output. A write that fails says so with a warning, which is not printed but returned as false;
     * one the output had no room for writes nothing and says nothing.
     *
     * @return int|false the bytes written, none when the output had no room for them, false when the write failed
     */
    private function put(string $bytes): int|false
    {
        if (!\is_resource($this->stream)) {
            return false;
        }

        set_error_handler(static function (int $type, string $message): never {
            throw new \ErrorException($message, 0, $type);
        });

        try {
            return fwrite($this->stream, $bytes);
        } catch (\ErrorException) {
            return false;
        } finally {
            restore_error_handler();
        }
    }

    private function stopWatching(): void
    {
        if (null !== $this->watcher) {
            EventLoop::cancel($this->watcher);
            $this->watcher = null;
        }
    }
}
