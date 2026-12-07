<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tools\Generator\Model;

/**
 * An object. An object whose shape depends on one of several alternatives carries them as well:
 * their properties are folded into its own as optional ones.
 */
final readonly class ObjectDefinition extends Definition
{
    /**
     * @param array<array-key, mixed>      $schema        the properties as the schema declares them, by JSON name; each is checked when the properties are built
     * @param list<string>                 $required      JSON names of the required properties
     * @param array<string, string>        $consts        class constants the schema's x- annotations declare
     * @param string|null                  $discriminator the property that tells the alternatives apart, when there is one
     * @param array<array-key, mixed>|null $alternatives  the alternative shapes as the schema declares them, or null when the object has none; each is checked when the properties are built
     */
    public function __construct(
        string $name,
        string $description,
        public readonly array $schema,
        public readonly array $required,
        public readonly array $consts,
        public readonly ?string $discriminator,
        public readonly ?array $alternatives,
    ) {
        parent::__construct($name, $description);
    }
}
