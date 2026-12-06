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
 * A PSR-3 logger that keeps what it is given, for the tests of what gets logged.
 */
final class RecordingLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array<string, mixed>}> */
    public array $records = [];

    /** @var array<int, array{int, DeferredFuture<null>}> the waits on a number of records, each until that many were logged */
    private array $waiters = [];

    /**
     * Completes once at least the given number of records were logged, so that a test waits for what a process still
     * has to write instead of looking at the records too early.
     *
     * @return Future<null>
     */
    public function recorded(int $count): Future
    {
        $deferred = new DeferredFuture();
        if ($count <= \count($this->records)) {
            $deferred->complete(null);
        } else {
            $this->waiters[] = [$count, $deferred];
        }

        return $deferred->getFuture();
    }

    /**
     * @param string               $level
     * @param array<string, mixed> $context
     */
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = ['level' => (string) $level, 'message' => (string) $message, 'context' => $context];

        foreach ($this->waiters as $index => [$count, $deferred]) {
            if ($count <= \count($this->records)) {
                unset($this->waiters[$index]);
                $deferred->complete(null);
            }
        }
    }
}
