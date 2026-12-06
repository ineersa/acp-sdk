<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Support;

use Amp\DeferredFuture;
use Amp\Future;
use Psr\Log\AbstractLogger;

/**
 * A PSR-3 logger that suspends inside log() until it is let through, as one writing through an asynchronous stream
 * does, and tells what was handed to it and what it let through.
 */
final class GatedLogger extends AbstractLogger
{
    /** @var list<string> the lines of stderr handed to log(), in order */
    public array $given = [];

    /** @var list<string> the lines of stderr log() returned for, in order */
    public array $letThrough = [];

    /** @var DeferredFuture<null> completed once the logger lets everything through */
    private readonly DeferredFuture $gate;

    private bool $open = false;

    /** @var array<int, array{int, DeferredFuture<null>}> the waits on a number of lines, each until that many were handed */
    private array $waiters = [];

    public function __construct()
    {
        $this->gate = new DeferredFuture();
    }

    /**
     * Completes once log() was handed that many lines, so that a test knows the logger holds one.
     *
     * @return Future<null>
     */
    public function given(int $count): Future
    {
        $deferred = new DeferredFuture();
        if ($count <= \count($this->given)) {
            $deferred->complete(null);
        } else {
            $this->waiters[] = [$count, $deferred];
        }

        return $deferred->getFuture();
    }

    /**
     * Lets through everything handed from now on.
     */
    public function open(): void
    {
        $this->open = true;
        $this->gate->complete(null);
    }

    /**
     * @param string              $level
     * @param array<string,mixed> $context
     */
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $line = $context['line'] ?? null;
        $this->given[] = \is_string($line) ? $line : (string) $message;

        foreach ($this->waiters as $index => [$count, $deferred]) {
            if ($count <= \count($this->given)) {
                unset($this->waiters[$index]);
                $deferred->complete(null);
            }
        }

        if (!$this->open) {
            $this->gate->getFuture()->await();
        }

        $this->letThrough[] = $this->given[\count($this->given) - 1];
    }
}
