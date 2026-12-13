<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Transport;

use Amp\ByteStream\ClosedException;
use Amp\ByteStream\ReadableStream;
use Amp\ByteStream\ResourceStream;
use Amp\ByteStream\StreamException;
use Amp\ByteStream\WritableStream;
use Amp\CancelledException;
use Amp\DeferredCancellation;

use function Amp\ByteStream\getStdin;

/**
 * Newline-delimited messages over a pair of amp streams, one message per line.
 */
final class StreamTransport implements Transport
{
    /**
     * Default cap on the bytes buffered while waiting for a newline: 16 MiB. A client sends an image inline in base64,
     * so one image at a common provider maximum, 5 MB raw and about 6.7 MiB in base64, fits with room; and a line of
     * that size still fits PHP's default memory_limit of 128M once it is buffered and decoded. A larger limit is the
     * caller's choice.
     */
    public const DEFAULT_MAX_LINE_LENGTH = 16 * 1024 * 1024;

    /**
     * The most read from the stream once its end was announced. What the process feeding it left in the pipe holds
     * far less: this only bounds what a process started by it keeps writing to it.
     */
    private const int EXIT_DRAIN = 1 << 20;

    private string $buffer = '';

    /**
     * The bytes at the start of the buffer known to hold no newline: the search for one starts after them, so that a
     * long line is not searched again from its start on every read.
     */
    private int $scanned = 0;
    private bool $closed = false;

    /**
     * Set while read() is under way. Closing an amp stream under a read it was already resumed with makes that
     * read fail, its iterable streams being made so, hence close() leaves such a stream to its reader: what the
     * read returns then, a chunk or a failure, is the end of the input, see receive().
     */
    private bool $reading = false;

    /**
     * Set by endInput(): the stream is read no further once what the process feeding it left in it is taken in, which
     * happens in the receive() that was waiting, once its read is over, so that nothing is read past what it got.
     */
    private bool $ending = false;
    private bool $taken = false;

    /**
     * Set to false when the process, not the transport, owns the streams: closing a standard stream through the
     * event loop aborts the process at exit when the uv extension is loaded. What waits in the streams is released
     * on closing all the same; only the streams themselves are then left open, the output being one that releases
     * a write waiting for it without being closed.
     */
    private bool $owned = true;

    private readonly DeferredCancellation $canceller;

    /**
     * @param int $maxLineLength the longest line accepted; a longer one ends the reads with a StreamException,
     *                           since a peer that never sends a newline would otherwise exhaust the memory
     */
    public function __construct(
        private readonly ReadableStream $readable,
        private readonly WritableStream $writable,
        private readonly int $maxLineLength = self::DEFAULT_MAX_LINE_LENGTH,
    ) {
        if ($maxLineLength < 1) {
            throw new \InvalidArgumentException(\sprintf('The maximum line length must be a positive number of bytes, got %d.', $maxLineLength));
        }

        $this->canceller = new DeferredCancellation();
    }

    /**
     * Transport over the standard input and output of the current process, a command-line one, which it leaves open
     * when it is closed. The output is written through a stream of the transport's own: the one amp gives for it
     * releases a write waiting for the output only by closing the descriptor.
     *
     * The standard output carries the protocol alone, so display_errors is set to stderr when it prints to the
     * standard output, and left as it is when it is off or stderr already. That covers what PHP reports from then on,
     * not what it reported before this call, nor what the program itself writes to the standard output.
     *
     * @param int $maxLineLength the longest line accepted; a longer one ends the reads with a StreamException
     */
    public static function stdio(int $maxLineLength = self::DEFAULT_MAX_LINE_LENGTH): self
    {
        $displayErrors = strtolower(trim((string) \ini_get('display_errors')));
        if (!\in_array($displayErrors, ['', '0', 'off', 'false', 'no', 'none', 'stderr'], true)) {
            ini_set('display_errors', 'stderr');
        }

        $transport = new self(getStdin(), new StandardOutput(\STDOUT), $maxLineLength);
        $transport->owned = false;

        return $transport;
    }

