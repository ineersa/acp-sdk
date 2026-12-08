<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\Schema;

use Ineersa\AcpSdk\Tools\Generator\SchemaGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the generator says about a schema it cannot handle.
 *
 * The messages are those of the old single file: each document was run through it when the file was split, and the
 * split was to change none of them. The generated code of the vendored schema triggers no rejection, so without
 * these documents nothing would notice a message that changes.
 *
 * A reference cycle is refused with the same kind of message, but in a child process, since one left unresolved takes
 * all the memory of the process it runs in: GeneratorCycleTest.
 */
final class GeneratorRejectionTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/acp-sdk-generator-'.getmypid();
        $this->assertTrue(is_dir($this->dir) || mkdir($this->dir));
    }

    protected function tearDown(): void
    {
        foreach (['schema.json', 'source.json'] as $file) {
            if (is_file($this->dir.'/'.$file)) {
                unlink($this->dir.'/'.$file);
            }
        }

        rmdir($this->dir);
    }

    /**
     * @param array<string, mixed>      $document the content of schema.json
     * @param array<string, mixed>|null $source   the content of source.json; null for a valid one
     */
    #[DataProvider('rejectedDocuments')]
    public function testASchemaTheGeneratorCannotHandleIsRejectedAsTheOldFileRejectedIt(array $document, ?array $source, string $message): void
    {
        $this->write($document, $source ?? ['tag' => 'schema-v1']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($message);

        (new SchemaGenerator())->files($this->dir.'/schema.json', $this->dir.'/source.json');
    }

    /**
     * The old file read a definition's description only once the definition was classified, so one it rejected never
     * touched a description that is not a string. A PHP warning here fails the test.
     */
    public function testARejectedDefinitionWhoseDescriptionIsNotAStringFailsWithoutAWarningFirst(): void
    {
        $this->write(['$defs' => ['A' => ['type' => 'string', 'description' => ['not', 'a', 'string'], 'nope' => 1]], 'properties' => ['r' => ['$ref' => '#/$defs/A']]], ['tag' => 'schema-v1']);
        set_error_handler(static function (int $number, string $message, string $file, int $line): bool {
            throw new \ErrorException($message, 0, $number, $file, $line);
        });

        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('def A: unsupported keywords nope');

            (new SchemaGenerator())->files($this->dir.'/schema.json', $this->dir.'/source.json');
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Each document: the definition A, referenced from the root so that it is rendered, unless said otherwise.
     *
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>|null, string}>
     */
    public static function rejectedDocuments(): iterable
    {
        $object = static fn (array $properties): array => ['type' => 'object', 'properties' => $properties];

        yield 'an unsupported keyword' => [['$defs' => ['A' => ['type' => 'string', 'nope' => 1]], 'properties' => ['r' => ['$ref' => '#/$defs/A']]], null, 'def A: unsupported keywords nope'];
        yield 'a method annotation that is not a string' => [['$defs' => ['A' => ['type' => 'object', 'properties' => [], 'x-method' => 5]], 'properties' => ['r' => ['$ref' => '#/$defs/A']]], null, 'x-method: expected a string'];
        yield 'an unsupported type' => [['$defs' => ['A' => ['type' => 'weird']], 'properties' => ['r' => ['$ref' => '#/$defs/A']]], null, 'def A: unsupported type weird'];
        yield 'a definition that is only a title' => [['$defs' => ['A' => ['title' => 'only a title']], 'properties' => ['r' => ['$ref' => '#/$defs/A']]], null, 'def A: unsupported definition'];
        yield 'an unsupported property name' => [['$defs' => ['A' => $object(['bad-name' => ['type' => 'string']])], 'properties' => ['r' => ['$ref' => '#/$defs/A']]], null, 'A.bad-name: unsupported property name'];
        yield 'a property of an unsupported type' => [['$defs' => ['A' => $object(['p' => ['type' => 'weird']])], 'properties' => ['r' => ['$ref' => '#/$defs/A']]], null, 'A.p: unsupported type declaration'];
        yield 'required that is not a list' => [['$defs' => ['A' => ['type' => 'object', 'properties' => ['p' => ['type' => 'string']], 'required' => 'p']], 'properties' => ['r' => ['$ref' => '#/$defs/A']]], null, 'def A: expected an object or array'];
        yield 'union members that carry no type' => [['$defs' => ['A' => ['oneOf' => [['format' => 'date'], ['format' => 'time']]]], 'properties' => ['r' => ['$ref' => '#/$defs/A']]], null, 'def A: unsupported union members'];
        yield 'array members whose items are not strings' => [['$defs' => ['A' => ['anyOf' => [['type' => 'array', 'items' => ['type' => 'integer']], ['type' => 'array', 'items' => ['type' => 'integer']]]]], 'properties' => ['r' => ['$ref' => '#/$defs/A']]], null, 'def A: unsupported array member'];
        yield 'an enum whose cases collide' => [['$defs' => ['A' => ['oneOf' => [['const' => 'a'], ['const' => 'A']]]], 'properties' => ['r' => ['$ref' => '#/$defs/A']]], null, 'enum A: duplicate case A'];
        yield 'tagged variants whose names collide' => [['$defs' => ['A' => ['oneOf' => [['type' => 'object', 'properties' => ['kind' => ['const' => 'a']], 'required' => ['kind']], ['type' => 'object', 'properties' => ['kind' => ['const' => 'A']], 'required' => ['kind']]]]], 'properties' => ['r' => ['$ref' => '#/$defs/A']]], null, 'def A: duplicate variant names'];
        yield 'a union member that is not an object' => [['$defs' => ['A' => ['type' => 'object', 'oneOf' => [5]]], 'properties' => ['r' => ['$ref' => '#/$defs/A']]], null, 'def A: expected an object or array'];
        yield 'a definition that is not an object' => [['$defs' => ['A' => 5], 'properties' => ['r' => ['$ref' => '#/$defs/A']]], null, 'def A: expected an object or array'];
        yield 'definitions that are not a list' => [['$defs' => 5], null, '$defs: expected an object or array'];
        yield 'a reference to a definition that does not exist, as a property' => [['$defs' => ['A' => $object(['p' => ['$ref' => '#/$defs/Nope']])], 'properties' => ['r' => ['$ref' => '#/$defs/A']]], null, 'def Nope: unknown $ref target'];
        yield 'a reference to a definition that does not exist, as a payload' => [['$defs' => ['A' => ['oneOf' => [['allOf' => [['$ref' => '#/$defs/Nope']]]]]], 'properties' => ['r' => ['$ref' => '#/$defs/A']]], null, 'def Nope: unknown $ref target'];
        yield 'a source file without a tag' => [['$defs' => ['A' => ['type' => 'string']], 'properties' => ['r' => ['$ref' => '#/$defs/A']]], [], 'source.json: tag: expected a string'];
    }

    /**
     * @param array<string, mixed> $document
     * @param array<string, mixed> $source
     */
    private function write(array $document, array $source): void
    {
        file_put_contents($this->dir.'/schema.json', json_encode($document, \JSON_THROW_ON_ERROR));
        file_put_contents($this->dir.'/source.json', json_encode($source, \JSON_THROW_ON_ERROR));
    }
}
