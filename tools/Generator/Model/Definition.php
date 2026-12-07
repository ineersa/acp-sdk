<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tools\Generator\Model;

/**
 * One definition of the schema, as the interpreter classifies it.
 */
abstract readonly class Definition
{
    public function __construct(
        public readonly string $name,
        public readonly string $description,
    ) {
    }
}
