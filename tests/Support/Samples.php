<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Support;

/**
 * The samples the documentation shows: files, each under a comment naming its file, in a fenced block; an excerpt of
 * a file under a comment of its own kind; and the output of a script in a second block under a comment of its own.
 * These read a page as a reader does: by those comments.
 */
final class Samples
{
    /**
     * The root of the repository.
     */
    public const string ROOT = __DIR__.'/../..';

    /**
     * The programs a reader pastes into the root of a project of their own. They cannot be run where they are.
     */
    public const array PROGRAMS = ['docs/examples/TourAgent.php', 'docs/examples/TourClient.php', 'docs/examples/minimal-agent.php', 'docs/examples/minimal-client.php', 'docs/examples/tour-agent.php', 'docs/examples/tour-client.php', 'docs/examples/rpc/over-stdio.php'];

    /**
     * @return list<string> README.md and every page under docs/
     */
    public static function pages(): array
    {
        return [self::ROOT.'/README.md', ...glob(self::ROOT.'/docs/*.md') ?: []];
    }

    /**
     * The fenced blocks of a page that follow a comment of the given kind, with the path that comment names.
     *
     * @param 'excerpt'|'output'|'sample' $kind
     * @param string                      $language the language of the fence
     * @param string|null                 $of       to take only the blocks that name this path
     *
     * @return list<array{string, string}> the path, and the text of the block that follows its comment
     */
    public static function blocks(string $page, string $kind, string $language, ?string $of = null): array
    {
        preg_match_all('/<!-- '.$kind.': ([\w.\/-]+) -->\s*```'.$language."\n(.*?)\n```/s", (string) file_get_contents($page), $matches, \PREG_SET_ORDER);

        return array_values(array_map(static fn (array $match): array => [$match[1], $match[2]], array_filter($matches, static fn (array $match): bool => null === $of || $of === $match[1])));
    }

    /**
     * The output a page shows for a sample, which has to be shown exactly once for this to say which.
     *
     * @return list<string> its lines
     */
    public static function outputOf(string $sample): array
    {
        $shown = [];

        foreach (self::pages() as $page) {
            foreach (self::blocks($page, 'output', 'text', $sample) as $block) {
                $shown[] = $block[1];
            }
        }

        if (1 !== \count($shown)) {
            throw new \RuntimeException("{$sample} has its output shown ".\count($shown).' times, not once.');
        }

        return explode("\n", $shown[0]);
    }

    /**
     * A file as the one page that shows it does, for a reader to paste it from there.
     */
    public static function shown(string $path): string
    {
        $shown = [];

        foreach (self::pages() as $page) {
            foreach (self::blocks($page, 'sample', 'php', $path) as $block) {
                $shown[] = $block[1];
            }
        }

        if (1 !== \count($shown)) {
            throw new \RuntimeException("{$path} is shown ".\count($shown).' times, not once.');
        }

        return $shown[0]."\n";
    }

    /**
     * A file as a page shows it: with its opening tag, since a program without one prints its own source, and
     * without the licence comment of a file that has one.
     */
    public static function asShown(string $file): string
    {
        return (string) preg_replace('/^<\?php\n\n(\/\*.*?\*\/\n\n)?/s', "<?php\n\n", (string) file_get_contents($file));
    }
}
