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
 * A tag selects the member that carries it. A tag no member carries goes to the wildcard member where the union has
 * one, and otherwise to the union's Unknown class; it is not tried against the untagged members, which is today's
 * rule and is listed as a difference until the union dispatch changes it. With no tag, or a null one, the untagged
 * members are tried in their order: the first whose schema the value is an instance of names the class.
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
            foreach ($members as $member) {
                if (UnionMember::WILDCARD === $member->kind) {
                    return self::NAMESPACE.$union.'\\'.$member->variant;
                }
            }

            return $unknown;
        }
        $untagged = self::untagged($union, $members, $payload, $verifier);

        return null === $untagged ? $unknown : self::NAMESPACE.$union.'\\'.$untagged->variant;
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
