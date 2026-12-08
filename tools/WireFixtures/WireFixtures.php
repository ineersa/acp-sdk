<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tools\WireFixtures;

use Ineersa\AcpSdk\Tools\Generator\Support\Locations;
use Ineersa\AcpSdk\Tools\Generator\Writer;
use Opis\JsonSchema\Validator;

/**
 * The run: reads the three sources at the pinned commit, screens what they found against the vendored schema, and
 * writes the fixtures, their manifest, the upstream licence and a notice into tests/Fixtures/wire.
 *
 * The examples come from the upstream repository at the commit the vendored schema is pinned to, downloaded as a
 * tarball over plain HTTPS with no credentials; the URL names the upstream repository and the commit and nothing of
 * this project. A tree downloaded already can be given with --from instead.
 *
 * The tests assert a fixture only when a definition names it and the SDK has a class of that name; the manifest says
 * why any other is kept without being asserted. The validator always gets its own copy of a value, because
 * opis/json-schema writes the schema's defaults into what it validates.
 *
 * Usage: php tools/fetch-wire-fixtures.php [--from <an unpacked tree of the upstream repository>]
 *
 * @internal
 */
final class WireFixtures
{
    public const string DIRECTORY = 'tests/Fixtures/wire';

    private const string REPOSITORY = 'https://github.com/agentclientprotocol/agent-client-protocol';

    private const array NOTICE = [
        'The wire fixtures in this directory come from the Agent Client Protocol repository,',
        'https://github.com/agentclientprotocol/agent-client-protocol, and are licensed under the Apache License,',
        'Version 2.0. The LICENSE file next to this notice is the upstream one. The manifest.json file names the tag',
        'and the commit the fixtures were taken from, and says where each of them comes from.',
        '',
        'Nothing in an example was edited. JSON blocks were copied out of the documentation pages, literals were read',
        'out of the Rust crate\'s tests, and one table of the Node schema tests was expanded into its instances.',
    ];

    /**
     * @param list<string> $argv
     */
    public function main(array $argv): int
    {
        try {
            $this->fetch($this->tree($argv));
        } catch (\RuntimeException|\JsonException $e) {
            fwrite(\STDERR, 'Error: '.$e->getMessage()."\n");

            return 1;
        }

        return 0;
    }

