<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\Tools;

use Ineersa\AcpSdk\Tools\Generator\Support\Locations;
use Ineersa\AcpSdk\Tools\WireFixtures\Scope;
use Ineersa\AcpSdk\Tools\WireFixtures\WireFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the tool that fetches the wire fixtures refuses before it writes anything: a tree that is not the one of the
 * pinned commit. The sources themselves are not in the repository, so the trees here are made of empty directories
 * and three files. The run is given a tree without a source, and trees with the three files the pin records by their
 * hash, copied from the vendored schema, which holds the same bytes: a file with a byte more must be refused, and the
 * three as they are must pass. None of these trees holds the Node scope table as it was read, so a run that read one
 * would still stop at that table, before it could write over the fixtures. The scope table is asked of its reader
 * alone, which writes nothing.
 */
final class WireFixturesToolTest extends TestCase
{
    private const array DIRECTORIES = ['schema/v1', 'docs/protocol/v1', 'agent-client-protocol-schema/src/v1', 'scripts/schema-tests'];

    private const array FILES = ['LICENSE', 'agent-client-protocol-schema/src/rpc.rs', 'scripts/schema-tests/elicitation.test.mjs'];

    private string $tree;

    protected function setUp(): void
    {
        $this->tree = sys_get_temp_dir().'/acp-sdk-wire-tool-'.getmypid();
        $this->assertTrue(mkdir($this->tree, 0777, true));
    }

    protected function tearDown(): void
    {
        self::remove($this->tree);
    }

    /**
     * @return iterable<string, array{string}>
     */
    #[DataProvider('sources')]
    public static function sources(): iterable
    {
        yield 'the documentation pages' => ['docs'];

        yield 'the schema crate' => ['agent-client-protocol-schema'];

        yield 'the licence' => ['LICENSE'];
    }

    #[DataProvider('sources')]
    public function testATreeWithoutASourceIsRefusedBeforeAnythingIsRead(string $missing): void
    {
        $manifest = Locations::PROJECT_DIR.'/'.WireFixtures::DIRECTORY.'/manifest.json';
        $this->treeWithout($missing);
        $before = file_get_contents($manifest);

        try {
            (new WireFixtures())->fetch($this->tree);
        } catch (\RuntimeException $e) {
            $this->assertSame("{$this->tree} is not a tree of the upstream repository: it has no documentation pages, no schema crate or no LICENSE.", $e->getMessage());
            $this->assertSame($before, file_get_contents($manifest), 'the manifest was written.');

            return;
        }

        $this->fail("The tool read a tree without {$missing}.");
    }

    public function testATreeWhoseScopeTableIsNotTheOneReadIsRefused(): void
    {
        $this->treeWithout('');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('scripts/schema-tests/elicitation.test.mjs changed since its scope table was read; read it again.');

        Scope::entries($this->tree);
    }

    public function testATreeWhoseRecordedFileIsNotThePinnedOneIsRefusedBeforeAnythingIsRead(): void
    {
        $manifest = Locations::PROJECT_DIR.'/'.WireFixtures::DIRECTORY.'/manifest.json';
        $this->treeWithThePinnedFiles();
        file_put_contents($this->tree.'/schema/v1/meta.json', "\n", \FILE_APPEND);
        $before = file_get_contents($manifest);

        try {
            (new WireFixtures())->fetch($this->tree);
        } catch (\RuntimeException $e) {
            $this->assertSame("{$this->tree} is not a tree of the pinned commit: schema/v1/meta.json is not the file resources/schema/v1/source.json records.", $e->getMessage());
            $this->assertSame($before, file_get_contents($manifest), 'the manifest was written.');

            return;
        }

        $this->fail('The tool read a tree whose meta.json is not the pinned one.');
    }

    public function testATreeHoldingThePinnedFilesPassesTheCheck(): void
    {
        $this->treeWithThePinnedFiles();
        $this->expectException(\RuntimeException::class);
        // The run gets past the check and stops at the next thing it reads: the scope table, which is not the one read.
        $this->expectExceptionMessage('scripts/schema-tests/elicitation.test.mjs changed since its scope table was read; read it again.');

        (new WireFixtures())->fetch($this->tree);
    }

    /** A tree with every source and none of their content, without the one given. */
    private function treeWithout(string $missing): void
    {
        foreach (self::DIRECTORIES as $directory) {
            $this->assertTrue(mkdir($this->tree.'/'.$directory, 0777, true));
        }
        foreach (self::FILES as $file) {
            $this->assertNotFalse(file_put_contents($this->tree.'/'.$file, "not what the tool reads\n"));
        }
        if ('' !== $missing) {
            self::remove($this->tree.'/'.$missing);
        }
    }

    /** A tree with every source, holding the three files the pin records by their hash, and nothing else of it. */
    private function treeWithThePinnedFiles(): void
    {
        $this->treeWithout('');
        $vendored = \dirname(Locations::SCHEMA_PATH);
        foreach (['schema/v1/schema.json', 'schema/v1/meta.json', 'LICENSE'] as $file) {
            $this->assertNotFalse(copy($vendored.'/'.basename($file), $this->tree.'/'.$file));
        }
    }

    private static function remove(string $path): void
    {
        if (is_dir($path)) {
            foreach (scandir($path) as $entry) {
                if ('.' !== $entry && '..' !== $entry) {
                    self::remove($path.'/'.$entry);
                }
            }

            rmdir($path);
        } elseif (file_exists($path)) {
            unlink($path);
        }
    }
}
