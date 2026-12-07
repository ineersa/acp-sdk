<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tools\Generator\Model;

/**
 * One case of an enum: its value on the wire, and the title the schema gives it when it has one.
 */
final readonly class EnumCase
{
    public function __construct(
        public readonly int|string $value,
        public readonly ?string $title,
    ) {
    }
}
