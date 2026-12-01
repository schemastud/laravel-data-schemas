<?php

namespace Schemastud\DataSchemas\Tests;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Schemastud\DataSchemas\Generators\JsonSchemaGenerator;
use Schemastud\DataSchemas\Migration\AcceptanceGate;
use Schemastud\DataSchemas\Tests\Fixtures\LiteralCollectionData;
use Schemastud\DataSchemas\Tests\Fixtures\LiteralTypeData;

require_once __DIR__.'/Fixtures/LiteralTypeData.php';

/**
 * The PHP literal types `false` and `true` project as a boolean pinned by `const`, alone or as one
 * arm of a union. They used to fall through mapBuiltin()'s default to `string`, so a
 * `string|false|null` property could never accept its `false` sentinel.
 *
 * `mixed` is deliberately NOT changed here: it keeps projecting as `[string, null]`. Untyped `mixed`
 * would widen 40 Data properties across the fleet (config-sections ticket 13, cs13ds measure), so the
 * last test locks the current projection until that is decided on its own.
 */
class LiteralAndMixedTypeTest extends TestCase
{
    private function properties(string $mode = 'collapsed'): array
    {
        return (new JsonSchemaGenerator)->schemaMode($mode)->generate(new ReflectionClass(LiteralTypeData::class))['properties'];
    }

    public function test_a_lone_false_is_a_boolean_pinned_to_false(): void
    {
        $off = $this->properties()['off'];

        $this->assertSame('boolean', $off['type']);
        $this->assertFalse($off['const']);
    }

    public function test_a_lone_true_is_a_boolean_pinned_to_true(): void
    {
        $on = $this->properties()['on'];

        $this->assertSame('boolean', $on['type']);
        $this->assertTrue($on['const']);
    }

    public function test_a_union_with_false_lists_each_arm(): void
    {
        $properties = $this->properties();

        $this->assertSame(
            [['type' => 'string'], ['type' => 'boolean', 'const' => false], ['type' => 'null']],
            $properties['sentinel']['anyOf'],
        );
        $this->assertArrayNotHasKey('type', $properties['sentinel']);
        $this->assertSame(
            [['type' => 'string'], ['type' => 'boolean', 'const' => false]],
            $properties['sentinelRequired']['anyOf'],
        );
    }

    public function test_a_nullable_false_keeps_its_const_and_admits_null(): void
    {
        $this->assertSame(
            [['type' => 'boolean', 'const' => false], ['type' => 'null']],
            $this->properties()['offOrNull']['anyOf'],
        );
    }

    public function test_the_gate_accepts_false_a_string_and_null_and_refuses_true(): void
    {
        $schema = (new JsonSchemaGenerator)->generate(new ReflectionClass(LiteralTypeData::class));
        $gate = new AcceptanceGate;
        $base = ['off' => false, 'on' => true, 'sentinel' => null, 'sentinelRequired' => 'x', 'offOrNull' => null, 'flag' => true, 'anything' => null];

        foreach ([false, 'x', null] as $value) {
            $this->assertTrue($gate->accepts(['sentinel' => $value] + $base, $schema), 'sentinel accepts '.var_export($value, true));
        }
        $this->assertFalse($gate->accepts(['sentinel' => true] + $base, $schema), 'sentinel refuses true');
        $this->assertFalse($gate->accepts(['off' => true] + $base, $schema), 'a lone false refuses true');
        $this->assertFalse($gate->accepts(['on' => false] + $base, $schema), 'a lone true refuses false');
        $this->assertTrue($gate->accepts(['offOrNull' => false] + $base, $schema), 'a nullable false accepts false');
        $this->assertFalse($gate->accepts(['offOrNull' => true] + $base, $schema), 'a nullable false refuses true');
    }

    public function test_strict_mode_keeps_the_const_when_it_makes_an_optional_literal_nullable(): void
    {
        $properties = $this->properties('llm_strict');

        $this->assertSame(
            [['type' => 'string'], ['type' => 'boolean', 'const' => false], ['type' => 'null']],
            $properties['sentinel']['anyOf'],
        );
        $this->assertSame('boolean', $properties['off']['type']);
        $this->assertFalse($properties['off']['const']);

        // An optional lone literal is made nullable for the strict provider. Widening its `type` to
        // [boolean, null] beside `const: false` would still refuse null, so null becomes its own arm.
        $this->assertSame(
            [['type' => 'boolean', 'const' => false], ['type' => 'null']],
            $properties['offOptional']['anyOf'],
        );
    }

    public function test_a_data_collection_union_with_false_keeps_both_arms(): void
    {
        $properties = (new JsonSchemaGenerator)->generate(new ReflectionClass(LiteralCollectionData::class))['properties'];

        foreach (['items' => false, 'itemsOrNull' => true] as $name => $nullable) {
            $arms = $properties[$name]['anyOf'];

            $this->assertCount($nullable ? 3 : 2, $arms, $name);
            $this->assertSame(['type' => 'boolean', 'const' => false], $arms[0], $name);
            $this->assertSame('array', $arms[1]['type'], $name);
            $this->assertArrayHasKey('$ref', $arms[1]['items'], $name);
            if ($nullable) {
                $this->assertSame(['type' => 'null'], $arms[2], $name);
            }
        }
    }

    public function test_the_gate_accepts_an_item_list_or_false_for_a_data_collection_union(): void
    {
        $schema = (new JsonSchemaGenerator)->generate(new ReflectionClass(LiteralCollectionData::class));
        $gate = new AcceptanceGate;
        $list = [['name' => 'a'], ['name' => 'b']];
        $base = ['items' => $list, 'itemsOrNull' => $list];

        foreach (['items', 'itemsOrNull'] as $name) {
            $this->assertTrue($gate->accepts([$name => $list] + $base, $schema), "$name accepts an item list");
            $this->assertTrue($gate->accepts([$name => false] + $base, $schema), "$name accepts false");
            $this->assertFalse($gate->accepts([$name => true] + $base, $schema), "$name refuses true");
            $this->assertFalse($gate->accepts([$name => [['name' => 1]]] + $base, $schema), "$name refuses a bad item");
        }
        $this->assertTrue($gate->accepts(['itemsOrNull' => null] + $base, $schema), 'itemsOrNull accepts null');
        $this->assertFalse($gate->accepts(['items' => null] + $base, $schema), 'items refuses null');
    }

    public function test_bool_is_unchanged(): void
    {
        $flag = $this->properties()['flag'];

        $this->assertSame('boolean', $flag['type']);
        $this->assertArrayNotHasKey('const', $flag);
        $this->assertArrayNotHasKey('anyOf', $flag);
    }

    public function test_mixed_still_projects_as_string_or_null(): void
    {
        // LOCKED, decided: mixed stays [string, null] byte for byte (cs13ds, root ruling). Changing it
        // is its own decision, not a side effect of the literal-type fix.
        $this->assertSame(['type' => ['string', 'null']], $this->properties()['anything']);
    }
}
