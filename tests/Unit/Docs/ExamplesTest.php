<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\Docs;

use Ineersa\AcpSdk\Tests\Support\Samples;
use Ineersa\AcpSdk\Tools\Generator\Loader;
use Ineersa\AcpSdk\Tools\Generator\Support\Locations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;

/**
 * The documentation shows samples that are files, each under a comment naming its file, and an excerpt of a file
 * under a comment of its own kind. These tests keep a page and what it shows from drifting apart: a sample shown is
 * the file it names, an excerpt is lines of the file it names, every sample is shown somewhere, what a page says a
 * script prints is what it prints, and every test, file and page a page points at exists. The programs, which need a
 * project to run in, are ExampleProgramsTest's.
 */
final class ExamplesTest extends TestCase
{
    public function testASampleShownInTheDocsIsTheFileItNamesAndEverySampleIsShown(): void
    {
        $shown = [];

        foreach (Samples::pages() as $page) {
            foreach (Samples::blocks($page, 'sample', 'php') as [$path, $block]) {
                $this->assertFileExists(Samples::ROOT.'/'.$path, "{$page} shows a sample that is not a file.");
                // Paste the file under its comment, without its licence header, to repair it.
                $this->assertSame(rtrim(Samples::asShown(Samples::ROOT.'/'.$path)), rtrim($block), "{$page} shows {$path} as it no longer is.");
                $shown[$path] = true;
            }
        }

        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(Samples::ROOT.'/docs/examples')) as $file) {
            if ('php' === $file->getExtension()) {
                $files[substr($file->getPathname(), \strlen(Samples::ROOT) + 1)] = true;
            }
        }

        $this->assertSame([], array_keys(array_diff_key($files, $shown)), 'Samples no page shows.');
        $this->assertNotEmpty($shown, 'No page shows a sample: the comment naming the file changed shape?');
    }

    public function testAnExcerptShownInTheDocsIsLinesOfTheFileItNames(): void
    {
        $excerpts = 0;

        foreach (Samples::pages() as $page) {
            foreach (Samples::blocks($page, 'excerpt', 'php') as [$path, $block]) {
                $this->assertFileExists(Samples::ROOT.'/'.$path, "{$page} shows an excerpt of a file that is not there.");
                // Whole lines of the file, from its first to its last: a part of a line is not an excerpt of it.
                $this->assertMatchesRegularExpression('/(^|\n)'.preg_quote(rtrim($block), '/').'(\n|$)/', Samples::asShown(Samples::ROOT.'/'.$path), "{$page} shows an excerpt of {$path} as it no longer is.");
                ++$excerpts;
            }
        }

        $this->assertNotEmpty($excerpts, 'No page shows an excerpt: the comment naming the file changed shape?');
    }

    #[DataProvider('scriptsTheDocsSayTheOutputOf')]
    public function testWhatTheDocsSayAScriptPrintsIsWhatItPrints(string $script, string $printed): void
    {
        $this->assertSame($printed, rtrim(self::printed($script)), "{$script} does not print what the docs say.");
    }

    public function testEveryScriptWithAnOutputIsShownAndShownOnce(): void
    {
        $withAnOutput = [];
        $shown = [];

        foreach (Samples::pages() as $page) {
            foreach (Samples::blocks($page, 'output', 'text') as [$path]) {
                $this->assertArrayNotHasKey($path, $withAnOutput, "{$path} has its output shown twice: keep one, so that it cannot be run twice in one process.");
                $withAnOutput[$path] = true;
            }

            // The README shows what the minimal client prints, and the getting-started page the client itself.
            foreach (Samples::blocks($page, 'sample', 'php') as [$path]) {
                $shown[$path] = true;
            }
        }

        foreach (array_keys($withAnOutput) as $path) {
            $this->assertArrayHasKey($path, $shown, "{$path} has its output shown, and no page shows {$path} itself.");
        }
    }

    public function testEveryTestTheDocsPointAtExists(): void
    {
        $classes = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(Samples::ROOT.'/tests/Unit')) as $file) {
            if ('php' === $file->getExtension() && preg_match('/^namespace ([^;]+);/m', $text = (string) file_get_contents($file->getPathname()), $namespace)) {
                foreach (preg_match_all('/^(?:final |abstract )?class (\w+)/m', $text, $names) ? $names[1] : [] as $name) {
                    $classes[$name] = $namespace[1].'\\'.$name;
                }
            }
        }

        $pointed = [];

        foreach (Samples::pages() as $page) {
            $text = (string) file_get_contents($page);

            preg_match_all('/\b([A-Z]\w*Test)::(test\w+)/', $text, $methods, \PREG_SET_ORDER);
            foreach ($methods as $method) {
                $this->assertArrayHasKey($method[1], $classes, "{$page} points at {$method[1]}::{$method[2]}, and there is no {$method[1]}.");
                $this->assertTrue(method_exists($classes[$method[1]], $method[2]), "{$page} points at {$method[1]}::{$method[2]}, which does not exist.");
                $pointed[$method[1]] = true;
            }

            preg_match_all('/\b([A-Z]\w*Test)\b(?!::)/', $text, $named, \PREG_PATTERN_ORDER);
            foreach (array_diff($named[1], array_keys($pointed)) as $name) {
                $this->assertArrayHasKey($name, $classes, "{$page} names {$name}, and there is no test class of that name.");
            }
        }

        $this->assertNotEmpty($pointed, 'No page points at a test: the shape of a pointer changed?');
    }

    public function testEveryFilePageAndHeadingTheDocsLinkToIsThere(): void
    {
        $named = 0;

        foreach (Samples::pages() as $page) {
            // A path in backticks; a link to a page or a file that is not on the web, with the heading it may name;
            // a link to a heading of the page it is on.
            preg_match_all('/`((?:docs|resources|src|tests|tools)\/[\w.\/-]+)`|\]\(((?!https?:|#)[\w.\/-]+)(?:#([\w-]+))?\)|\]\(#([\w-]+)\)/', (string) file_get_contents($page), $targets, \PREG_SET_ORDER);

            foreach ($targets as $target) {
                if (isset($target[4])) {
                    $this->assertContains($target[4], self::headingsOf($page), "{$page} links to its own #{$target[4]}, and has no heading of that name.");
                    ++$named;

                    continue;
                }

                // A path in backticks is from the root of the repository; a link is from the page it is on.
                $path = $target[1] ?? '';
                $link = $target[2] ?? '';
                $namedPath = '' !== $path ? $path : $link;
                $to = '' !== $path ? Samples::ROOT.'/'.$path : \dirname($page).'/'.$link;

                $this->assertFileExists($to, "{$page} names {$namedPath}, which is not there.");

                if (null !== ($target[3] ?? null)) {
                    $this->assertContains($target[3], self::headingsOf($to), "{$page} links to {$namedPath}#{$target[3]}, and that page has no heading of that name.");
                }

                ++$named;
            }
        }

        $this->assertGreaterThan(0, $named);
    }

    public function testTheReadmeNamesTheSchemaTagTheCodeIsGeneratedFrom(): void
    {
        $tag = Loader::readJson(Locations::SOURCE_PATH)['tag'];

        // Every tag the page names is the one the repository pins: a page that names a second, older one fails too.
        preg_match_all('/schema-v\d+\.\d+\.\d+/', (string) file_get_contents(Samples::ROOT.'/README.md'), $tags, \PREG_PATTERN_ORDER);

        $this->assertSame([$tag], array_values(array_unique($tags[0])), 'The README names the tag resources/schema/v1/source.json records, and no other.');
    }

    /**
     * The headings of a page, named as GitHub names them: in lower case, its spaces as dashes. The pages link only
     * to headings of plain words, for which this is exact.
     *
     * @return list<string>
     */
    private static function headingsOf(string $page): array
    {
        preg_match_all('/^#{1,6} (.+)$/m', (string) file_get_contents($page), $headings, \PREG_PATTERN_ORDER);

        return array_map(static fn (string $heading): string => str_replace(' ', '-', strtolower(trim($heading))), $headings[1]);
    }

    /**
     * @return \Generator<string, array{string, string}>
     */
    public static function scriptsTheDocsSayTheOutputOf(): \Generator
    {
        foreach (Samples::pages() as $page) {
            foreach (Samples::blocks($page, 'output', 'text') as [$path, $block]) {
                // The programs are run where a reader pastes them, by ExampleProgramsTest.
                if (\in_array($path, Samples::PROGRAMS, true)) {
                    continue;
                }

                yield basename($page).': '.basename($path) => [Samples::ROOT.'/'.$path, $block];
            }
        }
    }

    /**
     * What a script prints, run in this process.
     */
    private static function printed(string $script): string
    {
        // A script that never comes to an end fails the test instead of hanging the suite. The timer keeps the loop
        // from no run of its own, so a script that ends the loop still ends.
        $watchdog = EventLoop::delay(10, static function () use ($script): void {
            throw new \RuntimeException("{$script} did not come to an end within 10 seconds.");
        });
        EventLoop::unreference($watchdog);

        ob_start();

        try {
            // In a closure of its own, so that what the script declares stays its own.
            (static function () use ($script): void {
                require $script;
            })();

            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
            EventLoop::cancel($watchdog);
        }
    }
}
