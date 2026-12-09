<?php

use Revolt\EventLoop;
use function Amp\async;
use function Amp\delay;

// async() gives a closure a fiber of its own. It does not run at once: the event loop runs it when it next ticks.
$work = async(function (): string {
    echo 'the fiber started', PHP_EOL;
    delay(0); // Suspends this fiber alone, until the next tick of the loop: nothing else waits for it.
    echo 'the fiber went on', PHP_EOL;

    return 'done';
});

echo 'the main script went on', PHP_EOL;

// await() outside every fiber, as in a script, runs the event loop until the future is resolved.
$result = $work->await();
echo 'the future resolved with ', $result, PHP_EOL;

// Whatever needs the loop for long, such as the run() of a connection, is started in a fiber; the loop is then run
// here, and returns once nothing is left to do.
async(function (): void {
    echo 'a second fiber started', PHP_EOL;
});
EventLoop::run();
echo 'the loop came to an end', PHP_EOL;
