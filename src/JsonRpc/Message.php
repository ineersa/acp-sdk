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
 * Builds the message described by one decoded JSON-RPC 2.0 object.
 */
final class Message
{
    /**
     * A request carries an id, null included, and is answered with it; a request without an id is a notification.
     *
     * @param array<string, mixed> $data a decoded JSON-RPC 2.0 message
     *
     * @throws \InvalidArgumentException when the data is not a valid message
     */
    public static function fromArray(array $data): Request|Notification|Response|ErrorResponse
    {
        if ('2.0' !== ($data['jsonrpc'] ?? null)) {
            throw new \InvalidArgumentException('jsonrpc must be "2.0".');
        }

        $id = $data['id'] ?? null;
        if (\is_float($id) && floor($id) === $id && \PHP_INT_MIN <= $id && $id <= \PHP_INT_MAX) {
            $id = (int) $id; // An integral number such as 1.0 is an integer id.
        }

        if (null !== $id && !\is_int($id) && !\is_string($id)) {
            throw new \InvalidArgumentException('id must be a string or an integer.');
        }

        $method = $data['method'] ?? null;
        if (null !== $method) {
            if (!\is_string($method)) {
                throw new \InvalidArgumentException('method must be a string.');
            }

            $params = $data['params'] ?? null;
            if (null !== $params && !\is_array($params)) {
                throw new \InvalidArgumentException('params must be an object.');
            }

            return \array_key_exists('id', $data) ? new Request($id, $method, $params) : new Notification($method, $params);
        }

        if (\array_key_exists('result', $data)) {
            if (!\array_key_exists('id', $data)) {
                throw new \InvalidArgumentException('A successful response requires an id.');
            }

            if (\array_key_exists('error', $data)) {
                throw new \InvalidArgumentException('result and error are mutually exclusive.');
            }

            return new Response($id, $data['result']);
        }

        // The id of an error response may be null: it is null when the request could not be identified.
        $error = $data['error'] ?? null;
        if (!\is_array($error)) {
            throw new \InvalidArgumentException('error must be an object.');
        }

        try {
            return new ErrorResponse($id, Error::fromArray($error));
        } catch (\InvalidArgumentException $exception) {
            throw new \InvalidArgumentException('error: '.$exception->getMessage(), 0, $exception);
        }
    }
}
