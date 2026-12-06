<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\JsonRpc;

/**
 * A request the peer has to answer.
 */
final class Request implements \JsonSerializable
{
    /**
     * @param array<string, mixed>|null $params decoded params, null when the message carries none
     */
    public function __construct(
        public readonly string|int|null $id,
        public readonly string $method,
        public readonly ?array $params = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        $params = $this->params ?? [];

        return [
            'jsonrpc' => '2.0',
            'id' => $this->id,
            'method' => $this->method,
            'params' => [] === $params ? new \stdClass() : $params,
        ];
    }
}
