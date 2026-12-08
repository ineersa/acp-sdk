<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Support;

use Ineersa\AcpSdk\Tools\Generator\Loader;
use Ineersa\AcpSdk\Tools\Generator\Support\Locations;

/**
 * The wire fixtures of tests/Fixtures/wire and their two manifests: messages and values written upstream, in the
 * Agent Client Protocol repository at the commit resources/schema/v1/source.json names, with what upstream states of
 * each and what the vendored schema says of it. The NOTICE in that directory says how they were taken.
 *
 * manifest.json is written by the fetch tool: the fixtures of the documentation pages and of the Node scope table.
 * frozen.json is kept by hand: those taken once from upstream's Rust tests, and what was left out then. They are
 * read as one list here.
 *
 * A fixture is asserted only when the manifest says so: a definition names it and the SDK has a class of that name;
 * an instance of the Node scope table, which is written for v2, only where the v1 schema gives the table's verdict.
 * Any other is kept for the record, with the reason it is not asserted.
 *
 * @phpstan-type Fixture array{path: string, sha256: string, group: 'docs'|'rust'|'dispatch'|'scope', definition: string|null, pointer: string|null, role: string, upstream: 'accepts'|'refuses'|'valid'|'invalid'|null, schema: 'valid'|'invalid'|null, asserted: bool, reason: string|null, source: array{file: string, line: int, test: string|null}}
 * @phpstan-type Generated array{repository: string, tag: string, commit: string, license: string, fixtures: list<Fixture>}
 * @phpstan-type Frozen array{repository: string, tag: string, commit: string, license: string, notKept: array<string, int>, fixtures: list<Fixture>}
 * @phpstan-type Manifest array{repository: string, tag: string, commit: string, license: string, notKept: array<string, int>, fixtures: list<Fixture>}
 * @phpstan-type Manifests array{generated: Generated, frozen: Frozen}
 */
final class WireFixtures
{
    public const string DIRECTORY = 'tests/Fixtures/wire';

    /** @var Manifest|null */
    private static ?array $manifest = null;

    /** @var Manifests|null */
    private static ?array $manifests = null;

    /**
     * The two manifests as one list: the fixtures the fetch tool writes, then those kept by hand, each in the order
     * its manifest lists them.
     *
     * @return Manifest
     */
    public static function manifest(): array
    {
        if (null === self::$manifest) {
            ['generated' => $generated, 'frozen' => $frozen] = self::manifests();
            $fixtures = [...$generated['fixtures'], ...$frozen['fixtures']];
            self::$manifest = ['repository' => $frozen['repository'], 'tag' => $frozen['tag'], 'commit' => $frozen['commit'], 'license' => $frozen['license'], 'notKept' => $frozen['notKept'], 'fixtures' => $fixtures];
        }

        return self::$manifest;
    }

    /**
     * The manifest the fetch tool writes, and the one kept by hand.
     *
     * @return Manifests
     */
    public static function manifests(): array
    {
        if (null === self::$manifests) {
            /** @var Generated $generated */
            $generated = Loader::readJson(Locations::PROJECT_DIR.'/'.self::DIRECTORY.'/manifest.json');
            /** @var Frozen $frozen */
            $frozen = Loader::readJson(Locations::PROJECT_DIR.'/'.self::DIRECTORY.'/frozen.json');
            self::$manifests = ['generated' => $generated, 'frozen' => $frozen];
        }

        return self::$manifests;
    }

    /**
     * Every fixture of the given groups, asserted or not.
     *
     * @param list<string> $groups
     *
     * @return list<Fixture>
     */
    public static function fixtures(array $groups = []): array
    {
        return array_values(array_filter(
            self::manifest()['fixtures'],
            static fn (array $fixture): bool => [] === $groups || \in_array($fixture['group'], $groups, true),
        ));
    }

    /**
     * The fixtures of the given groups that a test may assert.
     *
     * @param list<string> $groups
     *
     * @return list<Fixture>
     */
    public static function asserted(array $groups = []): array
    {
        return array_values(array_filter(self::fixtures($groups), static fn (array $fixture): bool => $fixture['asserted']));
    }

    /**
     * Where a fixture is, from the fixture directory: the key the lists of differences use.
     *
     * @param Fixture $fixture
     */
    public static function key(array $fixture): string
    {
        return substr($fixture['path'], \strlen(self::DIRECTORY) + 1);
    }

    /**
     * A fixture's JSON as an array.
     *
     * @param Fixture $fixture
     *
     * @return array<string, mixed>
     */
    public static function document(array $fixture): array
    {
        /** @var array<string, mixed> $document */
        $document = Loader::readJson(Locations::PROJECT_DIR.'/'.$fixture['path']);

        return $document;
    }

    /**
     * What a fixture is an instance of its definition as: the whole of it, or the member its manifest entry points at.
     * An enum's instance is a scalar.
     *
     * @param Fixture $fixture
     */
    public static function payload(array $fixture): mixed
    {
        return null === ($pointer = self::pointed($fixture))
            ? json_decode((string) file_get_contents(Locations::PROJECT_DIR.'/'.$fixture['path']), true, 512, \JSON_THROW_ON_ERROR)
            : self::document($fixture)[$pointer];
    }

    /**
     * A fixture as it was written, decoded the way that keeps an empty object apart from an empty list: the whole
     * of it, or, for an instance of a definition, the member its manifest entry points at.
     *
     * @param Fixture     $fixture
     * @param string|null $pointer the member a manifest entry points at, for an instance of a definition
     */
    public static function asWritten(array $fixture, ?string $pointer = null): mixed
    {
        $value = json_decode((string) file_get_contents(Locations::PROJECT_DIR.'/'.$fixture['path']), false, 512, \JSON_THROW_ON_ERROR);
        if (null !== $pointer && (!\is_object($value) || !property_exists($value, $pointer))) {
            throw self::unpointed($fixture, $pointer);
        }

        return null === $pointer ? $value : $value->{$pointer};
    }

    /**
     * The member a fixture's manifest entry points at. A member that is not there is refused: it is not the same as
     * one that is null.
     *
     * @param Fixture $fixture
     */
    private static function pointed(array $fixture): ?string
    {
        $pointer = $fixture['pointer'];
        if (null !== $pointer && !\array_key_exists($pointer, self::document($fixture))) {
            throw self::unpointed($fixture, $pointer);
        }

        return $pointer;
    }

    /**
     * @param Fixture $fixture
     */
    private static function unpointed(array $fixture, string $pointer): \RuntimeException
    {
        return new \RuntimeException("{$fixture['path']} has no {$pointer} member, although its manifest entry points at it.");
    }
}
