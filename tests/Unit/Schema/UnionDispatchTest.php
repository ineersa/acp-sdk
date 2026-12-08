<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\Schema;

use Ineersa\AcpSdk\Schema\AuthMethod;
use Ineersa\AcpSdk\Schema\AuthMethod\Agent;
use Ineersa\AcpSdk\Schema\CreateElicitationRequest;
use Ineersa\AcpSdk\Schema\CreateElicitationRequest\Form;
use Ineersa\AcpSdk\Schema\CreateElicitationRequest\Other;
use Ineersa\AcpSdk\Schema\CreateElicitationRequest\Url;
use Ineersa\AcpSdk\Schema\MultiSelectItems;
use Ineersa\AcpSdk\Schema\MultiSelectItems\Titled;
use Ineersa\AcpSdk\Schema\SetSessionConfigOptionRequest;
use Ineersa\AcpSdk\Schema\SetSessionConfigOptionRequest\UnknownSetSessionConfigOptionRequest;
use Ineersa\AcpSdk\Schema\StateUpdate;
use Ineersa\AcpSdk\Schema\StateUpdate\Idle;
use Ineersa\AcpSdk\Schema\StateUpdate\UnknownStateUpdate;
use Ineersa\AcpSdk\Tests\Unit\Schema\Support\SchemaExamples;
use Ineersa\AcpSdk\Tools\Generator\Interpret\Interpreter;
use Ineersa\AcpSdk\Tools\Generator\Loader;
use Ineersa\AcpSdk\Tools\Generator\Model;
use Ineersa\AcpSdk\Tools\Generator\Model\UnionDefinition;
use Ineersa\AcpSdk\Tools\Generator\Model\UnionMember;
use Ineersa\AcpSdk\Tools\Generator\Support\Locations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * How a union with a tag chooses its variant, on the vendored schema.
 *
 * A tag a variant knows selects it, and its refusal is the union's. A tag that is a string and that no variant knows
 * goes to the variant that takes any tag, when the union has one, and its refusal is the union's too. Otherwise the
 * variants without a tag are tried in the order of the schema, each by its own reading; a value none of them takes is
 * kept as it came.
 *
 * The unions of each kind are read from the generator's model, and their sets are pinned, so that a row cannot move to
 * another kind unnoticed.
 */
final class UnionDispatchTest extends TestCase
{
    private const string CHECK = 'At least one of the alternatives folded in must hold';

    private const string NAMESPACE = 'Ineersa\\AcpSdk\\Schema\\';

    private const string UNKNOWN_TAG = 'something_new';

    private static Model $model;

    private static SchemaExamples $examples;

    /**
     * A tag that is a string and that no variant knows, on an example of every member of a union that has a variant
     * taking any tag, or no variant without a tag: that variant, or a value kept as it came.
     *
     * @param array<string, mixed> $example
     */
    #[DataProvider('examplesWithAnUnknownTag')]
    public function testATagNoVariantKnowsGoesToTheVariantThatTakesAnyTagOrIsKept(string $union, int $index, string $variant, array $example): void
    {
        $wildcards = self::ofKind(self::members($union), UnionMember::WILDCARD);
        $example[self::discriminator($union)] = self::UNKNOWN_TAG;
        /** @var class-string $expected */
        $expected = [] !== $wildcards ? self::NAMESPACE.$union.'\\'.$wildcards[0]->variant : self::NAMESPACE.$union.'\\Unknown'.$union;

        $value = self::read($union, $example);

        $this->assertInstanceOf($expected, $value, "{$union} member {$index} ({$variant}) with a tag no variant knows");
    }

    /**
     * Where the union has a variant without a tag and none that takes any tag, a value with a tag no variant knows is
     * read by that variant. The variant declares no tag, so the tag is not written back.
     */
    #[DataProvider('unionsWithAVariantWithoutTag')]
    public function testATagNoVariantKnowsIsReadByTheVariantWithoutATagAndIsNotWrittenBack(string $union): void
    {
        $untagged = self::ofKind(self::members($union), UnionMember::UNTAGGED);
        $data = self::exampleOf($union, UnionMember::UNTAGGED);
        $data[self::discriminator($union)] = self::UNKNOWN_TAG;

        $value = self::read($union, $data);

        /** @var class-string $variant */
        $variant = self::NAMESPACE.$union.'\\'.$untagged[0]->variant;
        $this->assertInstanceOf($variant, $value);
        $written = $value->jsonSerialize();
        $this->assertIsArray($written);
        $this->assertArrayNotHasKey(self::discriminator($union), $written);
    }

