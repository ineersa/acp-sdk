<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tools\Generator\Model;

/**
 * One scalar type: `string`, `int`, `bool`, or `number` (an integer or a float).
 */
final readonly class ScalarType extends Type
{
    public function __construct(
        public readonly string $name,
        bool $nullable = false,
    ) {
        parent::__construct($nullable);
    }

    public function withNullable(bool $nullable): static
    {
        return $nullable === $this->nullable ? $this : new self($this->name, $nullable);
    }
}
