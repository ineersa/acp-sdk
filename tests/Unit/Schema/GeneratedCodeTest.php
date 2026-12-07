<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\Schema;

use Ineersa\AcpSdk\Tools\Generator\SchemaGenerator;
use Ineersa\AcpSdk\Tools\Generator\Support\Locations;
use Ineersa\AcpSdk\Tools\Generator\Writer;
use PHPUnit\Framework\TestCase;

/**
 * The committed code under src/Schema is exactly what the generator produces from the vendored schema.
 */
final class GeneratedCodeTest extends TestCase
{
    public function testGeneratedCodeIsUpToDate(): void
    {
        $expected = $this->generator()->files(Locations::SCHEMA_PATH, Locations::SOURCE_PATH);
        $actual = [];
        foreach ($this->writer()->listGenerated() as $path) {
            $actual[$path] = (string) file_get_contents(Locations::PROJECT_DIR.'/'.$path);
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
        $files = $this->generator()->files(Locations::SCHEMA_PATH, Locations::SOURCE_PATH);
        $first = array_key_first($files);
        $this->assertNotNull($first);
        $files[$first] .= "\n// stale\n";

        ob_start();
        try {
            $code = $this->writer()->check($files);
        } finally {
            ob_end_clean();
        }

        $this->assertSame(1, $code);
    }

    private function generator(): SchemaGenerator
    {
        return new SchemaGenerator();
    }

    private function writer(): Writer
    {
        return new Writer(Locations::PROJECT_DIR, Locations::OUTPUT_DIR);
    }

    private function runCheck(): int
    {
        exec(escapeshellarg(\PHP_BINARY).' '.escapeshellarg(Locations::PROJECT_DIR.'/tools/generate-schema.php').' --check', $output, $code);

        return $code;
    }

    /**
     * The DTO of a protocol method carries its wire name and the side that serves it, as the schema annotates it.
     */
    public function testMethodDtosCarryTheNameAndTheSideOfTheirMethod(): void
    {
        /** @var array<string, mixed> $schema */
        $schema = json_decode((string) file_get_contents(\dirname(__DIR__, 3).'/resources/schema/v1/schema.json'), true, 512, \JSON_THROW_ON_ERROR);
        /** @var array<string, array{string, string}> $expected */
        $expected = [];
        /** @var array<string, mixed> $definition */
        foreach ($schema['$defs'] as $name => $definition) {
            if (\is_string($definition['x-method'] ?? null) && \is_string($definition['x-side'] ?? null)) {
                $expected[$name] = [$definition['x-method'], $definition['x-side']];
            }
        }

        /** @var array<string, array{string, string}> $actual */
        $actual = [];
        foreach ($this->writer()->listGenerated() as $path) {
            /** @var class-string $name */
            $name = 'Ineersa\\AcpSdk\\'.str_replace('/', '\\', substr($path, \strlen('src/'), -\strlen('.php')));
            $class = new \ReflectionClass($name);
            $constants = [];
            foreach (['METHOD', 'SIDE'] as $constant) {
                $declared = $class->getReflectionConstant($constant);
                if (false !== $declared && $declared->getDeclaringClass()->getName() === $class->getName()) {
                    $constants[] = (string) $class->getConstant($constant);
                }
            }
            if ([] !== $constants) {
                $actual[$class->getShortName()] = $constants;
            }
        }
        ksort($actual);
        ksort($expected);

        // Every class that declares one of the constants declares both, with the values of the schema: no variant
        // redeclares them.
        $this->assertCount(46, $expected);
        $this->assertSame($expected, $actual);
    }
}
