<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\Schema;

use PHPUnit\Framework\TestCase;

use function Ineersa\AcpSdk\Tools\readJson;

use const Ineersa\AcpSdk\Tools\SCHEMA_PATH;
use const Ineersa\AcpSdk\Tools\SOURCE_PATH;

/**
 * The vendored schema is a verbatim, traceable copy of an upstream release.
 */
final class VendoredSchemaTest extends TestCase
{
    public function testVendoredFilesMatchRecordedChecksums(): void
    {
        $source = readJson(SOURCE_PATH);

        foreach ($source['files'] as $name => $file) {
            $this->assertSame($file['sha256'], hash_file('sha256', \dirname(SOURCE_PATH).'/'.$name), $name);
        }
    }

    public function testSourceRecordsAnUpstreamRelease(): void
    {
        $source = readJson(SOURCE_PATH);

        $this->assertSame('https://github.com/agentclientprotocol/agent-client-protocol', $source['repository']);
        $this->assertMatchesRegularExpression('/^schema-v1\.\d+\.\d+$/', $source['tag']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $source['commit']);
        $this->assertSame('Apache-2.0', $source['license']);
    }

    public function testVendoredSchemaIsStableV1Draft202012(): void
    {
        $document = readJson(SCHEMA_PATH);

        $this->assertSame('https://json-schema.org/draft/2020-12/schema', $document['$schema']);
        $this->assertArrayHasKey('$defs', $document);
    }
}
