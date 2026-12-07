<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tools\Generator\Model;

/**
 * The type of a generated enum, by name, with the PHP type of its backing value.
 */
final readonly class EnumType extends Type
{
    public function __construct(
        public readonly string $class,
        public readonly string $backing,
        bool $nullable = false,
    ) {
        parent::__construct($nullable);
    }

    public function withNullable(bool $nullable): static
    {
        return $nullable === $this->nullable ? $this : new self($this->class, $this->backing, $nullable);
    }
}
