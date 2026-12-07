<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tools\Generator\Render;

use Ineersa\AcpSdk\Tools\Generator\Model\EnumDefinition;
use Ineersa\AcpSdk\Tools\Generator\Model\Names;
use Ineersa\AcpSdk\Tools\Generator\Support\Assert;
use Ineersa\AcpSdk\Tools\Generator\Support\Text;

/**
 * Renders an enum definition.
 *
 * @internal
 */
final class EnumRenderer
{
    public static function render(string $name, EnumDefinition $enum, string $tag): string
    {
        $description = $enum->description;
        $doc = [];
        if ('' !== $description) {
            $doc[] = Text::summaryLine(Text::collapse($description));
        }
        if ($enum->open) {
            $doc[] = '';
            $doc[] = 'Open set: values outside this enum are kept as raw '.('int' === $enum->backing ? 'integers' : 'strings')." at the use site (`{$name}|{$enum->backing}`).";
        }
        $doc[] = '';
        $doc[] = \sprintf(Renderer::NOTICE, $tag);

        $cases = [];
        $seen = [];
        foreach ($enum->cases as $case) {
            $caseName = Names::pascal($case->title ?? (string) $case->value);
            if (isset($seen[$caseName])) {
                Assert::fail("enum {$name}", "duplicate case {$caseName}");
            }
            $seen[$caseName] = true;
            $cases[] = 'case '.$caseName.' = '.var_export($case->value, true).';';
        }

        return Text::docblock($doc)."\nenum {$name}: {$enum->backing}\n{\n".Text::indent(implode("\n", $cases))."\n}\n";
    }

    private function __construct()
    {
    }
}
