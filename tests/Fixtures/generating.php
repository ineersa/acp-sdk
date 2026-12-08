<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

/*
 * Runs the schema generator on the schema.json and the source.json it is given, and tells on its stdout what came of
 * it: `refused: <message>` for a schema the generator refuses, or `generated: <path>` followed by the content, for
 * every file. Anything else, a memory limit for one, ends the process without telling and with another exit code.
 */

use Ineersa\AcpSdk\Tools\Generator\SchemaGenerator;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$schema = $argv[1] ?? throw new RuntimeException('The path of schema.json is expected as the first argument.');
$source = $argv[2] ?? throw new RuntimeException('The path of source.json is expected as the second argument.');

try {
    $files = (new SchemaGenerator())->files($schema, $source);
} catch (RuntimeException $e) {
    echo 'refused: ', $e->getMessage(), "\n";
    exit(0);
}

foreach ($files as $path => $code) {
    echo 'generated: ', $path, "\n", $code;
}
