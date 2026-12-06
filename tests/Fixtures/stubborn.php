<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

/*
 * A process that announces itself and then never exits by itself, whatever happens to its input.
 */

use Revolt\EventLoop;

require dirname(__DIR__, 2).'/vendor/autoload.php';

fwrite(\STDOUT, "ready\n");

// Whatever happens to its input, this process never exits: it has to be killed. An event loop with a timer that is
// never due runs for good.
EventLoop::repeat(86400 * 365, static function (): void {
});
EventLoop::run();
