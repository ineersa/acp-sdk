<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

/*
 * A process that writes a line of stderr no one would end, longer than the longest kept whole, then announces itself
 * and echoes its input until it ends.
 */

fwrite(\STDERR, str_repeat('x', 210000)."\n");
fwrite(\STDOUT, "ready\n");

while (false !== ($line = fgets(\STDIN))) {
    fwrite(\STDOUT, $line);
}
