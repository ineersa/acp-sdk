<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Support;

use Ineersa\AcpSdk\Tools\Generator\Interpret\Interpreter;
use Ineersa\AcpSdk\Tools\Generator\Loader;
use Ineersa\AcpSdk\Tools\Generator\Model;
use Ineersa\AcpSdk\Tools\Generator\Model\UnionDefinition;
use Ineersa\AcpSdk\Tools\Generator\Model\UnionMember;
use Ineersa\AcpSdk\Tools\Generator\Support\Locations;

/**
 * The class a value of a union should become, read from the schema as the generator reads it.
 *
 * A tag selects the member that carries it. A tag that is a string and that no member carries goes to the member
 * that takes any tag, where the union has one. Otherwise, and with no tag or one that is not a string, the members
 * without a tag are tried in their order: the first whose schema the value is an instance of names the class. A
 * value none of them takes names the union's Unknown class.
 */
final class WireVariant
{
    private const string NAMESPACE = 'Ineersa\\AcpSdk\\Schema\\';

    /** @var Model|null the generator's reading of the vendored schema */
    private static ?Model $model = null;

    /**
     * @param array<string, mixed> $payload
     *
     * @return string a class name
     */
    public static function named(string $union, array $payload, SchemaVerifier $verifier): string
    {
        $definition = self::model()->definition($union);
        if (!$definition instanceof UnionDefinition) {
            return self::NAMESPACE.$union;
        }
        $members = self::model()->membersOf($union);
        $unknown = self::NAMESPACE.$union.'\\Unknown'.$union;
        $tag = $payload[$definition->discriminator ?? 'type'] ?? null;
        if (null !== $tag) {
            foreach ($members as $member) {
                if (UnionMember::TAGGED === $member->kind && $tag === $member->tag) {
                    return self::NAMESPACE.$union.'\\'.$member->variant;
                }
            }
            if (\is_string($tag)) {
                foreach ($members as $member) {
                    if (UnionMember::WILDCARD === $member->kind) {
                        return self::NAMESPACE.$union.'\\'.$member->variant;
                    }
                }
            }
        }
        $untagged = self::untagged($union, $members, $payload, $verifier);

        return null === $untagged ? $unknown : self::NAMESPACE.$union.'\\'.$untagged->variant;
    }

    /**
     * Whether the value carries the union's tag: the member that selects the variant is there and is not null.
     *
     * @param array<string, mixed> $payload
     */
    public static function carriesTag(string $union, array $payload): bool
    {
        $definition = self::model()->definition($union);

        return $definition instanceof UnionDefinition && null !== $definition->discriminator
            && null !== ($payload[$definition->discriminator] ?? null);
    }

    /**
     * Whether an untagged member of the union has the value as an instance, whatever tag the value carries.
     *
     * @param array<string, mixed> $payload
     */
    public static function fitsUntagged(string $union, array $payload, SchemaVerifier $verifier): bool
    {
        if (!self::model()->definition($union) instanceof UnionDefinition) {
            return false;
        }

        return null !== self::untagged($union, self::model()->membersOf($union), $payload, $verifier);
    }

    /**
     * The first untagged member, in the union's order, whose schema the value is an instance of.
     *
     * @param list<UnionMember>    $members
     * @param array<string, mixed> $payload
     */
    private static function untagged(string $union, array $members, array $payload, SchemaVerifier $verifier): ?UnionMember
    {
        $document = $verifier->definitions()->{$union};
        if (!$document instanceof \stdClass) {
            return null;
        }
        foreach ($document->{'oneOf'} ?? $document->anyOf ?? [] as $index => $schema) {
            if (isset($members[$index]) && UnionMember::UNTAGGED === $members[$index]->kind && $schema instanceof \stdClass
                && $verifier->isValidSchema($schema, "https://example.test/{$union}/{$index}.json", $payload)) {
                return $members[$index];
            }
        }

        return null;
    }

    private static function model(): Model
    {
        return self::$model ??= (new Interpreter())->interpret((new Loader())->load(Locations::SCHEMA_PATH, Locations::SOURCE_PATH));
    }
}
