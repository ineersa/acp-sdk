<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Ineersa\AcpSdk\Tools\WireFixtures\WireFixtures;

/*
 * The tool reads the upstream repository at the commit the vendored schema is pinned to. Each source is a class of
 * Ineersa\AcpSdk\Tools\WireFixtures: Docs reads the documentation pages, Scope the scope table of the Node schema
 * tests. WireFixtures is the run: it screens what they found against the vendored schema and writes their fixtures
 * and the generated manifest. The fixtures of the crate's Rust tests are kept by hand, and the run leaves them.
 *
 * The examples are Apache-2.0 work of the Agent Client Protocol contributors. The LICENSE and NOTICE files next to
 * the fixtures say so.
 */

require dirname(__DIR__).'/vendor/autoload.php';

/** @var list<string> $argv */
$argv = $_SERVER['argv'];

exit((new WireFixtures())->main($argv));
