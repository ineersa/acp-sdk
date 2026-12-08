<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\Schema;

use Ineersa\AcpSdk\Tests\Support\WireFixtures;
use Ineersa\AcpSdk\Tools\Generator\Loader;
use Ineersa\AcpSdk\Tools\Generator\Support\Locations;
use PHPUnit\Framework\TestCase;

/**
 * The set of wire fixtures: the files agree with the manifests, and each manifest with the commit the schema is
 * pinned to. One manifest is written by the fetch tool; the other is kept by hand.
 */
final class WireFixtureSetTest extends TestCase
{
    private const string NAMESPACE = 'Ineersa\\AcpSdk\\Schema\\';

    /** The files of the directory that are not fixtures. */
    private const array KEPT_BESIDE = ['LICENSE', 'NOTICE', 'manifest.json', 'frozen.json'];

    /**
     * Each group the fetch refreshes, its fixtures and among them the asserted ones, as the fetch read them at this
     * pin. A re-pin that changes a number fails here, to be looked at and written anew. The groups kept by hand are
     * not counted: their files are checked by their hashes, and none may be kept that their manifest does not list.
     */
    private const array COUNTS = ['docs' => [119, 113], 'scope' => [27, 12]];

    /** The groups whose fixtures the fetch writes, and those it leaves alone, each in the order its manifest lists them. */
    private const array REFRESHED = ['docs', 'scope'];
    private const array KEPT_BY_HAND = ['rust', 'dispatch'];

    /** What the fetch left out when it took the fixtures kept by hand, by cause, as frozen.json records it. */
    private const array NOT_KEPT = ['a type the vendored schema does not name' => 24];

    /**
     * The page blocks and Rust literals kept without being asserted, by where they come from: three fragments and
     * two methods the schema does not define, one response no definition fits alone, fourteen literals typed with the
     * name of a union member's payload, and three of a definition the SDK has no class for.
     */
    private const array SET_ASIDE = [
        'docs' => ['elicitation.mdx:29', 'extensibility.mdx:58', 'extensibility.mdx:71', 'extensibility.mdx:103', 'session-config-options.mdx:150', 'session-config-options.mdx:179'],
        'rust' => [
            'client.rs:473', 'client.rs:5615', 'client.rs:5619', 'client.rs:5656', 'client.rs:5666', 'client.rs:5672', 'client.rs:5702', 'client.rs:6373', 'client.rs:6381',
            'client.rs:6391', 'content.rs:719', 'content.rs:725', 'elicitation.rs:2901', 'tool_call.rs:887', 'compaction.rs:428', 'compaction.rs:440', 'compaction.rs:453',
        ],
    ];

    /** The instances of the scope table that the table says are invalid although the v1 schema says valid. */
    private const int SCOPE_TABLE_DISAGREES = 15;

    public function testEveryFixtureIsListedOnceAndHashesAsRecorded(): void
    {
        $fixtures = WireFixtures::manifest()['fixtures'];
        $paths = array_column($fixtures, 'path');

        $this->assertSame([], array_diff_assoc($paths, array_unique($paths)), 'a fixture is listed twice.');
        foreach ($fixtures as $fixture) {
            $content = file_get_contents(Locations::PROJECT_DIR.'/'.$fixture['path']);
            $this->assertIsString($content, "{$fixture['path']} is not there.");
            $this->assertSame($fixture['sha256'], hash('sha256', $content), "{$fixture['path']} does not hash as the manifest says.");
        }
    }

