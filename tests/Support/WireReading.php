<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Support;

use Ineersa\AcpSdk\JsonRpc\Message;

/**
 * What the SDK makes of a wire fixture: whether it reads, the class it becomes, what differs once it is written
 * back, and whether that is an instance of its definition again.
 *
 * @phpstan-import-type Fixture from WireFixtures
 *
 * @phpstan-type Reading array{key: string, definition: string|null, schema: 'valid'|'invalid'|null, upstream: 'accepts'|'refuses'|'valid'|'invalid'|null, accepted: bool, message: string|null, class: string|null, named: string|null, differences: list<string>, validAgain: bool|null, untaggedFits: bool|null, tagged: bool|null}
 */
final class WireReading
{
    private const string NAMESPACE = 'Ineersa\\AcpSdk\\Schema\\';

    /**
     * A fixture as an instance of the definition its manifest entry names.
     *
     * @param Fixture $fixture
     *
     * @return Reading
     */
    public static function typed(array $fixture, SchemaVerifier $verifier): array
    {
        $reading = self::blank($fixture);
        $payload = WireFixtures::payload($fixture);
        $definition = (string) $fixture['definition'];
        $class = self::NAMESPACE.$definition;
        if (enum_exists($class)) {
            /** @var class-string<\BackedEnum> $enum */
            $enum = $class;

            return self::enumerated($fixture, $enum, $verifier);
        }
        try {
            /** @var \JsonSerializable $value */
            $value = $class::fromArray($payload);
        } catch (\InvalidArgumentException $e) {
            $reading['message'] = $e->getMessage();

            return $reading;
        }
        $written = self::written($value->jsonSerialize());
        $reading['accepted'] = true;
        $reading['class'] = $value::class;
        $reading['named'] = WireVariant::named($definition, $payload, $verifier);
        $reading['untaggedFits'] = WireVariant::fitsUntagged($definition, $payload, $verifier);
        $reading['tagged'] = WireVariant::carriesTag($definition, $payload);
        $reading['differences'] = JsonDiff::between(WireFixtures::asWritten($fixture, $fixture['pointer']), $written);
        $reading['validAgain'] = $verifier->isValid($definition, $written);

        return $reading;
    }

    /**
     * A fixture that is an instance of an enum definition: a scalar, which the generated code reads where it is used,
     * as a case when the enum knows the value and as the value itself when it does not.
     *
     * @param Fixture                   $fixture
     * @param class-string<\BackedEnum> $enum
     *
     * @return Reading
     */
    private static function enumerated(array $fixture, string $enum, SchemaVerifier $verifier): array
    {
        $reading = self::blank($fixture);
        $value = WireFixtures::payload($fixture);
        \assert(\is_int($value) || \is_string($value));
        $case = $enum::tryFrom($value);
        $written = self::written($case->value ?? $value);
        // What the definition knows is read from the vendored schema, apart from what the reading made of the value.
        $schema = $verifier->definitions()->{$fixture['definition']};
        $known = array_map(static fn (\stdClass $member): mixed => $member->const ?? null, (array) ($schema->anyOf ?? $schema->oneOf ?? []));

        $reading['accepted'] = true;
        $reading['class'] = null === $case ? \gettype($value) : $enum;
        $reading['named'] = \in_array($value, $known, true) ? $enum : \gettype($value);
        $reading['differences'] = JsonDiff::between(WireFixtures::asWritten($fixture, $fixture['pointer']), $written);
        $reading['validAgain'] = $verifier->isValid((string) $fixture['definition'], $written);

        return $reading;
    }

    /**
     * A fixture that is a whole message as an instance of the JSON-RPC envelope.
     *
     * @param Fixture $fixture
     *
     * @return Reading
     */
    public static function message(array $fixture): array
    {
        $reading = self::blank($fixture);
        try {
            $message = Message::fromArray(WireFixtures::document($fixture));
        } catch (\InvalidArgumentException $e) {
            $reading['message'] = $e->getMessage();

            return $reading;
        }
        $reading['accepted'] = true;
        $reading['class'] = $message::class;
        $reading['differences'] = JsonDiff::between(WireFixtures::asWritten($fixture), self::written($message->jsonSerialize()));

        return $reading;
    }

    /**
     * What goes on the wire for a serialized value, decoded as the value read was.
     *
     * @param array<mixed>|object|scalar|null $serialized
     */
    private static function written(mixed $serialized): mixed
    {
        return json_decode(json_encode($serialized, \JSON_THROW_ON_ERROR), false, 512, \JSON_THROW_ON_ERROR);
    }

    /**
     * @param Fixture $fixture
     *
     * @return Reading
     */
    private static function blank(array $fixture): array
    {
        return ['key' => WireFixtures::key($fixture), 'definition' => $fixture['definition'], 'schema' => $fixture['schema'], 'upstream' => $fixture['upstream'],
            'accepted' => false, 'message' => null, 'class' => null, 'named' => null, 'differences' => [], 'validAgain' => null, 'untaggedFits' => null, 'tagged' => null];
    }
}