    /**
     * The variant without a tag reads the value by its own rules: one it cannot read is kept as it came, tag included.
     */
    public function testAValueTheVariantWithoutATagCannotReadIsKeptAsItCame(): void
    {
        $data = ['sessionId' => 'sess_1', 'configId' => 'opt_1', 'type' => self::UNKNOWN_TAG, 'value' => 42];

        $value = SetSessionConfigOptionRequest::fromArray($data);

        $this->assertInstanceOf(UnknownSetSessionConfigOptionRequest::class, $value);
        $this->assertSame($data, $value->jsonSerialize());
    }

    /**
     * A tag that is not a string is no variant's: it is left to the variants without a tag, as a missing tag is.
     */
    public function testATagThatIsNotAStringIsLeftToTheVariantsWithoutATag(): void
    {
        $this->assertInstanceOf(Agent::class, AuthMethod::fromArray(['type' => 42, 'id' => 'agent_1', 'name' => 'Agent']));

        $titled = self::exampleOf('MultiSelectItems', UnionMember::UNTAGGED);
        $titled['type'] = 42;
        $this->assertInstanceOf(Titled::class, MultiSelectItems::fromArray($titled));

        // and on a union that has no variant without a tag, the value is kept as it came
        $state = ['state' => 42, 'futureField' => true];
        $update = StateUpdate::fromArray($state);
        $this->assertInstanceOf(UnknownStateUpdate::class, $update);
        $this->assertSame($state, $update->jsonSerialize());
    }

    /**
     * An elicitation is tied to a session or to a request: the members of at least one of the shapes folded into a
     * mode must be there, in a mode a variant knows as in one no variant knows.
     */
    #[DataProvider('elicitationModes')]
    public function testAnElicitationWithoutAScopeIsRefused(string $mode, string $context): void
    {
        $data = self::elicitation($mode);
        unset($data['sessionId'], $data['requestId'], $data['toolCallId']);

        $this->assertRefused($data, "{$context} needs a sessionId or a requestId.");
    }

    /**
     * Either member makes the scope: a sessionId, or a requestId as a string, as a number, or as the null the peer
     * wrote, which is a member that is there.
     */
    public function testEitherMemberMakesTheScope(): void
    {
        $schema = self::examples()->objectExample('ElicitationSchema');
        foreach ([['sessionId' => 'sess_1'], ['requestId' => 'req_1'], ['requestId' => 7], ['requestId' => null]] as $scope) {
            $form = ['mode' => 'form', 'message' => 'm', 'requestedSchema' => $schema, ...$scope];
            $url = ['mode' => 'url', 'message' => 'm', 'elicitationId' => 'el_1', 'url' => 'https://example.test/', ...$scope];
            $this->assertInstanceOf(Form::class, CreateElicitationRequest::fromArray($form), 'form '.(string) json_encode($scope));
            $this->assertInstanceOf(Url::class, CreateElicitationRequest::fromArray($url), 'url '.(string) json_encode($scope));
        }
    }

    /**
     * A scope member of the wrong kind is refused by its own reading.
     */
    public function testAScopeMemberOfTheWrongKindIsRefused(): void
    {
        $data = self::elicitation('form');
        unset($data['requestId'], $data['toolCallId']);
        $data['sessionId'] = 42;

        $this->assertRefused($data, 'Form.sessionId must be a string.');
    }

    /**
     * A mode no variant knows is the open variant's to read, and its refusal is the union's: the value is no longer
     * kept as it came.
     */
    public function testAModeNoVariantKnowsThatTheOpenVariantCannotReadIsRefused(): void
    {
        $this->assertRefused(['mode' => 'future_mode'], 'CreateElicitationRequest.message is required.');
        $this->assertRefused(['mode' => 'future_mode', 'message' => 'm'], 'CreateElicitationRequest needs a sessionId or a requestId.');
    }

    public function testAModeNoVariantKnowsWithAScopeIsTheOpenVariant(): void
    {
        $request = CreateElicitationRequest::fromArray(['mode' => 'future_mode', 'message' => 'm', 'sessionId' => 'sess_1', 'futureOption' => true]);

        $this->assertInstanceOf(Other::class, $request);
        $this->assertSame(['futureOption' => true], $request->additional);
    }