    /**
     * @throws StreamException when a line is longer than the maximum line length
     */
    public function receive(): ?string
    {
        while (!$this->closed) {
            $newline = $this->findNewline();
            if (false === $newline) {
                $this->checkLength($this->buffer);

                if ($this->ending) {
                    if (!$this->taken) {
                        // The read that was waiting is over: what the stream still holds is taken in, once.
                        $this->taken = true;
                        $this->drain();
                        continue;
                    }

                    // The input ended: whatever is left is an unterminated final line.
                    return $this->finalLine();
                }

                $this->reading = true;
                try {
                    $chunk = $this->readable->read($this->canceller->getCancellation());
                } catch (CancelledException) {
                    // Either way, closed while waiting or the input ended while waiting: the loop sees which, and
                    // reads nothing more, or takes in what is left.
                    continue;
                } catch (ClosedException) {
                    // The stream was closed while waiting: it has ended.
                    $chunk = null;
                } finally {
                    $this->reading = false;

                    if ($this->isClosed() && $this->owned) {
                        // Left to this read by close(): it is the last.
                        $this->readable->close();
                    }
                }

                if ($this->isClosed()) {
                    // Closed while the read was resumed with a chunk: nothing of it is read.
                    return null;
                }

                if (null === $chunk) {
                    // The stream ended: whatever is left is an unterminated final line.
                    return $this->finalLine();
                }

                $this->buffer .= $chunk;
                $newline = $this->findNewline();
                if (false === $newline) {
                    continue;
                }
            }

            $line = substr($this->buffer, 0, $newline);
            $this->buffer = substr($this->buffer, $newline + 1);
            $this->scanned = 0;
            $this->checkLength($line);

            $line = rtrim($line, "\r");
            if ('' !== $line) {
                return $line;
            }
        }

        return null;
    }

    /**
     * Ends the input as when the process feeding the stream has exited: what it left in the stream is still delivered,
     * a last line it did not terminate included, then receive() returns null. The end of the stream itself is not
     * waited for, since a process started by the one that exited may keep it from ever coming: at most a mebibyte is
     * read past the exit, whatever such a process goes on writing.
     */
    public function endInput(): void
    {
        if ($this->closed || $this->ending) {
            return;
        }

        $this->ending = true;
        $this->canceller->cancel();
    }

    public function send(string $message): void
    {
        if (str_contains($message, "\n")) {
            throw new \InvalidArgumentException('A message must not contain newlines.');
        }

        if ($this->closed) {
            throw new ClosedException('The transport is closed.');
        }

        $this->writable->write($message."\n");
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        $this->buffer = '';
        $this->scanned = 0;
        $this->canceller->cancel();

        // What waits in the output is released whether or not the process owns the streams.
        $this->writable->close();

        if ($this->owned && !$this->reading) {
            $this->readable->close();
        }
    }

    /**
     * Takes in what the stream holds without waiting for more, which only a stream backed by a resource can be asked:
     * at most EXIT_DRAIN bytes, so that a process started by the one that exited, writing on, keeps neither this
     * from returning nor the event loop from running.
     */
    private function drain(): void
    {
        if (!$this->readable instanceof ResourceStream) {
            return;
        }

        $resource = $this->readable->getResource();
        $left = self::EXIT_DRAIN;
        while (\is_resource($resource) && 0 < $left && \is_string($chunk = fread($resource, min(8192, $left))) && '' !== $chunk) {
            $this->buffer .= $chunk;
            $left -= \strlen($chunk);
        }
    }

    /**
     * The position of the first newline in the buffer, searched for past what was searched before.
     */
    private function findNewline(): int|false
    {
        $newline = strpos($this->buffer, "\n", $this->scanned);
        if (false === $newline) {
            $this->scanned = \strlen($this->buffer);
        }

        return $newline;
    }

    /**
     * The line the input ended before a newline ended it, if any.
     */
    private function finalLine(): ?string
    {
        $line = rtrim($this->buffer, "\r");
        $this->buffer = '';
        $this->scanned = 0;

        return '' === $line ? null : $line;
    }

    /**
     * Asked of a method where a read suspended before: close() runs in between then, which the static analysis
     * does not account for when it narrows the property from the condition of the loop.
     */
    private function isClosed(): bool
    {
        return $this->closed;
    }

    /**
     * @throws StreamException when the line is longer than the maximum line length
     */
    private function checkLength(string $line): void
    {
        if (\strlen($line) > $this->maxLineLength) {
            throw new StreamException(\sprintf('A line of %d bytes exceeds the maximum line length of %d bytes.', \strlen($line), $this->maxLineLength));
        }
    }
}
