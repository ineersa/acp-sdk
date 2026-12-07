<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tools\Generator\Model;

/**
 * The type of a property, a list item or a map value.
 */
abstract readonly class Type
{
    public function __construct(
        public readonly bool $nullable = false,
    ) {
    }

    /**
     * This type, nullable or not.
     */
    abstract public function withNullable(bool $nullable): static;
}
