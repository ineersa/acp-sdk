<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

/*
 * A process that starts another one inheriting its stdout and stderr, writes what fits in the pipes without anyone
 * reading, and exits: neither pipe ever ends by itself, since that other process outlives it. Its first line on
 * stdout and its first on stderr tell the pid of that process.
 */

require __DIR__.'/holder.php';

$holder = holder();

fwrite(\STDOUT, "holder {$holder}\n");
fwrite(\STDERR, "holder {$holder}\n");

for ($i = 0; $i < 30; ++$i) {
    fwrite(\STDOUT, sprintf('%02d %s', $i, str_repeat('x', 497))."\n");
}

fwrite(\STDERR, "The exiting process is starting.\n");
fwrite(\STDERR, 'The exiting process is done.');

exit(3);
