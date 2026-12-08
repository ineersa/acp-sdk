<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Support;

use PHPUnit\Framework\TestCase;

/**
 * A test that has the generator run on documents it writes: each in a child process under a memory limit (Generating),
 * in a directory of the test's own.
 */
abstract class GeneratingDocument extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/acp-sdk-'.str_replace('\\', '-', static::class).'-'.getmypid();
        $this->assertTrue(is_dir($this->dir) || mkdir($this->dir));
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->dir)) {
            return;
        }

        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($entries as $entry) {
            if ($entry->isDir()) {
                rmdir($entry->getPathname());
            } else {
                unlink($entry->getPathname());
            }
        }
        rmdir($this->dir);
    }

    /**
     * Generates the document in a child, and returns what the child wrote to its stdout.
     *
     * @param array<string, mixed> $document
     *
     * @return list<string>
     */
    protected function generate(array $document): array
    {
        $logger = new RecordingLogger();
        [$exit, $lines] = Generating::run($this->dir, $document, $logger);
        $this->assertSame(0, $exit, Generating::said($lines, $logger));

        return $lines;
    }

    /**
     * Generates a document whose root names the union, writes the classes it gives under the directory of the test,
     * loads them into this process, and returns the name of the union's class. The names are the document's: a class
     * cannot be declared twice in one process, so each document gives names no other test gives.
     *
     * @param array<string, mixed> $definitions
     *
     * @return class-string
     */
    protected function loaded(string $union, array $definitions): string
    {
        $lines = $this->generate(['$defs' => $definitions, 'properties' => ['r' => ['$ref' => '#/$defs/'.$union]]]);

        $files = [];
        $current = null;
        foreach ($lines as $line) {
            if (str_starts_with($line, 'generated: ')) {
                $current = substr($line, \strlen('generated: src/Schema/'));
                $files[$current] = '';
            } elseif (null !== $current) {
                $files[$current] .= $line."\n";
            }
        }
        $this->assertArrayHasKey($union.'.php', $files, implode("\n", $lines));

        // the union's own class comes first: its variants extend it
        uksort($files, static fn (string $a, string $b): int => [substr_count($a, '/'), $a] <=> [substr_count($b, '/'), $b]);
        foreach ($files as $path => $content) {
            $file = $this->dir.'/'.$path;
            if (!is_dir(\dirname($file))) {
                mkdir(\dirname($file));
            }
            file_put_contents($file, $content);
            require_once $file;
        }

        /** @var class-string $class */
        $class = 'Ineersa\\AcpSdk\\Schema\\'.$union;

        return $class;
    }
}
