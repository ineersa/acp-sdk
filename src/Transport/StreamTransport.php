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
use Amp\ByteStream\StreamException;
use Amp\ByteStream\WritableStream;
use Amp\CancelledException;
use Amp\DeferredCancellation;

use function Amp\ByteStream\getStdin;
use function Amp\ByteStream\getStdout;

/**
 * Newline-delimited messages over a pair of amp streams, one message per line.
 */
final class StreamTransport implements Transport
{
    /**
     * Default cap on the bytes buffered while waiting for a newline.
     */
    public const DEFAULT_MAX_LINE_LENGTH = 4 * 1024 * 1024;

    private string $buffer = '';
    private bool $closed = false;

    /**
     * Set to false when the process, not the transport, owns the streams: closing a standard stream through the
     * event loop aborts the process at exit when the uv extension is loaded.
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
     * Transport over the standard input and output of the current process, which it leaves open when it is closed.
     */
    public static function stdio(): self
    {
        $transport = new self(getStdin(), getStdout());
        $transport->owned = false;

        return $transport;
    }

    /**
     * @throws StreamException when a line is longer than the maximum line length
     */
    public function receive(): ?string
    {
        while (!$this->closed) {
            $newline = strpos($this->buffer, "\n");
            if (false === $newline) {
                $this->checkLength($this->buffer);

                try {
                    $chunk = $this->readable->read($this->canceller->getCancellation());
                } catch (CancelledException) {
                    // Closed while waiting: nothing is read anymore.
                    return null;
                } catch (ClosedException) {
                    // The stream was closed while waiting: it has ended.
                    $chunk = null;
                }

                if (null === $chunk) {
                    // The stream ended: whatever is left is an unterminated final line.
                    $line = $this->buffer;
                    $this->buffer = '';
                    $this->checkLength($line);
                    $line = rtrim($line, "\r");

                    return '' === $line ? null : $line;
                }

                $this->buffer .= $chunk;
                $newline = strpos($this->buffer, "\n");
                if (false === $newline) {
                    continue;
                }
            }

            $line = substr($this->buffer, 0, $newline);
            $this->buffer = substr($this->buffer, $newline + 1);
            $this->checkLength($line);

            $line = rtrim($line, "\r");
            if ('' !== $line) {
                return $line;
            }
        }

        return null;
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
        $this->canceller->cancel();

        if ($this->owned) {
            $this->readable->close();
            $this->writable->close();
        }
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
