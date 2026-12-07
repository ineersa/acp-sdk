<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Ineersa\AcpSdk\Tools\Generator\SchemaGenerator;

/*
 * The generator works in stages, each a class of Ineersa\AcpSdk\Tools\Generator: the Loader reads the schema into a
 * Document, the Interpreter classifies the document into a Model (Generator\Model), the Renderer turns the model into
 * the content of the files, and the Writer writes them or checks that the files on disk are those very files.
 */

require dirname(__DIR__).'/vendor/autoload.php';

/** @var list<string> $argv */
$argv = $_SERVER['argv'];

exit((new SchemaGenerator())->main($argv));
