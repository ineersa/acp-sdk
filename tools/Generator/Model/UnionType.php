<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tools\Generator\Model;

/**
 * The type of a generated union class, the base of its variant classes.
 */
final readonly class UnionType extends ClassType
{
    public function withNullable(bool $nullable): static
    {
        return $nullable === $this->nullable ? $this : new self($this->class, $nullable);
    }
}
