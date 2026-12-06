<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use PhpCsFixer\Config;
use PhpCsFixer\Finder;
use PhpCsFixer\Runner\Parallel\ParallelConfigFactory;

$fileHeader = <<<'EOF'
    This file is part of ineersa/acp-sdk.

    For the full copyright and license information, please view the LICENSE
    file that was distributed with this source code.
    EOF;

return (new Config())
    ->setParallelConfig(ParallelConfigFactory::detect())
    ->setRules([
        '@Symfony' => true,
        '@Symfony:risky' => true,
        'header_comment' => ['header' => $fileHeader],
        'php_unit_test_case_static_method_calls' => ['call_type' => 'this'],
    ])
    ->setRiskyAllowed(true)
    ->setFinder((new Finder())->in([__DIR__.'/src', __DIR__.'/tests', __DIR__.'/tools'])->append([__FILE__]))
;