    public function fetch(string $tree): void
    {
        // Before anything is read: a tree that lacks a source would be read as holding no examples of it, and
        // the fixtures of that group would be removed as stale.
        $crate = $tree.'/'.RustTests::CRATE;
        if (!is_dir($tree.'/'.Docs::DIRECTORY) || !is_dir($crate.'/src/v1') || !is_file($crate.'/src/rpc.rs') || !is_file($tree.'/LICENSE')) {
            throw new \RuntimeException("{$tree} is not a tree of the upstream repository: it has no documentation pages, no schema crate or no LICENSE.");
        }

        $source = json_decode((string) file_get_contents(Locations::SOURCE_PATH), true, 512, \JSON_THROW_ON_ERROR);
        $document = json_decode((string) file_get_contents(Locations::SCHEMA_PATH), false, 512, \JSON_THROW_ON_ERROR);
        $all = $document instanceof \stdClass ? ($document->{'$defs'} ?? null) : null;
        if (!\is_array($source) || !$all instanceof \stdClass) {
            throw new \RuntimeException('source.json and schema.json do not hold what this tool reads from them.');
        }
        // The tree is the pinned commit's where the pin is a hash. A tree of another commit could be read as the
        // pinned one; one that differs in its examples only is not caught here.
        foreach ($source['files'] ?? [] as $file) {
            if (!\is_array($file) || !\is_string($file['source'] ?? null) || !is_file($tree.'/'.$file['source']) || hash_file('sha256', $tree.'/'.$file['source']) !== ($file['sha256'] ?? null)) {
                throw new \RuntimeException("{$tree} is not a tree of the pinned commit: {$file['source']} is not the file resources/schema/v1/source.json records.");
            }
        }
        $defs = $byMethod = [];
        foreach (get_object_vars($all) as $name => $definition) {
            if (!$definition instanceof \stdClass) {
                throw new \RuntimeException("def {$name} is not an object.");
            }
            $defs[$name] = $definition;
            if (\is_string($definition->{'x-method'} ?? null)) {
                $byMethod[$definition->{'x-method'}][] = $name;
            }
        }
        $validator = new Validator();
        $valid = static function (string $definition, mixed $value) use ($validator, $defs, $all): bool {
            if (!isset($defs[$definition])) {
                return false;
            }
            $schema = (object) array_merge((array) $defs[$definition], ['$id' => "https://example.test/{$definition}.json", '$defs' => $all]);

            return $validator->validate(json_decode(json_encode($value, \JSON_THROW_ON_ERROR), false), $schema)->isValid();
        };

        $sources = [Docs::entries($tree, $defs, $byMethod, $valid), RustTests::entries($tree, $byMethod), Scope::entries($tree)];
        $files = $fixtures = $numbers = $notKept = [];
        foreach ([...$sources[0], ...$sources[1], ...$sources[2]] as $entry) {
            $definition = $entry['definition'];
            if ('docs' !== $entry['group'] && (!\is_string($definition) || !isset($defs[$definition]))) {
                $notKept['a type the vendored schema does not name'] = ($notKept['a type the vendored schema does not name'] ?? 0) + 1;
                continue;
            }
            $value = json_decode($entry['json'], false, 512, \JSON_THROW_ON_ERROR);
            $payload = null === $entry['pointer'] ? $value : ($value->{$entry['pointer']} ?? null);
            $entry['schema'] = \is_string($definition) ? ($valid($definition, $payload) ? 'valid' : 'invalid') : null;
            if (\is_string($definition) && $entry['asserted']) {
                if (!is_file(Locations::PROJECT_DIR.'/src/Schema/'.$definition.'.php')) {
                    $entry['asserted'] = false;
                    $entry['reason'] = 'a definition the SDK has no class for';
                } elseif ('scope' === $entry['group'] && $entry['schema'] !== $entry['upstream']) {
                    $entry['asserted'] = false;
                    $entry['reason'] = "the v1 schema says {$entry['schema']} where the table, written for v2, says {$entry['upstream']}";
                }
            }
            $key = $entry['group'].'/'.($definition ?? 'None');
            $path = \sprintf('%s/%s/%d.json', self::DIRECTORY, $key, $numbers[$key] = ($numbers[$key] ?? 0) + 1);
            $content = rtrim($entry['json'], "\n")."\n";
            unset($entry['json']);
            $files[$path] = $content;
            $fixtures[] = ['path' => $path, 'sha256' => hash('sha256', $content)] + $entry;
        }
        $files[self::DIRECTORY.'/LICENSE'] = (string) file_get_contents($tree.'/LICENSE');
        $files[self::DIRECTORY.'/NOTICE'] = implode("\n", self::NOTICE)."\n";
        $flags = \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE;
        $files[self::DIRECTORY.'/manifest.json'] = json_encode(['repository' => $source['repository'], 'tag' => $source['tag'], 'commit' => $source['commit'], 'license' => $source['license'], 'notKept' => $notKept, 'fixtures' => $fixtures], $flags)."\n";
        (new Writer(Locations::PROJECT_DIR, self::DIRECTORY, 'json'))->write($files);
        echo 'of them asserted: ', \count(array_filter($fixtures, static fn (array $fixture): bool => $fixture['asserted'])), ".\n";
    }

    /**
     * The root of the upstream tree: the one given with --from, or the pinned commit downloaded and unpacked.
     *
     * @param list<string> $argv
     */
    private function tree(array $argv): string
    {
        $source = json_decode((string) file_get_contents(Locations::SOURCE_PATH), true, 512, \JSON_THROW_ON_ERROR);
        $commit = \is_array($source) ? ($source['commit'] ?? null) : null;
        if (!\is_string($commit) || self::REPOSITORY !== (\is_array($source) ? ($source['repository'] ?? null) : null)) {
            throw new \RuntimeException('source.json does not name the repository and commit this tool reads from.');
        }
        $from = array_search('--from', $argv, true);
        if (false !== $from) {
            $given = rtrim($argv[$from + 1] ?? '', '/');

            if (!is_dir($given.'/schema/v1')) {
                throw new \RuntimeException("{$given} is not an unpacked tree of the upstream repository.");
            }

            return $given;
        }

        $name = basename(self::REPOSITORY);
        $directory = sys_get_temp_dir().'/acp-sdk-wire';
        $root = $directory.'/'.$name.'-'.$commit;
        if (!is_dir($root)) {
            if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
                throw new \RuntimeException("could not create {$directory}.");
            }
            $url = 'https://codeload.github.com/'.substr(self::REPOSITORY, \strlen('https://github.com/')).'/tar.gz/'.$commit;
            $archive = $directory.'/'.$commit.'.tar.gz';
            if (!@copy($url, $archive) || "\x1f\x8b" !== substr((string) file_get_contents($archive), 0, 2)) {
                throw new \RuntimeException("could not download {$url}.");
            }
            (new \PharData($archive))->decompress();
            (new \PharData($directory.'/'.$commit.'.tar'))->extractTo($directory, null, true);
        }

        return $root;
    }
}
