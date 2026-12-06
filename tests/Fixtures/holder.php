<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

/*
 * For the fixtures that exit while another process keeps their stdout and stderr open, as an agent does that started
 * a server or a watcher: starts that process and tells its pid, which the test ends it by. It is started through a
 * shell that writes the pid to a file, since it could not write it to stdout without the test reading it, and with
 * the stdout and stderr of the fixture, which it inherits.
 */

function holder(): int
{
    $file = tempnam(sys_get_temp_dir(), 'acp-sdk-holder-');
    if (false === $file) {
        throw new RuntimeException('No file could be created for the pid of the process holding the pipes.');
    }

    $pipes = [];
    $shell = proc_open(
        'sleep 60 < /dev/null & echo $! > '.escapeshellarg($file),
        [0 => ['file', '/dev/null', 'r'], 1 => \STDOUT, 2 => \STDERR],
        $pipes,
    );
    if (!is_resource($shell)) {
        throw new RuntimeException('The process holding the pipes could not be started.');
    }

    // The shell exits at once: the process it started is not waited for.
    proc_close($shell);

    $pid = (int) file_get_contents($file);
    unlink($file);

    return $pid;
}
