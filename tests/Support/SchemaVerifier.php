<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Support;

use Ineersa\AcpSdk\Tools\Generator\Support\Locations;
use Opis\JsonSchema\ValidationResult;
use Opis\JsonSchema\Validator;

/**
 * Says of a value whether it is an instance of one definition of the vendored schema.
 *
 * What is validated is a copy of the value: opis/json-schema writes the schema's defaults into what it validates.
 */
final class SchemaVerifier
{
    private readonly Validator $validator;

    private readonly \stdClass $definitions;

    public function __construct()
    {
        $document = json_decode((string) file_get_contents(Locations::SCHEMA_PATH), false, 512, \JSON_THROW_ON_ERROR);
        if (!$document instanceof \stdClass || !($document->{'$defs'} ?? null) instanceof \stdClass) {
            throw new \RuntimeException('The vendored schema.json holds no definitions.');
        }
        $this->definitions = $document->{'$defs'};
        $this->validator = new Validator();
    }

    /** The definitions of the vendored schema, as the document writes them. */
    public function definitions(): \stdClass
    {
        return $this->definitions;
    }

    /**
     * @param array<mixed>|object|scalar|null $data
     */
    public function check(string $definition, mixed $data): ValidationResult
    {
        return $this->validate($this->definitions->{$definition}, "https://example.test/{$definition}.json", $data);
    }

    /**
     * Validates against any schema of the vendored document, one member of a union for example, with the document's
     * definitions in scope of its references. The id tells the schema apart from the others.
     *
     * @param array<mixed>|object|scalar|null $data
     */
    public function checkSchema(\stdClass $schema, string $id, mixed $data): ValidationResult
    {
        return $this->validate($schema, $id, $data);
    }

    /**
     * @param array<mixed>|object|scalar|null $data
     */
    public function isValid(string $definition, mixed $data): bool
    {
        return $this->check($definition, $data)->isValid();
    }

    /**
     * @param array<mixed>|object|scalar|null $data
     */
    public function isValidSchema(\stdClass $schema, string $id, mixed $data): bool
    {
        return $this->validate($schema, $id, $data)->isValid();
    }

    /**
     * @param array<mixed>|object|scalar|null $data
     */
    private function validate(\stdClass $schema, string $id, mixed $data): ValidationResult
    {
        $schema = (object) array_merge((array) $schema, ['$id' => $id, '$defs' => $this->definitions]);
        $copy = json_decode(json_encode($data, \JSON_THROW_ON_ERROR), false, 512, \JSON_THROW_ON_ERROR);

        return $this->validator->validate($copy, $schema);
    }
}
