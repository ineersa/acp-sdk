<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tools\Generator\Model;

/**
 * Several scalar types at once, such as an integer or a float, or a string or a list of strings.
 */
final readonly class ScalarUnionType extends Type
{
    /**
     * @param list<string> $types     PHP names of the scalar types, or `array` for a list member of the union
     * @param string|null  $itemCheck the validator of the items of an array member, such as `\is_string`
     */
    public function __construct(
        public readonly array $types,
        public readonly ?string $itemCheck,
        bool $nullable = false,
    ) {
        parent::__construct($nullable);
    }

    public function withNullable(bool $nullable): static
    {
        return $nullable === $this->nullable ? $this : new self($this->types, $this->itemCheck, $nullable);
    }
}
