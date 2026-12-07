<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Support;

/**
 * The end a test holds of a socket the connection under test writes to: what arrived there, and what arrived after
 * the transport was closed.
 */
final class PeerEnd
{
    private int $received = 0;

    private int $atClosing = 0;

    private bool $closed = false;

    /** @param resource $socket */
    public function __construct(
        private readonly mixed $socket,
    ) {
        stream_set_blocking($this->socket, false);
    }

    /**
     * Takes what arrived and has not been taken yet.
     */
    public function take(): void
    {
        if ($this->closed) {
            return;
        }

        while ('' !== ($chunk = (string) @fread($this->socket, 1 << 20))) {
            $this->received += \strlen($chunk);
        }
    }

    /**
     * To be called when the transport is closed: what arrives afterwards was written after the close.
     */
    public function closing(): void
    {
        $this->take();
        $this->atClosing = $this->received;
    }

    /**
     * Closes this end, as a peer that stops reading does.
     */
    public function close(): void
    {
        $this->closed = true;
        fclose($this->socket);
    }

    /**
     * The bytes written after the transport was closed.
     */
    public function writtenAfterClosing(): int
    {
        $this->take();

        return $this->received - $this->atClosing;
    }

    /**
     * @return resource
     */
    public function socket(): mixed
    {
        return $this->socket;
    }
}
