<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

/*
 * A process that ends a line of stderr with a carriage return, waits for a line of input, and goes on with a newline:
 * the two halves of a "\r\n" reach the reader in two reads, since it is talked to in between.
 */

fwrite(\STDERR, "first\r");
fgets(\STDIN);
fwrite(\STDERR, "\nsecond\n");
fwrite(\STDOUT, "done\n");
