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
 * The failed answer to a request; the id is null when the request cannot be identified.
 */
final class ErrorResponse implements \JsonSerializable
{
    public function __construct(
        public readonly string|int|null $id,
        public readonly Error $error,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return ['jsonrpc' => '2.0', 'id' => $this->id, 'error' => $this->error];
    }
}
