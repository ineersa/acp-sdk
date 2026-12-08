<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\JsonRpc;

use Ineersa\AcpSdk\JsonRpc\ErrorResponse;
use Ineersa\AcpSdk\JsonRpc\Message;
use Ineersa\AcpSdk\JsonRpc\Notification;
use Ineersa\AcpSdk\JsonRpc\Request;
use Ineersa\AcpSdk\JsonRpc\Response;
use Ineersa\AcpSdk\Tests\Support\WireDifferences;
use Ineersa\AcpSdk\Tests\Support\WireFixtures;
use Ineersa\AcpSdk\Tests\Support\WireReading;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The messages of the documentation through the JSON-RPC envelope: each is read as the kind it is, and comes back
 * as it went in, except where tests/Support/WireDifferences.php lists why it does not.
 *
 * @phpstan-import-type Fixture from WireFixtures
 */
final class WireMessageTest extends TestCase
{
    /** The class a message of a role is read as. */
    private const array KINDS = ['request' => Request::class, 'notification' => Notification::class, 'response' => Response::class, 'error response' => ErrorResponse::class];

    /** The messages of the documentation, by role, at the pin the manifest names. */
    private const array MESSAGES = ['error response' => 2, 'notification' => 34, 'request' => 34, 'response' => 30];

    /**
     * @return iterable<string, array{Fixture}>
     */
    #[DataProvider('messages')]
    public static function messages(): iterable
    {
        foreach (WireFixtures::fixtures(['docs']) as $fixture) {
            if (isset(self::KINDS[$fixture['role']])) {
                yield WireFixtures::key($fixture) => [$fixture];
            }
        }
    }

    /** @param Fixture $fixture */
    #[DataProvider('messages')]
    public function testAMessageIsReadAsItsKindAndComesBackAsItWentIn(array $fixture): void
    {
        $reading = WireReading::message($fixture);
        $key = $reading['key'];
        $causes = WireDifferences::message($key);

        $this->assertTrue($reading['accepted'], "{$key} is not read as a message: ".($reading['message'] ?? ''));
        $this->assertSame(self::KINDS[$fixture['role']] ?? null, $reading['class'], "{$key} is read as another kind than {$fixture['role']}.");
        foreach ($causes as $cause) {
            $this->assertTrue(WireDifferences::holds($cause, $reading), "{$key} is listed with a cause it does not show: {$cause}");
        }
        foreach ($reading['differences'] as $difference) {
            $explained = array_filter($causes, static fn (string $cause): bool => WireDifferences::accountsFor($cause, $difference, $reading));
            $this->assertNotSame([], $explained, "{$key} differs where no cause of its explains it: {$difference}");
        }
        if ([] === $causes) {
            $this->assertSame([], $reading['differences'], "{$key} does not come back as it went in.");
        }
    }

    public function testTheMessagesAreTheOnesOfTheDocumentationAtThisPin(): void
    {
        $byRole = array_fill_keys(array_keys(self::KINDS), 0);
        foreach (WireFixtures::fixtures(['docs']) as $fixture) {
            if (isset(self::KINDS[$fixture['role']])) {
                ++$byRole[$fixture['role']];
            }
        }
        ksort($byRole);

        $this->assertSame(self::MESSAGES, $byRole);
    }

    public function testEveryMessageListedWithItsDifferencesIsStillAMessage(): void
    {
        $keys = [];
        foreach (WireFixtures::fixtures(['docs']) as $fixture) {
            if (isset(self::KINDS[$fixture['role']])) {
                $keys[] = WireFixtures::key($fixture);
            }
        }

        $this->assertSame([], array_values(array_diff(WireDifferences::messageKeys(), $keys)), 'a message is listed with its differences and is no longer among the documentation messages.');
    }
}
