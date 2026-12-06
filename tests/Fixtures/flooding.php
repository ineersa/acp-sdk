<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

/*
 * A process that starts another one writing to its stderr without end, which inherits it, tells so on its stdout
 * and exits. The pid of that process goes to the file given, which the test ends it by.
 */

$pidFile = $argv[1] ?? throw new RuntimeException('The file for the pid is expected as the first argument.');

exec('sh -c \'echo $$ > "$1"; exec dd if=/dev/zero bs=65536 2>/dev/null 1>&2\' sh '.escapeshellarg($pidFile).' > /dev/null < /dev/null &');

// The other process writes its pid first of all, so it has started once the file says one.
while ('' === trim((string) file_get_contents($pidFile))) {
    usleep(100);
}

fwrite(\STDOUT, "flooding\n");

exit(3);
