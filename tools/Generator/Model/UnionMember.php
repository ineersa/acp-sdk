<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tools\Generator\Model;

/**
 * One member of a union, as the generator dispatches it.
 *
 * The model keeps a member's alternatives apart, but no renderer reads them yet, as in the old file.
 */
final readonly class UnionMember
{
    public const string TAGGED = 'tagged';

    public const string UNTAGGED = 'untagged';

    public const string WILDCARD = 'wildcard';

    /**
     * @param 'tagged'|'untagged'|'wildcard' $kind         tagged by a const value; untagged, tried when the discriminator is absent or null; or the wildcard that takes every unknown tag
     * @param string|null                    $tag          the const value a tagged member is selected by
     * @param string|null                    $payload      the definition whose properties the member copies in, when it has one
     * @param bool                           $additional   the member keeps the properties the schema does not declare for it
     * @param list<Property>                 $properties   the properties the variant class declares
     * @param list<string>                   $alternatives definitions whose properties are folded in as optional, any one of which makes the member valid
     * @param string                         $variant      the name of the variant class
     */
    public function __construct(
        public readonly string $kind,
        public readonly ?string $tag,
        public readonly ?string $payload,
        public readonly bool $additional,
        public readonly string $description,
        public readonly array $properties,
        public readonly array $alternatives,
        public readonly string $variant,
    ) {
    }
}
