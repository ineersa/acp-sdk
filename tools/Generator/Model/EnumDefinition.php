<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tools\Generator\Model;

/**
 * An enum of constant values. An open enum also accepts a value outside its cases.
 */
final readonly class EnumDefinition extends Definition
{
    /**
     * @param string         $backing `string` or `int`
     * @param list<EnumCase> $cases
     */
    public function __construct(
        string $name,
        string $description,
        public readonly string $backing,
        public readonly bool $open,
        public readonly array $cases,
    ) {
        parent::__construct($name, $description);
    }
}
