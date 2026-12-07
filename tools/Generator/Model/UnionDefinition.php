<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tools\Generator\Model;

/**
 * A tagged or untagged union of object shapes, each of which becomes a variant class.
 */
final readonly class UnionDefinition extends Definition
{
    /**
     * @param string|null             $discriminator  the property that tells the members apart, when there is one
     * @param array<array-key, mixed> $common         properties every member has, as the schema declares them; each is checked when the members are built
     * @param list<string>            $commonRequired JSON names of the common properties that are required
     * @param array<string, string>   $consts         class constants the schema's x- annotations declare
     * @param array<array-key, mixed> $members        the member schemas as the schema declares them; each is checked when the members are built
     */
    public function __construct(
        string $name,
        string $description,
        public readonly ?string $discriminator,
        public readonly array $common,
        public readonly array $commonRequired,
        public readonly array $consts,
        public readonly array $members,
    ) {
        parent::__construct($name, $description);
    }
}
