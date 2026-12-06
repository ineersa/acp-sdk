<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Support;

use Revolt\EventLoop;

use function Amp\async;

/**
 * Runs a closure in a fiber of the event loop and returns what it returns; what it throws is rethrown.
 */
final class Loop
{
    /**
     * @template T
     *
     * @param \Closure():T $closure
     *
     * @return T
     */
    public static function run(\Closure $closure): mixed
    {
        $result = null;
        $failure = null;
        async($closure)
            ->map(static function (mixed $value) use (&$result): void {
                $result = $value;
            })
            ->catch(static function (\Throwable $exception) use (&$failure): void {
                $failure = $exception;
            })
            ->ignore();

        EventLoop::run();

        if (null !== $failure) {
            throw $failure;
        }

        return $result;
    }
}
