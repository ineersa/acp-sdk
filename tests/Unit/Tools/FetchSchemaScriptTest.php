<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\Tools;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The schema vendoring script only accepts stable schema release tags, and says so before
 * touching the network.
 */
final class FetchSchemaScriptTest extends TestCase
{
    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function invalidArguments(): iterable
    {
        yield 'no tag' => [[]];
        yield 'branch name' => [['main']];
        yield 'non-release tag' => [['schema-v1.unstable-2026-01-01']];
    }

    /**
     * @param list<string> $arguments
     */
    #[DataProvider('invalidArguments')]
    public function testRejectsAnythingButAReleaseTag(array $arguments): void
    {
        $command = escapeshellarg(\PHP_BINARY).' '.escapeshellarg(\dirname(__DIR__, 3).'/tools/fetch-schema.php');
        foreach ($arguments as $argument) {
            $command .= ' '.escapeshellarg($argument);
        }
        exec($command.' 2>&1', $output, $code);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Usage: php tools/fetch-schema.php <tag>', implode("\n", $output));
    }
}