    /**
     * The unions of each kind, as the vendored schema holds them.
     */
    public function testTheUnionsOfEachKindAreTheOnesPinned(): void
    {
        $kinds = ['wildcard' => [], 'untagged' => [], 'neither' => []];
        foreach (self::taggedUnions() as $union) {
            $members = self::members($union);
            if ([] !== self::ofKind($members, UnionMember::WILDCARD)) {
                $kinds['wildcard'][] = $union;
            } elseif ([] !== self::ofKind($members, UnionMember::UNTAGGED)) {
                $kinds['untagged'][] = $union;
            } else {
                $kinds['neither'][] = $union;
            }
        }

        // as sets: the model lists definitions in the order of their first reference, an order nothing rests on
        $sorted = static function (array $names): array {
            sort($names);

            return $names;
        };
        $this->assertSame(['CreateElicitationRequest', 'CreateElicitationResponse', 'ElicitationPropertySchema', 'MultiSelectItems', 'StateUpdate'], $sorted($kinds['wildcard']));
        $this->assertSame(['AuthMethod', 'McpServer', 'SetSessionConfigOptionRequest'], $sorted($kinds['untagged']));
        $this->assertSame(['ContentBlock', 'PlanUpdateContent', 'RequestPermissionOutcome', 'SessionConfigOption', 'SessionUpdate', 'ToolCallContent'], $sorted($kinds['neither']));
    }

    /**
     * The docblock of a union says what its member taking any tag does: it reads the value, and its refusal is the
     * union's. A union without such a member keeps saying that data matching no variant is kept verbatim.
     */
    public function testTheDocOfAUnionSaysWhatItsMemberTakingAnyTagDoes(): void
    {
        $claims = "and its refusal is the union's";
        $keeps = 'matching no variant is kept verbatim';
        $with = [];
        $without = [];
        foreach (self::taggedUnions() as $union) {
            /** @var class-string $class */
            $class = self::NAMESPACE.$union;
            $doc = (new \ReflectionClass($class))->getDocComment();
            $this->assertIsString($doc, $union);
            if ([] !== self::ofKind(self::members($union), UnionMember::WILDCARD)) {
                $with[] = $union;
                $this->assertStringContainsString($claims, $doc, $union);
                $this->assertStringNotContainsString($keeps, $doc, $union);
            } else {
                $without[] = $union;
                $this->assertStringContainsString($keeps, $doc, $union);
                $this->assertStringNotContainsString($claims, $doc, $union);
            }
        }

        sort($with);
        $this->assertSame(['CreateElicitationRequest', 'CreateElicitationResponse', 'ElicitationPropertySchema', 'MultiSelectItems', 'StateUpdate'], $with);
        $this->assertCount(9, $without);
    }

