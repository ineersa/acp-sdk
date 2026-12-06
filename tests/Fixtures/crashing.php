<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

/*
 * A process that answers its first request as an agent initializing does, and exits without answering the second
 * one, leaving another process that inherited its stdout and stderr: a request pending then is never answered, and
 * the end of its output never comes by itself. Its pid is told on stderr, which the test ends it by.
 */

require __DIR__.'/holder.php';

$first = json_decode((string) fgets(\STDIN), true);

fwrite(\STDOUT, json_encode([
    'jsonrpc' => '2.0',
    'id' => $first['id'] ?? null,
    'result' => ['protocolVersion' => 1, 'agentCapabilities' => new stdClass()],
], \JSON_UNESCAPED_SLASHES)."\n");

// The second request is read, and never answered.
fgets(\STDIN);

fwrite(\STDERR, 'holder '.holder()."\n");

exit(1);
