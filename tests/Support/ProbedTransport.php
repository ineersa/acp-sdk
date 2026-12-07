<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Support;

use Ineersa\AcpSdk\Transport\Transport;

/**
 * A transport that tells which of its writes are under way and how each of them ended.
 *
 * A line is told by the mark its JSON ends with, the last property given being among the last characters: see
 * WritePath for the lines that carry one.
 */
final class ProbedTransport implements Transport
{
    /** @var list<array{string, ?string}> the mark of every line given to the transport, and how its write ended */
    public array $writes = [];

    public bool $closed = false;

    /** @var ?\Closure called when the transport is closed, before it is */
    public ?\Closure $onClosing = null;

    public function __construct(
        private readonly Transport $inner,
    ) {
    }

    public function receive(): ?string
    {
        return $this->inner->receive();
    }

    public function send(string $message): void
    {
        $this->writes[] = [self::mark($message), null];
        $write = \count($this->writes) - 1;
        try {
            $this->inner->send($message);
            $this->writes[$write][1] = 'written';
        } catch (\Throwable $exception) {
            $this->writes[$write][1] = (new \ReflectionClass($exception))->getShortName();

            throw $exception;
        }
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        if (null !== $this->onClosing) {
            ($this->onClosing)();
        }
        $this->inner->close();
    }

    /**
     * How the write of the last line with this mark stands: null when no such line was given yet, 'under way' while
     * the transport has it, 'written' once it took it, the class of what it threw otherwise.
     */
    public function standing(string $mark): ?string
    {
        $standing = null;
        foreach ($this->writes as [$given, $ended]) {
            if ($mark === $given) {
                $standing = $ended ?? 'under way';
            }
        }

        return $standing;
    }

    private static function mark(string $message): string
    {
        return 1 === preg_match('/,"mark":"([a-z-]+)"/', substr($message, -64), $match) ? $match[1] : '';
    }
}
