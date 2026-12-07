<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\Schema;

use Ineersa\AcpSdk\Tests\Unit\Schema\Support\SchemaExamples;
use Ineersa\AcpSdk\Tools\Generator\Interpret\Document;
use Ineersa\AcpSdk\Tools\Generator\Interpret\Interpreter;
use Ineersa\AcpSdk\Tools\Generator\Loader;
use Ineersa\AcpSdk\Tools\Generator\Model;
use Ineersa\AcpSdk\Tools\Generator\Model\Definition;
use Ineersa\AcpSdk\Tools\Generator\Model\EnumCase;
use Ineersa\AcpSdk\Tools\Generator\Model\EnumDefinition;
use Ineersa\AcpSdk\Tools\Generator\Model\ObjectDefinition;
use Ineersa\AcpSdk\Tools\Generator\Model\UnionDefinition;
use Ineersa\AcpSdk\Tools\Generator\Support\Locations;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every generated type round-trips a schema-valid example through fromArray() and
 * jsonSerialize(), and the serialized output validates against the official schema.
 */
final class ContractTest extends TestCase
{
    private const NAMESPACE = 'Ineersa\\AcpSdk\\Schema\\';

    /** @var array<string, mixed> */
    private static array $document;

    /** @var array<string, Definition> definitions that have a generated class, by name */
    private static array $rendered;

    private static Model $model;

    private static SchemaExamples $examples;

    private static \stdClass $jsonDocument;

    private Validator $validator;

    #[\Override]
    protected function setUp(): void
    {
        self::$document ??= Loader::readJson(Locations::SCHEMA_PATH);
        self::$examples ??= new SchemaExamples(self::$document);
        self::$jsonDocument ??= json_decode((string) file_get_contents(Locations::SCHEMA_PATH), false, 512, \JSON_THROW_ON_ERROR);
        $this->validator = new Validator();
    }

    /**
     * @return iterable<string, array{class-string, array<string, mixed>|\stdClass}>
     */
    public static function objects(): iterable
    {
        $examples = new SchemaExamples(Loader::readJson(Locations::SCHEMA_PATH));
        foreach (self::rendered() as $name => $info) {
            if ($info instanceof ObjectDefinition) {
                /** @var class-string $class */
                $class = self::NAMESPACE.$name;
                yield $name => [$class, $examples->objectExample($name)];
            }
        }
    }

    /**
     * @param array<string, mixed>|\stdClass $data
     */
    #[DataProvider('objects')]
    public function testObjectRoundTripsSchemaExample(string $class, array|\stdClass $data): void
    {
        $name = substr($class, \strlen(self::NAMESPACE));
        $this->assertSchemaValid($name, $data);

        $value = $class::fromArray(self::toArray($data));

        $this->assertEquals(self::toJson($data), self::toJson($value));
        $this->assertSchemaValid($name, $value);
    }

    /**
     * @return iterable<string, array{class-string, class-string, string, int}>
     */
    public static function unionVariants(): iterable
    {
        foreach (self::rendered() as $name => $info) {
            if (!$info instanceof UnionDefinition) {
                continue;
            }
            $members = self::model()->membersOf($name);
            /** @var class-string $unionClass */
            $unionClass = self::NAMESPACE.$name;
            foreach ($members as $index => $member) {
                /** @var class-string $variantClass */
                $variantClass = $unionClass.'\\'.$member->variant;
                yield "{$name}::{$member->variant}" => [$unionClass, $variantClass, $name, $index];
            }
        }
    }

    #[DataProvider('unionVariants')]
    public function testUnionVariantRoundTripsSchemaExample(string $unionClass, string $variantClass, string $name, int $member): void
    {
        /** @var class-string $variantClass */
        $data = self::$examples->unionMemberExample($name, $member);
        $this->assertSchemaValid($name, $data);

        $value = $unionClass::fromArray($data);

        $this->assertInstanceOf($variantClass, $value);
        $this->assertEquals(self::toJson($data), self::toJson($value));
        $this->assertSchemaValid($name, $value);
    }

    /**
     * @return iterable<string, array{class-string<\BackedEnum>, list<int|string>}>
     */
    public static function enums(): iterable
    {
        foreach (self::rendered() as $name => $info) {
            if ($info instanceof EnumDefinition) {
                /** @var class-string<\BackedEnum> $enum */
                $enum = self::NAMESPACE.$name;
                yield $name => [$enum, array_map(static fn (EnumCase $case): int|string => $case->value, $info->cases)];
            }
        }
    }

    /**
     * @param list<int|string> $values
     */
    #[DataProvider('enums')]
    public function testEnumCasesMatchSchema(string $enum, array $values): void
    {
        $this->assertSame($values, array_column($enum::cases(), 'value'));
    }

    public function testEveryGeneratedFileIsCovered(): void
    {
        $expected = [];
        foreach (self::rendered() as $name => $info) {
            if (!$info instanceof ObjectDefinition && !$info instanceof UnionDefinition && !$info instanceof EnumDefinition) {
                continue;
            }
            $expected[] = Locations::OUTPUT_DIR."/{$name}.php";
            if ($info instanceof UnionDefinition) {
                $expected[] = Locations::OUTPUT_DIR."/{$name}/Unknown{$name}.php";
                foreach (self::model()->membersOf($name) as $member) {
                    $expected[] = Locations::OUTPUT_DIR."/{$name}/{$member->variant}.php";
                }
            }
        }
        sort($expected);

        $root = \dirname(__DIR__, 3);
        $actual = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/'.Locations::OUTPUT_DIR, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $actual[] = substr($file->getPathname(), \strlen($root) + 1);
            }
        }
        sort($actual);

        $this->assertSame($expected, $actual);
    }

    /**
     * @return array<string, Definition>
     */
    private static function rendered(): array
    {
        $model = self::model();

        return array_intersect_key($model->definitions(), array_flip($model->rendered()));
    }

    private static function model(): Model
    {
        // The data providers run before setUp(), so the schema is read here too when they come first.
        self::$model ??= (new Interpreter())->interpret(new Document('', self::definitions(), array_diff_key(self::document(), ['$defs' => 1])));

        return self::$model;
    }

    /**
     * @return array<string, mixed>
     */
    private static function document(): array
    {
        self::$document ??= Loader::readJson(Locations::SCHEMA_PATH);

        return self::$document;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function definitions(): array
    {
        /** @var array<string, array<string, mixed>> $definitions */
        $definitions = self::document()['$defs'];

        return $definitions;
    }

    /**
     * @param array<mixed>|\stdClass $data decoded JSON as PHP arrays
     *
     * @return array<mixed>
     */
    private static function toArray(array|\stdClass $data): array
    {
        return json_decode((string) json_encode($data, \JSON_THROW_ON_ERROR), true, 512, \JSON_THROW_ON_ERROR);
    }

    private static function toJson(mixed $data): mixed
    {
        return json_decode((string) json_encode($data, \JSON_THROW_ON_ERROR), false, 512, \JSON_THROW_ON_ERROR);
    }

    /**
     * Validates a value against one definition of the official schema.
     *
     * @param array<mixed>|object|scalar|null $data
     */
    private function assertSchemaValid(string $name, mixed $data): void
    {
        $schema = (object) array_merge(
            (array) self::$jsonDocument->{'$defs'}->{$name},
            ['$id' => "https://example.test/{$name}.json", '$defs' => self::$jsonDocument->{'$defs'}],
        );
        $result = $this->validator->validate(self::toJson($data), $schema);

        $error = $result->error();
        $this->assertTrue($result->isValid(), "{$name}: ".(null === $error ? '' : $error->message()));
    }
}
