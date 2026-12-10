<?php

namespace Rushing\LaravelDataSchemas\Tests;

use Illuminate\JsonSchema\Types\ObjectType;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Rushing\LaravelDataSchemas\DataSchema;
use Rushing\LaravelDataSchemas\Tests\Fixtures\ContentOutlineItemData;
use Rushing\LaravelDataSchemas\Tests\Fixtures\PairingSuggestionData;

class DataSchemaTest extends TestCase
{
    /**
     * What laravel/ai sends as the structured-output schema for the bridged types
     * (`ObjectSchema` wraps them in an object without additional properties).
     *
     * @return array<string, mixed>
     */
    private function bridged(string $dataClass): array
    {
        return (new ObjectType(DataSchema::toJsonSchemaTypes($dataClass)))->withoutAdditionalProperties()->toArray();
    }

    public function test_it_bridges_a_nested_data_class_to_json_schema_types(): void
    {
        $this->assertEquals([
            'type' => 'object',
            'properties' => [
                'headline' => ['description' => 'A short headline for the pairing.', 'type' => 'string'],
                'status' => ['enum' => ['draft', 'published'], 'type' => 'string'],
                'notes' => [
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'body' => ['description' => 'One sentence on why the pairing works.', 'type' => 'string'],
                            'status' => ['enum' => ['draft', 'published'], 'type' => ['string', 'null']],
                        ],
                        'additionalProperties' => false,
                        'required' => ['body', 'status'],
                    ],
                    'type' => 'array',
                ],
                'tags' => ['items' => ['type' => 'string'], 'type' => 'array'],
                'author' => [
                    'type' => ['object', 'null'],
                    'properties' => [
                        'id' => ['type' => 'string'],
                        'name' => ['type' => 'string'],
                    ],
                    'additionalProperties' => false,
                    'required' => ['id', 'name'],
                ],
                'subtitle' => ['type' => ['string', 'null']],
            ],
            'additionalProperties' => false,
            'required' => ['headline', 'status', 'notes', 'tags', 'author', 'subtitle'],
        ], $this->bridged(PairingSuggestionData::class));
    }

    public function test_the_bridged_schema_meets_openai_strict_structured_output_rules(): void
    {
        $this->assertStrictCompatible($this->bridged(PairingSuggestionData::class), '$');
    }

    public function test_a_recursive_data_class_fails_with_the_offending_property(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('ContentOutlineItemData::$children');

        DataSchema::toJsonSchemaTypes(ContentOutlineItemData::class);
    }

    /**
     * OpenAI strict mode: every object closes additionalProperties and requires every
     * property; no unresolved refs; only the keywords strict mode accepts.
     *
     * @param  array<string, mixed>  $node
     */
    private function assertStrictCompatible(array $node, string $path): void
    {
        $allowed = ['type', 'description', 'enum', 'properties', 'required', 'additionalProperties', 'items', 'anyOf',
            'pattern', 'format', 'minimum', 'maximum', 'multipleOf', 'minItems', 'maxItems'];
        $this->assertSame([], array_values(array_diff(array_keys($node), $allowed)), "{$path} has keywords strict mode rejects");

        foreach ($node['anyOf'] ?? [] as $i => $branch) {
            $this->assertStrictCompatible($branch, "{$path}.anyOf[{$i}]");
        }

        if (in_array('object', (array) ($node['type'] ?? []), true)) {
            $this->assertFalse($node['additionalProperties'] ?? null, "{$path} must set additionalProperties: false");
            $this->assertSame(array_keys($node['properties'] ?? []), $node['required'] ?? [], "{$path} must require every property");

            foreach ($node['properties'] ?? [] as $name => $property) {
                $this->assertStrictCompatible($property, "{$path}.{$name}");
            }
        }

        if (isset($node['items'])) {
            $this->assertStrictCompatible($node['items'], "{$path}[]");
        }
    }
}
