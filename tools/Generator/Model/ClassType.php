<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tools\Generator\Model;

/**
 * The type of a generated class, by name: an object or a union.
 */
abstract readonly class ClassType extends Type
{
    public function __construct(
        public readonly string $class,
        bool $nullable = false,
    ) {
        parent::__construct($nullable);
    }
}
