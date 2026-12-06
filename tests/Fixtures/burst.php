<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

/*
 * A process that writes three lines of stderr at once, waits for a line of input, and exits leaving a last line of
 * stderr it does not end.
 */

fwrite(\STDERR, "one\ntwo\nthree\n");

fgets(\STDIN);

fwrite(\STDERR, 'bye');
