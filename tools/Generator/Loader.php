<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tools\Generator;

use Ineersa\AcpSdk\Tools\Generator\Interpret\Document;
use Ineersa\AcpSdk\Tools\Generator\Support\Assert;

/**
 * Reads the vendored schema and its provenance.
 *
 * @internal
 */
final class Loader
{
    /**
     * @return array<string, mixed>
     */
    public static function readJson(string $path): array
    {
        $decoded = json_decode((string) file_get_contents($path), true, 512, \JSON_THROW_ON_ERROR);
        if (!\is_array($decoded)) {
            Assert::fail($path, 'expected a JSON object');
        }

        return $decoded;
    }

    public function load(string $schemaPath, string $sourcePath): Document
    {
        $tag = Assert::string(self::readJson($sourcePath)['tag'] ?? null, 'source.json: tag');
        $document = self::readJson($schemaPath);
        $definitions = [];
        foreach (Assert::array($document['$defs'] ?? null, '$defs') as $name => $definition) {
            $definitions[Assert::string($name)] = Assert::array($definition, "def {$name}");
        }
        unset($document['$defs']);

        return new Document($tag, $definitions, $document);
    }
}
