<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\JsonRpc;

use Ineersa\AcpSdk\Schema\Error;

/**
 * An error answer: thrown by a handler to answer with its error, thrown into the caller when the peer answers with one.
 */
final class JsonRpcException extends \RuntimeException
{
    public function __construct(
        public readonly Error $error,
    ) {
        parent::__construct($error->message, \is_int($error->code) ? $error->code : $error->code->value);
    }
}
