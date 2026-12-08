<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\Tools;

use Ineersa\AcpSdk\Tools\WireFixtures\RustTests;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the reader of the Rust tests reads, on files written for it: a literal a test dispatches by method, borrowed
 * or owned as upstream's two APIs take it, and what is gated to v2, which is never evidence for v1. The definitions
 * are named by each row; nothing of the schema is read here.
 */
final class RustTestsReaderTest extends TestCase
{
    private const array BY_METHOD = ['session/ping' => ['PingRequest', 'PingResponse']];

    private const string FILE = RustTests::CRATE.'/tests/written.rs';

    private string $tree;

    protected function setUp(): void
    {
        $this->tree = sys_get_temp_dir().'/acp-sdk-rust-reader-'.getmypid();
        $this->assertTrue(mkdir($this->tree.'/'.RustTests::CRATE.'/src', 0777, true));
        $this->assertTrue(mkdir($this->tree.'/'.RustTests::CRATE.'/tests', 0777, true));
        $this->assertNotFalse(touch($this->tree.'/'.RustTests::CRATE.'/src/rpc.rs'));
    }

    protected function tearDown(): void
    {
        foreach (['tests/written.rs', 'src/rpc.rs', 'tests', 'src'] as $relative) {
            $path = $this->tree.'/'.RustTests::CRATE.'/'.$relative;
            if (is_dir($path)) {
                rmdir($path);
            } elseif (file_exists($path)) {
                unlink($path);
            }
        }
        rmdir($this->tree.'/'.RustTests::CRATE);
        rmdir($this->tree);
    }

    /**
     * Every statement is on its own line. What comes back is, for each literal read: its definition, the member of
     * the message it is, what the test states of it, its line, and the session it names.
     *
     * @return iterable<string, array{list<string>, list<array{string, string, string, int, string}>}>
     */
    #[DataProvider('dispatched')]
    public static function dispatched(): iterable
    {
        yield 'params, borrowed, written in the call' => [
            ['ClientRequest::from_method_and_params("session/ping", &json!({"sessionId": "a"})).unwrap();'],
            [['PingRequest', 'params', 'accepts', 1, 'a']],
        ];
        yield 'params, borrowed through a variable' => [
            ['let params = json!({"sessionId": "a"});', 'ClientRequest::from_method_and_params("session/ping", &params).unwrap();'],
            [['PingRequest', 'params', 'accepts', 1, 'a']],
        ];
        yield 'result, owned, written in the call' => [
            ['AgentResponse::from_method_and_result("session/ping", json!({"sessionId": "a"})).unwrap_err();'],
            [['PingResponse', 'result', 'refuses', 1, 'a']],
        ];
        yield 'result, owned through a variable' => [
            ['let result = json!({"sessionId": "a"});', 'AgentResponse::from_method_and_result("session/ping", result.clone()).unwrap();'],
            [['PingResponse', 'result', 'accepts', 1, 'a']],
        ];
        yield 'result, owned, its refusal stated as upstream states it' => [
            ['assert!(matches!(', '    AgentResponse::from_method_and_result("session/ping", json!({})),', '    Err(MethodDispatchError::InvalidPayload { .. })', '));'],
            [['PingResponse', 'result', 'refuses', 2, '']],
        ];
    }

    /**
     * @param list<string>                                     $statements
     * @param list<array{string, string, string, int, string}> $expected
     */
    #[DataProvider('dispatched')]
    public function testALiteralDispatchedByMethodIsReadHoweverTheAPITakesIt(array $statements, array $expected): void
    {
        $this->assertSame($expected, $this->read($statements));
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    #[DataProvider('notRead')]
    public static function notRead(): iterable
    {
        yield 'a result borrowed, which upstream\'s API has no place for' => [
            ['AgentResponse::from_method_and_result("session/ping", &json!({})).unwrap_err();'],
            self::FILE.':1: dispatches by a method written out in a form this tool does not read: from_method_and_result("session/ping"',
        ];
        yield 'params owned, which upstream\'s API has no place for' => [
            ['ClientRequest::from_method_and_params("session/ping", json!({})).unwrap_err();'],
            self::FILE.':1: dispatches by a method written out in a form this tool does not read: from_method_and_params("session/ping"',
        ];
        yield 'a variable bound otherwise than as this tool follows it' => [
            ['let mut params = json!({});', 'ClientRequest::from_method_and_params("session/ping", &params).unwrap_err();'],
            self::FILE.':2: dispatches the variable params, which is not bound as this tool follows; read it again.',
        ];
    }

    /**
     * @param list<string> $statements
     */
    #[DataProvider('notRead')]
    public function testACallInAFormThisToolDoesNotReadIsRefusedAndNotLeftOut(array $statements, string $message): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($message);

        $this->read($statements);
    }

