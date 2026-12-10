<?php

namespace Rushing\LaravelDataSchemas;

use Illuminate\Container\Container;
use Illuminate\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use InvalidArgumentException;
use ReflectionClass;
use RuntimeException;
use Rushing\LaravelDataSchemas\Generators\JsonSchemaGenerator;
use Spatie\LaravelData\Data;

/**
 * Bridges Data classes to the `Illuminate\JsonSchema` builder types that laravel/ai
 * (structured output, tools) and laravel/mcp expect from `schema(JsonSchema $schema): array`.
 *
 * The bridge rides the strict LLM schema (`forLlmStrict()`), so every property is
 * required and properties that would be optional are nullable instead. laravel/ai's
 * `ObjectSchema` adds `additionalProperties: false` to every object, so the result is
 * accepted by OpenAI strict structured output. Each root property is deserialized
 * through `JsonSchema::fromArray()` against the root's `$defs`, which inlines nested
 * Data and enum refs. Recursive Data classes cannot be inlined and throw.
 */
final class DataSchema
{
    /**
     * The strict LLM JSON Schema for a Data class, as an array.
     *
     * @param  class-string<Data>  $dataClass
     * @return array<string, mixed>
     */
    public static function strict(string $dataClass): array
    {
        return self::generator()->forLlmStrict()->generate(new ReflectionClass($dataClass));
    }

    /**
     * The Data class's properties as `Illuminate\JsonSchema` types, keyed by property name,
     * ready to return from a laravel/ai or laravel/mcp `schema()` method.
     *
     * @param  class-string<Data>  $dataClass
     * @return array<string, Type>
     *
     * @throws RuntimeException when illuminate/json-schema is not installed
     * @throws InvalidArgumentException when the schema cannot be represented (e.g. a recursive Data class)
     */
    public static function toJsonSchemaTypes(string $dataClass): array
    {
        if (! class_exists(JsonSchema::class)) {
            throw new RuntimeException('DataSchema::toJsonSchemaTypes() requires illuminate/json-schema (Laravel 13).');
        }

        $schema = self::strict($dataClass);
        $defs = isset($schema['$defs']) ? ['$defs' => $schema['$defs']] : [];
        $required = array_flip($schema['required'] ?? []);
        $types = [];

        foreach ($schema['properties'] ?? [] as $name => $property) {
            try {
                $type = JsonSchema::fromArray($property + $defs);
            } catch (InvalidArgumentException $e) {
                throw new InvalidArgumentException(
                    "Unable to bridge {$dataClass}::\${$name} to JsonSchema types: {$e->getMessage()}",
                    previous: $e,
                );
            }

            $types[$name] = isset($required[$name]) ? $type->required() : $type;
        }

        return $types;
    }

    private static function generator(): JsonSchemaGenerator
    {
        $container = Container::getInstance();
        $config = $container->bound('config') ? (array) $container->make('config')->get('data-schemas', []) : [];

        return new JsonSchemaGenerator($config);
    }
}