    public function testNothingIsKeptThatTheManifestDoesNotList(): void
    {
        $root = Locations::PROJECT_DIR.'/'.WireFixtures::DIRECTORY.'/';
        $listed = array_map(static fn (string $path): string => Locations::PROJECT_DIR.'/'.$path, array_column(WireFixtures::manifest()['fixtures'], 'path'));
        foreach (self::KEPT_BESIDE as $name) {
            $listed[] = $root.$name;
        }
        $kept = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile()) {
                $kept[] = $file->getPathname();
            }
        }

        $this->assertSame([], array_values(array_diff($kept, $listed)), 'a file is kept that the manifest does not list.');
        $this->assertSame([], array_values(array_diff($listed, $kept)), 'the manifest lists a file that is not kept.');
    }

    public function testEachManifestNamesTheCommitTheSchemaIsPinnedTo(): void
    {
        foreach (WireFixtures::manifests() as $name => $manifest) {
            foreach (Loader::readJson(Locations::SOURCE_PATH) as $field => $value) {
                if ('files' !== $field) {
                    $this->assertSame($value, $manifest[$field], "The {$name} manifest's {$field} is not the one resources/schema/v1/source.json records.");
                }
            }
            $this->assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $manifest['commit']);
        }
    }

    public function testTheUpstreamLicenceAndTheNoticeAreThere(): void
    {
        $root = Locations::PROJECT_DIR.'/'.WireFixtures::DIRECTORY;

        $this->assertSame(file_get_contents(Locations::PROJECT_DIR.'/resources/schema/v1/LICENSE'), file_get_contents($root.'/LICENSE'));
        $notice = (string) file_get_contents($root.'/NOTICE');
        $this->assertStringContainsString(WireFixtures::manifest()['repository'], $notice);
        $this->assertStringContainsString('Nothing in an example was edited.', $notice);
    }

    public function testTheCountsAreTheOnesReadAtThisPin(): void
    {
        ['generated' => $generated, 'frozen' => $frozen] = WireFixtures::manifests();
        $groups = static fn (array $manifest): array => array_values(array_unique(array_column($manifest['fixtures'], 'group')));

        $this->assertSame(self::REFRESHED, $groups($generated), 'the manifest the fetch writes holds a group it does not refresh, or lacks one it does.');
        $this->assertSame(self::KEPT_BY_HAND, $groups($frozen), 'the manifest kept by hand holds a group the fetch refreshes, or lacks one kept by hand.');
        foreach (self::COUNTS as $group => [$kept, $asserted]) {
            $this->assertCount($kept, WireFixtures::fixtures([$group]), "{$group} fixtures kept.");
            $this->assertCount($asserted, WireFixtures::asserted([$group]), "{$group} fixtures asserted.");
        }
        $this->assertSame(self::NOT_KEPT, $frozen['notKept']);
    }

    public function testAFixtureIsAssertedOnlyWhereNothingKeepsItFromBeing(): void
    {
        foreach (WireFixtures::fixtures() as $fixture) {
            $path = $fixture['path'];
            $this->assertMatchesRegularExpression('#^'.WireFixtures::DIRECTORY.'/'.$fixture['group'].'/(?:[A-Z][A-Za-z]+|None)/\d+\.json$#', $path);
            $this->assertContains($fixture['upstream'], ['accepts', 'refuses', 'valid', 'invalid', null], $path);
            $this->assertContains($fixture['schema'], ['valid', 'invalid', null], $path);
            $this->assertNotSame('', $fixture['role'], $path);
            $this->assertContains($fixture['pointer'], ['params', 'result', 'error', null], $path);
            $this->assertGreaterThan(0, $fixture['source']['line'], $path);
            if ($fixture['asserted']) {
                $this->assertNull($fixture['reason'], $path);
                $this->assertNotNull($fixture['definition'], $path);
                $this->assertNotNull($fixture['schema'], $path);
                $this->assertTrue(class_exists(self::NAMESPACE.$fixture['definition']), "{$path} names a definition the SDK has no class of.");
            } else {
                $this->assertNotSame('', (string) $fixture['reason'], $path);
            }
        }
    }

    public function testWhatIsKeptWithoutBeingAssertedIsKnownByWhereItComesFrom(): void
    {
        $setAside = ['docs' => [], 'rust' => []];
        foreach (WireFixtures::fixtures(['docs', 'rust']) as $fixture) {
            if (!$fixture['asserted']) {
                $setAside[$fixture['group']][] = basename($fixture['source']['file']).':'.$fixture['source']['line'];
            }
        }
        $this->assertSame(self::SET_ASIDE, $setAside);

        $scope = array_filter(WireFixtures::fixtures(['scope']), static fn (array $fixture): bool => !$fixture['asserted']);
        $this->assertCount(self::SCOPE_TABLE_DISAGREES, $scope);
        foreach ($scope as $fixture) {
            $this->assertSame('invalid', $fixture['upstream'], $fixture['path']);
            $this->assertSame('valid', $fixture['schema'], $fixture['path']);
            $this->assertStringContainsString('the v1 schema says valid', (string) $fixture['reason'], $fixture['path']);
        }
    }
}
