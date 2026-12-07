<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Transport;

use Amp\ByteStream\ReadableResourceStream;
use Amp\Future;
use Amp\Process\Process;
use Psr\Log\LoggerInterface;
use Revolt\EventLoop;

use function Amp\async;

/**
 * What a process writes to its stderr, forwarded line by line to a logger as it is written.
 *
 * The stderr is a pipe a process whose pipe is full stops writing to, and so stops: it is read as it comes. It is
 * read through a watcher of its own rather than through the stream of the process, so that what the process leaves
 * in it can be read once it has exited without waiting for the end of the pipe, which a process started by it that
 * inherited its stderr may keep from ever coming. Once the process exited, at most EXIT_DRAIN bytes of what is left
 * are read and the pipe is closed: what a process started by it writes afterwards is neither forwarded nor read.
 *
 * @internal kept apart from ProcessTransport, which it belongs to: the lines are handed to the logger in the order
 *           they were written however long the logger takes, and a logger that suspends holds this object through
 *           that handing, but never the transport, whose destruction ends the process
 */
final class ProcessStderr
{
    /**
     * The bytes read at a time.
     */
    private const int CHUNK = 65536;

    /**
     * The longest beginning of a line kept before it is forwarded as it is: a line the process keeps writing to
     * without ending it would otherwise be kept whole.
     */
    private const int MAX_PENDING_LINE = 65536;

    /**
     * The most read once the process has exited. What the process left in the pipe holds far less: this only bounds
     * what a process started by it keeps writing to it.
     */
    private const int EXIT_DRAIN = 1 << 20;

    private readonly int $pid;

    /**
     * Kept so that its destructor closes the pipe no earlier than this object is done with it.
     */
    private readonly ReadableResourceStream $stream;

    /** @var resource|null */
    private $stderr;

    private ?string $watcher = null;

    /** @var string what was read and not handed to the logger yet */
    private string $unread = '';

    /** @var Future<null>|null the handing of what was read to the logger, running while the logger has a line */
    private ?Future $forwarder = null;

    /** @var string the beginning of a line the process has not ended yet */
    private string $pendingLine = '';

    /**
     * Whether the last line ended with a carriage return: a newline that starts the next chunk ends no line.
     */
    private bool $afterCarriageReturn = false;

    public function __construct(Process $process, private readonly ?LoggerInterface $logger)
    {
        $this->pid = $process->getPid();
        $this->stream = $process->getStderr();

        $resource = $this->stream->getResource();
        if (\is_resource($resource)) {
            $this->stderr = $resource;
            // The watcher holds this object strongly, so that it lives as long as there is something to read.
            $this->watcher = EventLoop::onReadable($resource, $this->read(...));
        }
    }

    public function __destruct()
    {
        $this->stopWatching();
    }

    /**
     * The process exited: what it left in its stderr is read, at most EXIT_DRAIN bytes, and the pipe is closed.
     * What was read is handed to the logger before this returns, however long that takes, and the line the process
     * did not end is forwarded: it is the last one it wrote.
     */
    public function finish(): void
    {
        $this->stopWatching();
        $this->drain();
        $this->startForwarding();
        $this->release();

        $this->forwarder?->await();

        if ('' !== $this->pendingLine) {
            $this->line();
        }
    }

    /**
     * Reports to the logger, or to the error log of PHP when there is none; a logger that fails must not keep the
     * stderr of the process from being read.
     *
     * @param array<string, string|int> $context
     */
    public function report(string $level, string $message, array $context): void
    {
        try {
            if (null === $this->logger) {
                // The error log of PHP has no place for a context, so the placeholders are filled in.
                error_log(strtr($message, array_combine(
                    array_map(static fn (int|string $name): string => '{'.$name.'}', array_keys($context)),
                    array_map(\strval(...), $context),
                )));
            } else {
                $this->logger->log($level, $message, $context);
            }
        } catch (\Throwable) {
            // There is nothing left to report a failing logger to.
        }
    }

    /**
     * Reads what the process wrote to its stderr since the loop last looked.
     */
    private function read(string $callbackId): void
    {
        if (!\is_resource($this->stderr)) {
            // Closed from under this object, which only happens once nothing reads it anymore.
            EventLoop::cancel($callbackId);
            $this->watcher = null;

            return;
        }

        $chunk = fread($this->stderr, self::CHUNK);

        if (!\is_string($chunk) || '' === $chunk) {
            if (feof($this->stderr)) {
                // Readable with nothing left to read: no process holds the stderr open anymore.
                $this->stopWatching();
                $this->release();
            }

            return;
        }

        $this->unread .= $chunk;

        // Nothing more is read until this was handed to the logger: the lines keep their order though the logger
        // suspend, and the pipe is what buffers the stderr, not the memory.
        EventLoop::disable($callbackId);
        $this->startForwarding();
    }

