<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tools\Generator\Support;

/**
 * Where the generator reads the schema from, and where it writes its files.
 *
 * @internal
 */
final class Locations
{
    /**
     * The old file spelled this "<root>/tools/.." from tools/; two messages quote a path built from it (a file that is
     * not a JSON object, a directory that cannot be created), so they spell the path as given here.
     */
    public const string PROJECT_DIR = __DIR__.'/../../..';

    public const string SCHEMA_PATH = self::PROJECT_DIR.'/resources/schema/v1/schema.json';

    public const string SOURCE_PATH = self::PROJECT_DIR.'/resources/schema/v1/source.json';

    public const string OUTPUT_DIR = 'src/Schema';

    private function __construct()
    {
    }
}
