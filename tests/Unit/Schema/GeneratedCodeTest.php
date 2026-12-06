<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\Schema;

use PHPUnit\Framework\TestCase;

use function Ineersa\AcpSdk\Tools\checkGenerated;
use function Ineersa\AcpSdk\Tools\generateSchemaFiles;
use function Ineersa\AcpSdk\Tools\listGeneratedFiles;

use const Ineersa\AcpSdk\Tools\PROJECT_DIR;
use const Ineersa\AcpSdk\Tools\SCHEMA_PATH;
use const Ineersa\AcpSdk\Tools\SOURCE_PATH;

/**
 * The committed code under src/Schema is exactly what the generator produces from the vendored schema.
 */
final class GeneratedCodeTest extends TestCase
{
    public function testGeneratedCodeIsUpToDate(): void
    {
        $expected = generateSchemaFiles(SCHEMA_PATH, SOURCE_PATH);
        $actual = [];
        foreach (listGeneratedFiles() as $path) {
            $actual[$path] = (string) file_get_contents(PROJECT_DIR.'/'.$path);
        }
        ksort($actual);

        $this->assertSame(array_keys($expected), array_keys($actual), 'Generated files are missing or stale; run `php tools/generate-schema.php`.');
        foreach ($expected as $path => $content) {
            $this->assertSame($content, $actual[$path], "{$path} is out of date; run `php tools/generate-schema.php`.");
        }
    }

    public function testCheckModeSucceedsWhenUpToDate(): void
    {
        $code = $this->runCheck();

        $this->assertSame(0, $code);
    }

    public function testCheckModeFailsOnStaleFile(): void
    {
        $files = generateSchemaFiles(SCHEMA_PATH, SOURCE_PATH);
        $first = array_key_first($files);
        $this->assertNotNull($first);
        $files[$first] .= "\n// stale\n";

        ob_start();
        try {
            $code = checkGenerated($files);
        } finally {
            ob_end_clean();
        }

        $this->assertSame(1, $code);
    }

    private function runCheck(): int
    {
        exec(escapeshellarg(\PHP_BINARY).' '.escapeshellarg(PROJECT_DIR.'/tools/generate-schema.php').' --check', $output, $code);

        return $code;
    }
}
