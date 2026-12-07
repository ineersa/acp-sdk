<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tools\Generator;

use Ineersa\AcpSdk\Tools\Generator\Interpret\Interpreter;
use Ineersa\AcpSdk\Tools\Generator\Render\Renderer;
use Ineersa\AcpSdk\Tools\Generator\Support\Locations;

/**
 * The schema generator: builds the content of the generated files, then writes them or checks the ones on disk.
 *
 * Usage: php tools/generate-schema.php [--check]
 *
 * @internal
 */
final class SchemaGenerator
{
    /**
     * The content of every generated file, keyed by path relative to the project root.
     *
     * @return array<string, string>
     */
    public function files(string $schemaPath, string $sourcePath): array
    {
        return Renderer::files((new Interpreter())->interpret((new Loader())->load($schemaPath, $sourcePath)));
    }

    /**
     * @param list<string> $argv
     */
    public function main(array $argv): int
    {
        $files = $this->files(Locations::SCHEMA_PATH, Locations::SOURCE_PATH);
        $writer = new Writer(Locations::PROJECT_DIR, Locations::OUTPUT_DIR);

        if (\in_array('--check', $argv, true)) {
            return $writer->check($files);
        }
        try {
            $writer->write($files);
        } catch (\RuntimeException $e) {
            fwrite(\STDERR, 'Error: '.$e->getMessage()."\n");

            return 1;
        }

        return 0;
    }
}