    /**
     * Has what was read handed to the logger, by one fiber at a time.
     */
    private function startForwarding(): void
    {
        if ('' !== $this->unread) {
            $this->forwarder ??= async($this->forwardUnread(...));
        }
    }

    /**
     * Hands what was read to the logger, in the order it was read, then the reads go on.
     */
    private function forwardUnread(): void
    {
        try {
            while ('' !== $this->unread) {
                $chunk = $this->unread;
                $this->unread = '';
                $this->forward($chunk);
            }
        } finally {
            $this->forwarder = null;

            if (null !== $this->watcher) {
                EventLoop::enable($this->watcher);
            }
        }
    }

    /**
     * Forwards a chunk line by line, keeping the beginning of the line the process has not ended yet. Only the chunk
     * is split, never the line kept so far, and one the process does not end is forwarded in pieces of
     * MAX_PENDING_LINE bytes at most. A carriage return ends a line too, as progress is written that way, and the
     * newline that follows one ends no line of its own, whether it comes in this chunk or in the next.
     */
    private function forward(string $chunk): void
    {
        if ($this->afterCarriageReturn && str_starts_with($chunk, "\n")) {
            $chunk = substr($chunk, 1);
        }

        $this->afterCarriageReturn = str_ends_with($chunk, "\r");

        $pieces = preg_split('/\r\n|\r|\n/', $chunk);
        if (false === $pieces || [] === $pieces) {
            return;
        }

        $this->pendingLine .= $pieces[0];
        $last = \count($pieces) - 1;
        if ($last > 0) {
            // The line kept so far was ended, empty or not.
            $this->line();

            for ($i = 1; $i < $last; ++$i) {
                $this->pendingLine = $pieces[$i];
                $this->line();
            }

            $this->pendingLine = $pieces[$last];
        }

        // What is over the longest line kept whole is forwarded in pieces of that length, none larger.
        $length = \strlen($this->pendingLine);
        for ($offset = 0; self::MAX_PENDING_LINE <= $length - $offset; $offset += self::MAX_PENDING_LINE) {
            $this->write(substr($this->pendingLine, $offset, self::MAX_PENDING_LINE));
        }

        $this->pendingLine = substr($this->pendingLine, $offset);
    }

    /**
     * Reads what the process left in its stderr once it has exited, at most EXIT_DRAIN bytes.
     */
    private function drain(): void
    {
        if (null === $this->stderr) {
            return;
        }

        $left = self::EXIT_DRAIN;
        while (\is_resource($this->stderr) && 0 < $left) {
            $chunk = fread($this->stderr, min(self::CHUNK, $left));
            if (!\is_string($chunk) || '' === $chunk) {
                break;
            }

            $this->unread .= $chunk;
            $left -= \strlen($chunk);
        }

        if (0 === $left && \is_resource($this->stderr) && '' !== fread($this->stderr, 1)) {
            $this->report('warning', 'The process {pid} left more than {bytes} bytes in its stderr once it exited: what came beyond is not forwarded.', ['pid' => $this->pid, 'bytes' => self::EXIT_DRAIN]);
        }
    }

    /**
     * Closes the stderr of the process, which is read no more: what a process started by it writes there from now
     * on fails, instead of piling up in a pipe nothing reads.
     */
    private function release(): void
    {
        if (null !== $this->stderr) {
            $this->stream->close();
            $this->stderr = null;
        }
    }

    /**
     * Forwards the line of stderr written so far, and starts a new one.
     */
    private function line(): void
    {
        $line = $this->pendingLine;
        $this->pendingLine = '';

        $this->write($line);
    }

    /**
     * Hands one line of the stderr to the logger.
     */
    private function write(string $line): void
    {
        $this->report('info', 'The process {pid} wrote to its stderr: {line}', ['pid' => $this->pid, 'line' => $line]);
    }

    private function stopWatching(): void
    {
        if (null !== $this->watcher) {
            EventLoop::cancel($this->watcher);
            $this->watcher = null;
        }
    }
}
