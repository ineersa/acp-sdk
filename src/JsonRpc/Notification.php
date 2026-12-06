<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\JsonRpc;

/**
 * A message the peer never answers.
 */
final class Notification implements \JsonSerializable
{
    /**
     * @param array<string, mixed>|null $params decoded params, null when the message carries none
     */
    public function __construct(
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
            'method' => $this->method,
            'params' => [] === $params ? new \stdClass() : $params,
        ];
    }
}
