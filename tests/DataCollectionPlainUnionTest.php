<?php

namespace Schemastud\DataSchemas\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Schemastud\DataSchemas\Generators\JsonSchemaGenerator;
use Schemastud\DataSchemas\Migration\AcceptanceGate;
use Schemastud\DataSchemas\Tests\Fixtures\PlainTypeDataCollectionData;

require_once __DIR__.'/Fixtures/LiteralTypeData.php';
require_once __DIR__.'/Fixtures/PlainTypeDataCollectionData.php';

class DataCollectionPlainUnionTest extends TestCase
{
    private function assertUnionArms(array $expected, array $actual): void
    {
        $byType = static fn (array $left, array $right): int => $left['type'] <=> $right['type'];
        usort($expected, $byType);
        usort($actual, $byType);

        $this->assertSame($expected, $actual);
    }

    public static function plainTypeCases(): array
    {
        return [
            'string' => ['itemsOrString', 'string', false],
            'nullable string' => ['itemsOrNullableString', 'string', true],
            'integer' => ['itemsOrInt', 'integer', false],
        ];
    }

    #[DataProvider('plainTypeCases')]
    public function test_data_collection_unions_keep_each_plain_json_type_arm(string $property, string $type, bool $nullable): void
    {
        $properties = (new JsonSchemaGenerator)->generate(new ReflectionClass(PlainTypeDataCollectionData::class))['properties'];
        $expected = [
            ['type' => 'array', 'items' => ['$ref' => '#/$defs/LiteralItemData']],
            ['type' => $type],
        ];
        if ($nullable) {
            $expected[] = ['type' => 'null'];
        }

        $this->assertUnionArms($expected, $properties[$property]['anyOf'] ?? []);
    }

    public function test_acceptance_gate_enforces_each_collection_union_arm(): void
    {
        $schema = (new JsonSchemaGenerator)->generate(new ReflectionClass(PlainTypeDataCollectionData::class));
        $gate = new AcceptanceGate;
        $list = [['name' => 'item']];
        $base = [
            'itemsOrString' => $list,
            'itemsOrNullableString' => $list,
            'itemsOrInt' => $list,
        ];

        foreach (['itemsOrString', 'itemsOrNullableString', 'itemsOrInt'] as $name) {
            $this->assertTrue($gate->accepts([$name => $list] + $base, $schema), "$name accepts an item list");
            $this->assertFalse($gate->accepts([$name => [['name' => 1]]] + $base, $schema), "$name refuses an invalid item");
        }

        $this->assertTrue($gate->accepts(['itemsOrString' => 'plain'] + $base, $schema), 'string arm accepts a string');
        $this->assertFalse($gate->accepts(['itemsOrString' => 1] + $base, $schema), 'string arm refuses an integer');
        $this->assertTrue($gate->accepts(['itemsOrNullableString' => 'plain'] + $base, $schema), 'nullable string arm accepts a string');
        $this->assertTrue($gate->accepts(['itemsOrNullableString' => null] + $base, $schema), 'nullable string union accepts null');
        $this->assertFalse($gate->accepts(['itemsOrString' => null] + $base, $schema), 'required string union refuses null');
        $this->assertTrue($gate->accepts(['itemsOrInt' => 42] + $base, $schema), 'integer arm accepts an integer');
        $this->assertFalse($gate->accepts(['itemsOrInt' => '42'] + $base, $schema), 'integer arm refuses a string');
    }
}
