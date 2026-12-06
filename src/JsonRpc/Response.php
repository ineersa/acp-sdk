<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\JsonRpc;

/**
 * The successful answer to a request.
 */
final class Response implements \JsonSerializable
{
    public function __construct(
        public readonly string|int|null $id,
        public readonly mixed $result,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $this->id,
            'result' => [] === $this->result ? new \stdClass() : $this->result,
        ];
    }
}
