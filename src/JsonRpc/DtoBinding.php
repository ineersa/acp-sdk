<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\JsonRpc;

use Amp\Cancellation;
use Amp\Future;
use Ineersa\AcpSdk\Schema\Error;
use Ineersa\AcpSdk\Schema\ErrorCode;

/**
 * Binds the DTOs of a protocol to the messages of a connection: the handlers registered on the connection answer
 * with what a method returns for the DTO the params build, and the typed calls send requests and notifications
 * built from DTOs.
 *
 * @internal used by the typed connections of the agent and of the client
 */
final class DtoBinding
{
    /**
     * Answers a request with what the handler returns for the request the params build.
     *
     * @template TRequest of object
     *
     * @param callable(array<string, mixed>): TRequest $build
     * @param callable(TRequest): \JsonSerializable    $handler
     *
     * @return callable(array<string, mixed>, Cancellation): array<string, mixed>
     */
    public static function answer(callable $build, callable $handler): callable
    {
        return static function (array $params) use ($build, $handler): array {
            return self::payload($handler(self::build($build, $params)));
        };
    }

    /**
     * Answers a request with what the handler returns for the request the params build, handing it the cancellation too.
     *
     * @template TRequest of object
     *
     * @param callable(array<string, mixed>): TRequest            $build
     * @param callable(TRequest, Cancellation): \JsonSerializable $handler
     *
     * @return callable(array<string, mixed>, Cancellation): array<string, mixed>
     */
    public static function answerCancellable(callable $build, callable $handler): callable
    {
        return static function (array $params, Cancellation $cancellation) use ($build, $handler): array {
            return self::payload($handler(self::build($build, $params), $cancellation));
        };
    }

    /**
     * Hands a notification to the handler; a notification is never answered.
     *
     * @template TNotification of object
     *
     * @param callable(array<string, mixed>): TNotification $build
     * @param callable(TNotification): void                 $handler
     *
     * @return callable(array<string, mixed>, Cancellation): array<string, mixed>
     */
    public static function answerNotification(callable $build, callable $handler): callable
    {
        return static function (array $params) use ($build, $handler): array {
            $handler(self::build($build, $params));

            return [];
        };
    }

    /**
     * Sends a request built from a DTO and builds the typed response from the result.
     *
     * @template TResponse of object
     *
     * @param callable(array<string, mixed>): TResponse $build
     * @param ?Cancellation                             $cancellation requested, it sends $/cancel_request to the peer
     *                                                                and fails the future with a CancelledException
     *
     * @return Future<TResponse>
     */
    public static function request(
        Connection $connection,
        string $method,
        \JsonSerializable $request,
        callable $build,
        ?Cancellation $cancellation = null,
    ): Future {
        return $connection
            ->sendRequest($method, self::payload($request), $cancellation)
            ->map(static function (mixed $result) use ($method, $build): object {
                // An empty result is read as an empty object: on the wire, {} and [] cannot be told apart there.
                if (!\is_array($result) || ([] !== $result && array_is_list($result))) {
                    throw new \InvalidArgumentException("The result of {$method} must be an object.");
                }

                return $build($result);
            });
    }

    /**
     * Sends a notification built from a DTO.
     */
    public static function notify(Connection $connection, string $method, \JsonSerializable $notification): void
    {
        $connection->sendNotification($method, self::payload($notification));
    }

    /**
     * Builds a DTO from the params of a message, or throws the error to answer with.
     *
     * Also for a handler of the typed connections that binds a method its own way.
     *
     * @template T of object
     *
     * @param callable(array<string, mixed>): T $build
     * @param array<string, mixed>              $data
     *
     * @return T
     */
    public static function build(callable $build, array $data): object
    {
        try {
            return $build($data);
        } catch (\InvalidArgumentException $exception) {
            throw new JsonRpcException(new Error(ErrorCode::InvalidParams, 'Invalid params', $exception->getMessage()));
        }
    }

    /**
     * The message as it goes on the wire.
     *
     * @return array<string, mixed>
     */
    public static function payload(\JsonSerializable $message): array
    {
        /** @var array<string, mixed>|\stdClass $data */
        $data = $message->jsonSerialize();

        return (array) $data;
    }
}
