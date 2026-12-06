<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

/*
 * A process that floods its stderr before it answers, more than a pipe holds, and then echoes its input: it only
 * gets to the answering when its stderr is read.
 */

for ($i = 0; $i < 5000; ++$i) {
    fwrite(\STDERR, str_repeat('x', 100)."\n");
}

fwrite(\STDOUT, "ready\n");

while (false !== ($line = fgets(\STDIN))) {
    fwrite(\STDOUT, $line);
}
