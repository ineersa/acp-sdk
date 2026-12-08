<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\Schema;

use Ineersa\AcpSdk\Tools\Generator\Writer;
use PHPUnit\Framework\TestCase;

/**
 * The write mode, what `php tools/generate-schema.php` does without `--check`, in a project directory of its own:
 * what it writes, what it removes, and what it prints.
 */
final class WriterTest extends TestCase
{
    private string $project;

    protected function setUp(): void
    {
        $this->project = sys_get_temp_dir().'/acp-sdk-writer-'.getmypid();
        $this->assertTrue(is_dir($this->project) || mkdir($this->project, 0777, true));
    }

    protected function tearDown(): void
    {
        $remove = static function (string $path) use (&$remove): void {
            if (is_dir($path)) {
                foreach (scandir($path) as $entry) {
                    if ('.' !== $entry && '..' !== $entry) {
                        $remove($path.'/'.$entry);
                    }
                }

                rmdir($path);
            } elseif (file_exists($path)) {
                unlink($path);
            }
        };

        $remove($this->project);
    }

    public function testWriteMakesTheDiskTheGeneratedSetAndSaysWhatItDid(): void
    {
        mkdir($this->project.'/src/Schema', 0777, true);
        file_put_contents($this->project.'/src/Schema/Same.php', "<?php\n");
        file_put_contents($this->project.'/src/Schema/Changed.php', "<?php\n// before\n");
        file_put_contents($this->project.'/src/Schema/Stale.php', "<?php\n");
        $writer = new Writer($this->project, 'src/Schema');
        $files = [
            'src/Schema/Changed.php' => "<?php\n// after\n",
            'src/Schema/Same.php' => "<?php\n",
            'src/Schema/Union/Variant.php' => "<?php\n",
        ];

        [$output, $code] = self::printed(static fn (): int => $writer->check($files));

        $this->assertSame(1, $code);
        $this->assertSame("Generated schema is out of date; run `php tools/generate-schema.php` and commit the result:\n  out of date src/Schema/Changed.php\n  missing src/Schema/Union/Variant.php\n  stale src/Schema/Stale.php\n", $output);

        [$output, $returned] = self::printed(static fn () => $writer->write($files));

        $this->assertNull($returned);
        $this->assertSame("removed src/Schema/Stale.php\n3 files generated in src/Schema\n", $output);
        $this->assertSame(['src/Schema/Changed.php', 'src/Schema/Same.php', 'src/Schema/Union/Variant.php'], $writer->listGenerated());
        $this->assertFileDoesNotExist($this->project.'/src/Schema/Stale.php');
        foreach ($files as $path => $content) {
            $this->assertStringEqualsFile($this->project.'/'.$path, $content);
        }

        [$output, $code] = self::printed(static fn (): int => $writer->check($files));

        $this->assertSame(0, $code);
        $this->assertSame("Generated schema is up to date (3 files).\n", $output);
    }

    public function testOnlyTheFilesOfTheGivenExtensionAreTheGeneratedOnes(): void
    {
        mkdir($this->project.'/fixtures/Sub', 0777, true);
        file_put_contents($this->project.'/fixtures/Stale.json', "{}\n");
        file_put_contents($this->project.'/fixtures/Sub/Stale.json', "{}\n");
        file_put_contents($this->project.'/fixtures/Kept.txt', "kept\n");
        $writer = new Writer($this->project, 'fixtures', 'json');

        $this->assertSame(['fixtures/Stale.json', 'fixtures/Sub/Stale.json'], $writer->listGenerated());

        [$output] = self::printed(static fn () => $writer->write(['fixtures/New.json' => "{}\n", 'fixtures/Sub/New.json' => "{}\n"]));

        $this->assertSame("removed fixtures/Stale.json\nremoved fixtures/Sub/Stale.json\n2 files generated in fixtures\n", $output);
        $this->assertSame(['fixtures/New.json', 'fixtures/Sub/New.json'], $writer->listGenerated());
        $this->assertFileDoesNotExist($this->project.'/fixtures/Stale.json');
        $this->assertFileDoesNotExist($this->project.'/fixtures/Sub/Stale.json');
        $this->assertStringEqualsFile($this->project.'/fixtures/Kept.txt', "kept\n");
    }

    public function testWhatIsLeftAloneIsNeitherRemovedNorListed(): void
    {
        mkdir($this->project.'/wire/rust/Sub', 0777, true);
        mkdir($this->project.'/wire/dispatch');
        foreach (['wire/rust/Sub/A.json', 'wire/dispatch/B.json', 'wire/frozen.json', 'wire/Stale.json'] as $path) {
            file_put_contents($this->project.'/'.$path, "{}\n");
        }
        $writer = new Writer($this->project, 'wire', 'json', ['wire/rust', 'wire/dispatch', 'wire/frozen.json']);

        $this->assertSame(['wire/Stale.json'], $writer->listGenerated());

        [$output] = self::printed(static fn () => $writer->write(['wire/docs/New.json' => "{}\n"]));

        $this->assertSame("removed wire/Stale.json\n1 files generated in wire\n", $output);
        foreach (['wire/rust/Sub/A.json', 'wire/dispatch/B.json', 'wire/frozen.json'] as $path) {
            $this->assertStringEqualsFile($this->project.'/'.$path, "{}\n");
        }
        $this->assertFileDoesNotExist($this->project.'/wire/Stale.json');
    }

    public function testAFileToWriteUnderWhatIsLeftAloneIsRefusedBeforeAnythingIsWritten(): void
    {
        mkdir($this->project.'/wire/rust', 0777, true);
        file_put_contents($this->project.'/wire/rust/A.json', "kept\n");
        $writer = new Writer($this->project, 'wire', 'json', ['wire/rust']);

        try {
            $writer->write(['wire/docs/New.json' => "{}\n", 'wire/rust/A.json' => "{}\n"]);
        } catch (\RuntimeException $e) {
            $this->assertSame('wire/rust/A.json is kept by hand: this writer neither writes nor removes it.', $e->getMessage());
            $this->assertStringEqualsFile($this->project.'/wire/rust/A.json', "kept\n");
            $this->assertFileDoesNotExist($this->project.'/wire/docs/New.json');

            return;
        }

        $this->fail('The writer was given a file kept by hand and did not refuse it.');
    }

    public function testADirectoryThatCannotBeCreatedIsReportedByItsPath(): void
    {
        mkdir($this->project.'/src', 0777, true);
        file_put_contents($this->project.'/src/Schema', "<?php\n");
        $writer = new Writer($this->project, 'src/Schema');
        // mkdir() warns before the writer reports the failure.
        set_error_handler(static function (): bool {
            return true;
        });

        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage("could not create directory {$this->project}/src/Schema/Union.");

            $writer->write(['src/Schema/Union/Variant.php' => "<?php\n"]);
        } finally {
            restore_error_handler();
        }
    }

    public function testNothingIsGeneratedWhereThereIsNoOutputDirectory(): void
    {
        $writer = new Writer($this->project, 'src/Schema');

        $this->assertSame([], $writer->listGenerated());
    }

    /**
     * What a call prints on the standard output, and what it returns.
     *
     * @template T
     *
     * @param \Closure(): T $call
     *
     * @return array{string, T}
     */
    private static function printed(\Closure $call): array
    {
        ob_start();

        try {
            $result = $call();
        } catch (\Throwable $e) {
            ob_end_clean();

            throw $e;
        }

        $output = ob_get_clean();
        if (false === $output) {
            throw new \RuntimeException('The standard output was not captured.');
        }

        return [$output, $result];
    }
}
