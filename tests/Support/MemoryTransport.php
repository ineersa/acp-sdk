<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Support;

use Amp\ByteStream\ClosedException;
use Ineersa\AcpSdk\Transport\Transport;

/**
 * A transport whose peer sends fixed lines and whose output can be inspected.
 */
final class MemoryTransport implements Transport
{
    /** @var list<string> the messages sent so far */
    public array $sent = [];

    /** Set to make every send fail, as a broken pipe does. */
    public bool $failing = false;

    /** @var (callable(string): void)|null called with every sent message */
    public $onSend;

    private bool $closed = false;

    /**
     * @param list<string> $lines the lines the peer sends, in order; the stream ends once they are read
     */
    public function __construct(
        private array $lines = [],
    ) {
    }

    public function receive(): ?string
    {
        return array_shift($this->lines);
    }

    public function send(string $message): void
    {
        if ($this->closed) {
            throw new ClosedException('The transport is closed.');
        }

        if ($this->failing) {
            throw new \RuntimeException('The pipe is broken.');
        }

        $this->sent[] = $message;
        if (null !== $this->onSend) {
            ($this->onSend)($message);
        }
    }

    public function close(): void
    {
        $this->closed = true;
    }
}
