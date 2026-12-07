<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Support;

use Revolt\EventLoop;
use Revolt\EventLoop\UncaughtThrowable;

use function Amp\async;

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
        // A closure that waits for a message that never comes fails the test instead of hanging the suite.
        $watchdog = EventLoop::delay(10, static function (): void {
            throw new \RuntimeException('The closure did not finish within 10 seconds: is it waiting for a message that never comes?');
        });
        async($closure)
            ->map(static function (mixed $value) use (&$result, $watchdog): void {
                $result = $value;
                EventLoop::cancel($watchdog);
            })
            ->catch(static function (\Throwable $exception) use (&$failure, $watchdog): void {
                $failure = $exception;
                EventLoop::cancel($watchdog);

                // Thrown into the loop, which stops it at once: whatever the closure left running, such as a
                // process or a peer, must not keep the test waiting for a failure that is already known.
                EventLoop::queue(static fn (): never => throw $exception);
            })
            ->ignore();

        try {
            EventLoop::run();
        } catch (UncaughtThrowable $uncaught) {
            if (null === $failure || $uncaught->getPrevious() !== $failure) {
                throw $uncaught;
            }
        }

        if (null !== $failure) {
            throw $failure;
        }

        return $result;
    }

    /**
     * Lets the fibers started so far run, each until it suspends or returns: the loop starts fibers in the order
     * they were started, so one started before the call has begun its work once this returns.
     */
    public static function tick(): void
    {
        async(static fn (): null => null)->await();
    }
}
