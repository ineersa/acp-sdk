<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

/*
 * A process that, once its input ended, says so in the file given: a test sees it there without reading the process.
 */

stream_get_contents(\STDIN);

file_put_contents($argv[1] ?? throw new RuntimeException('The file to write to is expected as the first argument.'), 'ended');