    public function testAClassWithoutAlternativesCarriesNoSuchCheck(): void
    {
        // the check belongs to the three elicitation variants alone: a class that folds in no alternative, and a class
        // whose alternatives all always hold, has neither the sentence nor the code
        $carrying = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(Locations::PROJECT_DIR.'/src/Schema'));
        foreach ($files as $file) {
            if ('php' === $file->getExtension() && str_contains((string) file_get_contents($file->getPathname()), self::CHECK)) {
                $carrying[] = str_replace(Locations::PROJECT_DIR.'/', '', $file->getPathname());
            }
        }
        sort($carrying);
        $this->assertSame([
            'src/Schema/CreateElicitationRequest/Form.php',
            'src/Schema/CreateElicitationRequest/Other.php',
            'src/Schema/CreateElicitationRequest/Url.php',
        ], $carrying);
    }

    public function testAnAlternativeThatRequiresNothingMakesEveryObjectValid(): void
    {
        // the idle state update folds in eight alternatives, and its "none" one requires nothing: so an object with no
        // stop reason is a valid one, and the variant carries no check
        $this->assertInstanceOf(Idle::class, $idle = StateUpdate::fromArray(['state' => 'idle']));
        $this->assertNull($idle->stopReason);
        $this->assertStringNotContainsString(self::CHECK, (string) file_get_contents(Locations::PROJECT_DIR.'/src/Schema/StateUpdate/Idle.php'));
    }

    /**
     * An example of every member of every union with a tag, except of a union that has a variant without a tag and
     * none that takes any tag: those have their own rows.
     *
     * @return iterable<string, array{string, int, string, array<string, mixed>}>
     */
    public static function examplesWithAnUnknownTag(): iterable
    {
        foreach (self::taggedUnions() as $union) {
            $members = self::members($union);
            if ([] === self::ofKind($members, UnionMember::WILDCARD) && [] !== self::ofKind($members, UnionMember::UNTAGGED)) {
                continue;
            }
            foreach ($members as $index => $member) {
                yield "{$union} member {$index} ({$member->variant})" => [$union, $index, $member->variant, self::examples()->unionMemberExample($union, $index)];
            }
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unionsWithAVariantWithoutTag(): iterable
    {
        foreach (self::taggedUnions() as $union) {
            $members = self::members($union);
            if ([] === self::ofKind($members, UnionMember::WILDCARD) && [] !== self::ofKind($members, UnionMember::UNTAGGED)) {
                yield $union => [$union];
            }
        }
    }

    /**
     * @return iterable<string, array{string, string}> the mode, and the context its refusal names
     */
    public static function elicitationModes(): iterable
    {
        yield 'a mode a variant knows, form' => ['form', 'Form'];
        yield 'a mode a variant knows, url' => ['url', 'Url'];
        yield 'a mode no variant knows' => ['future_mode', 'CreateElicitationRequest'];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function assertRefused(array $data, string $message): void
    {
        try {
            $value = CreateElicitationRequest::fromArray($data);
        } catch (\InvalidArgumentException $e) {
            $this->assertSame($message, $e->getMessage(), (string) json_encode($data));

            return;
        }

        $this->fail((string) json_encode($data).' was read as '.$value::class.'.');
    }

    /**
     * @param list<UnionMember> $members
     *
     * @return list<UnionMember>
     */
    private static function ofKind(array $members, string $kind): array
    {
        return array_values(array_filter($members, static fn (UnionMember $m): bool => $kind === $m->kind));
    }

    /**
     * A valid example of the first member of the union that is of the given kind.
     *
     * @return array<string, mixed>
     */
    private static function exampleOf(string $union, string $kind): array
    {
        foreach (self::members($union) as $index => $member) {
            if ($kind === $member->kind) {
                return self::examples()->unionMemberExample($union, $index);
            }
        }

        throw new \LogicException("{$union} has no member of the kind {$kind}.");
    }

    /**
     * A valid example of the elicitation member of the given mode, in that mode.
     *
     * @return array<string, mixed>
     */
    private static function elicitation(string $mode): array
    {
        foreach (self::members('CreateElicitationRequest') as $index => $member) {
            if ($mode === $member->tag || ('future_mode' === $mode && UnionMember::WILDCARD === $member->kind)) {
                $example = self::examples()->unionMemberExample('CreateElicitationRequest', $index);
                $example['mode'] = $mode;

                return $example;
            }
        }

        throw new \LogicException("CreateElicitationRequest has no member for mode {$mode}.");
    }

    /**
     * Reads the data as the union does.
     *
     * @param array<string, mixed> $data
     */
    private static function read(string $union, array $data): \JsonSerializable
    {
        /** @var class-string $class */
        $class = self::NAMESPACE.$union;

        /* @var \JsonSerializable */
        return $class::fromArray($data);
    }

    /**
     * @return list<UnionMember>
     */
    private static function members(string $union): array
    {
        return self::model()->membersOf($union);
    }

    private static function discriminator(string $union): string
    {
        $definition = self::model()->definition($union);
        \assert($definition instanceof UnionDefinition);

        return $definition->discriminator ?? throw new \LogicException("{$union} has no tag.");
    }

    /**
     * @return list<string>
     */
    private static function taggedUnions(): array
    {
        $unions = [];
        foreach (self::model()->rendered() as $name) {
            $definition = self::model()->definition($name);
            if ($definition instanceof UnionDefinition && null !== $definition->discriminator) {
                $unions[] = $name;
            }
        }

        return $unions;
    }

    private static function model(): Model
    {
        return self::$model ??= (new Interpreter())->interpret((new Loader())->load(Locations::SCHEMA_PATH, Locations::SOURCE_PATH));
    }

    private static function examples(): SchemaExamples
    {
        return self::$examples ??= new SchemaExamples(Loader::readJson(Locations::SCHEMA_PATH));
    }
}
