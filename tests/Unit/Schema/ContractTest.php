<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\Schema;

use Ineersa\AcpSdk\Tests\Unit\Schema\Support\SchemaExamples;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function Ineersa\AcpSdk\Tools\buildModel;
use function Ineersa\AcpSdk\Tools\collectDirectReferences;
use function Ineersa\AcpSdk\Tools\readJson;
use function Ineersa\AcpSdk\Tools\renderedDefinitions;
use function Ineersa\AcpSdk\Tools\unionMembers;

use const Ineersa\AcpSdk\Tools\OUTPUT_DIR;
use const Ineersa\AcpSdk\Tools\SCHEMA_PATH;

/**
 * Every generated type round-trips a schema-valid example through fromArray() and
 * jsonSerialize(), and the serialized output validates against the official schema.
 */
final class ContractTest extends TestCase
{
    private const NAMESPACE = 'Ineersa\\AcpSdk\\Schema\\';

    /** @var array<string, mixed> */
    private static array $document;

    /** @var array<string, array<string, mixed>> definitions that have a generated class, by name */
    private static array $rendered;

    /** @var array{model: array<string, array<string, mixed>>, direct: list<string>} */
    private static array $gen;

    private static SchemaExamples $examples;

    private static \stdClass $jsonDocument;

    private Validator $validator;

    #[\Override]
    protected function setUp(): void
    {
        self::$document ??= readJson(SCHEMA_PATH);
        self::$examples ??= new SchemaExamples(self::$document);
        self::$jsonDocument ??= json_decode((string) file_get_contents(SCHEMA_PATH), false, 512, \JSON_THROW_ON_ERROR);
        $this->validator = new Validator();
    }

    /**
     * @return iterable<string, array{class-string, array<string, mixed>|\stdClass}>
     */
    public static function objects(): iterable
    {
        $examples = new SchemaExamples(readJson(SCHEMA_PATH));
        foreach (self::rendered() as $name => $info) {
            if ('object' === $info['kind']) {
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
            if ('union' !== $info['kind']) {
                continue;
            }
            /** @var list<array{variant: string}> $members */
            $members = unionMembers($name, $info, self::gen());
            /** @var class-string $unionClass */
            $unionClass = self::NAMESPACE.$name;
            foreach ($members as $index => $member) {
                /** @var class-string $variantClass */
                $variantClass = $unionClass.'\\'.$member['variant'];
                yield "{$name}::{$member['variant']}" => [$unionClass, $variantClass, $name, $index];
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
            if ('enum' === $info['kind']) {
                /** @var class-string<\BackedEnum> $enum */
                $enum = self::NAMESPACE.$name;
                yield $name => [$enum, array_column($info['cases'], 0)];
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
            if (!\in_array($info['kind'], ['object', 'union', 'enum'], true)) {
                continue;
            }
            $expected[] = OUTPUT_DIR."/{$name}.php";
            if ('union' === $info['kind']) {
                $expected[] = OUTPUT_DIR."/{$name}/Unknown{$name}.php";
                /** @var list<array{variant: string}> $members */
                $members = unionMembers($name, $info, self::gen());
                foreach ($members as $member) {
                    $expected[] = OUTPUT_DIR."/{$name}/{$member['variant']}.php";
                }
            }
        }
        sort($expected);

        $root = \dirname(__DIR__, 3);
        $actual = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/'.OUTPUT_DIR, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $actual[] = substr($file->getPathname(), \strlen($root) + 1);
            }
        }
        sort($actual);

        $this->assertSame($expected, $actual);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function rendered(): array
    {
        $gen = self::gen();

        return array_intersect_key($gen['model'], array_flip(renderedDefinitions($gen)));
    }

    /**
     * @return array{model: array<string, array<string, mixed>>, direct: list<string>}
     */
    private static function gen(): array
    {
        if (!isset(self::$gen)) {
            $document = readJson(SCHEMA_PATH);
            /** @var array<string, array<string, mixed>> $definitions */
            $definitions = $document['$defs'];
            self::$gen = ['model' => buildModel($definitions), 'direct' => collectDirectReferences($definitions, $document)];
        }

        return self::$gen;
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
