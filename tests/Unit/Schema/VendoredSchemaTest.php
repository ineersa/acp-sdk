<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\Schema;

use Ineersa\AcpSdk\Tools\Generator\Loader;
use Ineersa\AcpSdk\Tools\Generator\Support\Locations;
use PHPUnit\Framework\TestCase;

/**
 * The vendored schema is a verbatim, traceable copy of an upstream release.
 */
final class VendoredSchemaTest extends TestCase
{
    public function testVendoredFilesMatchRecordedChecksums(): void
    {
        $source = Loader::readJson(Locations::SOURCE_PATH);

        foreach ($source['files'] as $name => $file) {
            $this->assertSame($file['sha256'], hash_file('sha256', \dirname(Locations::SOURCE_PATH).'/'.$name), $name);
        }
    }

    public function testSourceRecordsAnUpstreamRelease(): void
    {
        $source = Loader::readJson(Locations::SOURCE_PATH);

        $this->assertSame('https://github.com/agentclientprotocol/agent-client-protocol', $source['repository']);
        $this->assertMatchesRegularExpression('/^schema-v1\.\d+\.\d+$/', $source['tag']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $source['commit']);
        $this->assertSame('Apache-2.0', $source['license']);
    }

    public function testVendoredSchemaIsStableV1Draft202012(): void
    {
        $document = Loader::readJson(Locations::SCHEMA_PATH);

        $this->assertSame('https://json-schema.org/draft/2020-12/schema', $document['$schema']);
        $this->assertArrayHasKey('$defs', $document);
    }
}
