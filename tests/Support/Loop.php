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
            })
            ->ignore();
        EventLoop::run();

        if (null !== $failure) {
            throw $failure;
        }

        return $result;
    }
}