    /**
     * The line of every literal read: the ones under v1, and not the ones under v2.
     *
     * @return iterable<string, array{list<string>, list<string>, string}>
     */
    #[DataProvider('versions')]
    public static function versions(): iterable
    {
        yield 'a file gated as a whole' => [
            ['#![cfg(feature = "unstable_protocol_v2")]', '', 'use agent_client_protocol_schema::v2::*;', '', '#[test]', 'fn v2_only() {', '    '.self::literal('b'), '}'],
            [],
            self::FILE." is gated to v2 as a whole: not read.\n",
        ];
        yield 'a function under the gate, between two of v1' => [
            ['#[test]', 'fn before() {', '    '.self::literal('a'), '}', '', '#[cfg(feature = "unstable_protocol_v2")]', '#[test]',
                'fn v2_only() {', '    '.self::literal('b'), '}', '', '#[test]', 'fn after() {', '    '.self::literal('c'), '}'],
            ['a 3', 'c 14'],
            '',
        ];
        yield 'a macro invocation under the gate' => [
            ['fn before() {', '    '.self::literal('a'), '}', '', '#[cfg(feature = "unstable_protocol_v2")]', 'ping_tests!(v2, {', '    '.self::literal('b'), '});',
                '', '#[test]', 'fn after() {', '    '.self::literal('c'), '}'],
            ['a 2', 'c 12'],
            '',
        ];
        yield 'an item of one line under the gate' => [
            ['#[cfg(feature = "unstable_protocol_v2")]', 'pub mod v2_tests;', '#[test]', 'fn after() {', '    '.self::literal('c'), '}'],
            ['c 5'],
            '',
        ];
        yield 'a v2 module' => [
            ['#[test]', 'fn before() {', '    '.self::literal('a'), '}', '', 'mod v2 {', '    '.self::literal('b'), '}', '#[test]', 'fn after() {', '    '.self::literal('c'), '}'],
            ['a 3'],
            '',
        ];
    }

    /**
     * @param list<string> $lines
     * @param list<string> $expected
     */
    #[DataProvider('versions')]
    public function testOnlyWhatIsNotGatedToV2IsRead(array $lines, array $expected, string $output): void
    {
        $this->expectOutputString($output);

        $this->assertSame($expected, array_map(static fn (array $read): string => $read[4].' '.$read[3], $this->read($lines)));
    }

    /**
     * Each with the line where it first names v2.
     *
     * @return iterable<string, array{list<string>, int}>
     */
    #[DataProvider('v2Named')]
    public static function v2Named(): iterable
    {
        yield 'the v2 module imported with no gate' => [
            ['use agent_client_protocol_schema::v2::*;', '#[test]', 'fn after() {', '    '.self::literal('c'), '}'], 1,
        ];
        yield 'the feature named in an attribute of another form' => [
            ['#[cfg(any(feature = "unstable_protocol_v2", test))]', 'fn gated() {', '    '.self::literal('b'), '}'], 1,
        ];
        yield 'the v2 module named on a path with no gate' => [
            ['#[test]', 'fn after() {', '    let v2: crate::v2::PingRequest = serde_json::from_value(json!({})).unwrap();', '}'], 3,
        ];
    }

    /**
     * @param list<string> $lines
     */
    #[DataProvider('v2Named')]
    public function testAFileThatNamesV2WhereNothingSkipsItIsRefusedAndNotReadAsV1(array $lines, int $line): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(self::FILE.":{$line}: names the v2 feature or module where nothing of this tool skips it; read it again.");

        $this->read($lines);
    }

    private static function literal(string $session): string
    {
        return 'let value = serde_json::from_value::<PingRequest>(json!({"sessionId": "'.$session.'"})).unwrap();';
    }

    /**
     * What the reader makes of a file of lines, read as a test file of the crate.
     *
     * @param list<string> $lines
     *
     * @return list<array{string, string, string, int, string}>
     */
    private function read(array $lines): array
    {
        $tests = $this->tree.'/'.RustTests::CRATE.'/tests';
        $this->assertNotFalse(file_put_contents($tests.'/written.rs', implode("\n", $lines)."\n"));
        $read = [];
        foreach (RustTests::entries($this->tree, self::BY_METHOD) as $entry) {
            $read[] = [$entry['definition'], $entry['role'], $entry['upstream'], $entry['source']['line'], json_decode((string) $entry['json'], true)['sessionId'] ?? ''];
        }

        return $read;
    }
}
