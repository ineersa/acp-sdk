<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tools\Generator\Model;

/**
 * Any value: a fragment the schema does not constrain.
 */
final readonly class MixedType extends Type
{
    public function withNullable(bool $nullable): static
    {
        return $nullable === $this->nullable ? $this : new self($nullable);
    }
}
