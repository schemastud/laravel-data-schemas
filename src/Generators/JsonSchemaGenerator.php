<?php

namespace Schemastud\DataSchemas\Generators;

use BackedEnum;
use DateTimeInterface;
use Illuminate\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionEnum;
use ReflectionNamedType;
use ReflectionProperty;
use ReflectionUnionType;
use RuntimeException;
use Schemastud\DataSchemas\Attributes\ArrayItems;
use Schemastud\DataSchemas\Attributes\Description;
use Schemastud\DataSchemas\Attributes\Example;
use Schemastud\DataSchemas\Attributes\Keyword;
use Schemastud\DataSchemas\Attributes\MapValues;
use Schemastud\DataSchemas\Attributes\MorphUnion;
use Schemastud\DataSchemas\Attributes\Title;
use Schemastud\DataSchemas\Contracts\ProvidesEnumLabel;
use Schemastud\DataSchemas\Contracts\SchemaIdentity;
use Schemastud\DataSchemas\Contracts\SchemaText;
use Schemastud\DataSchemas\Ids\SchemaIdResolver;
use Schemastud\DataSchemas\Keywords;
use Schemastud\DataSchemas\Strategies\KeywordAttributesStrategy;
use Schemastud\DataSchemas\Strategies\MigrationAttributesStrategy;
use Schemastud\DataSchemas\Strategies\SchemaStrategy;
use Schemastud\DataSchemas\Strategies\SchemaStrategyContext;
use Schemastud\DataSchemas\Strategies\ValidationAttributeStrategy;
use Schemastud\DataSchemas\Support\SchemaAuthority;
use Schemastud\DataSchemas\Text\IdentitySchemaText;
use Spatie\LaravelData\Attributes\Computed;
use Spatie\LaravelData\Contracts\BaseData;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;
use Spatie\LaravelData\Lazy;
use Spatie\LaravelData\Optional;
use Spatie\LaravelData\Resolvers\ContextResolver;
use Spatie\LaravelData\Support\Annotations\DataIterableAnnotation;
use Spatie\LaravelData\Support\Annotations\DataIterableAnnotationReader;
use Spatie\LaravelData\Support\DataConfig;
use Spatie\LaravelData\Support\DataProperty;

/**
 * @api
 */
class JsonSchemaGenerator implements Generator
{
    /** @var string collapsed|request|response|llm_strict */
    protected string $mode = 'collapsed';

    /**
     * Definitions hoisted for the document currently being generated.
     *
     * @var array<string, array>
     */
    protected array $defs = [];

    /**
     * Short names already being (or already) generated — guards self-references.
     *
     * @var array<string, true>
     */
    protected array $visited = [];

    /**
     * Resolved property strategies, memoized per generator instance.
     *
     * @var array<int, SchemaStrategy>|null
     */
    protected ?array $resolvedStrategies = null;

    /** The display-text hook, resolved on first use ({@see text()}). */
    protected ?SchemaText $text = null;

    /**
     * Spatie's iterable-annotation reader, and its answers, memoized per generator instance.
     *
     * @var array<string, ?DataIterableAnnotation>
     */
    protected array $iterableAnnotations = [];

    protected ?DataIterableAnnotationReader $iterableAnnotationReader = null;

    /**
     * Spatie's property models, memoized per generator instance.
     *
     * @var array<string, ?DataProperty>
     */
    protected array $spatieProperties = [];

    /** The live or uncached Spatie declaration model used by this generator instance. */
    protected ?DataConfig $spatieDataConfig = null;

    public function __construct(protected array $config = []) {}

    public function forRequest(): static
    {
        return $this->schemaMode('request');
    }

    public function forResponse(): static
    {
        return $this->schemaMode('response');
    }

    /**
     * Emit a schema compatible with strict LLM structured output (OpenAI/others):
     * every object sets `additionalProperties: false` and lists every property in
     * `required`, with properties that would otherwise be optional made nullable
     * (their type union gains `"null"`, refs become `anyOf [ref, null]`) instead of
     * omitted. Root `$schema`/`$id` metadata is dropped — providers reject it.
     */
    public function forLlmStrict(): static
    {
        return $this->schemaMode('llm_strict');
    }

    public function schemaMode(string $mode): static
    {
        $clone = clone $this;
        $clone->mode = $mode;

        return $clone;
    }

    public function canGenerate(ReflectionClass $class): bool
    {
        return $class->isSubclassOf(Data::class);
    }

    public function generate(ReflectionClass $class): array
    {
        $this->defs = [];
        $this->visited = [];

        $schema = $this->buildObjectSchema($class);

        // Strict LLM schemas must not carry $schema/$id metadata — providers reject it.
        if ($this->mode !== 'llm_strict') {
            // Metadata only decorates the root document.
            if ($this->config['schema_metadata']['$schema'] ?? false) {
                $schema = ['$schema' => $this->config['schema_version'] ?? 'https://json-schema.org/draft/2020-12/schema'] + $schema;
            }
            // `schema_metadata.$id` is a DOCUMENT-CHROME switch, and it governs the SHORT-NAME `$id`
            // only. A class implementing SchemaIdentity has declared that it HAS an identity, and
            // beam-facade ticket 64 put that authority beyond the host's document-formatting
            // preferences: an `$id` is write-once and `base_uri` is the tri-state that decides it
            // (declared / opted out with `false` / undecided, which throws).
            //
            // Before ticket 105 the two halves of this file disagreed about the same question. Here a
            // falsy `schema_metadata.$id` meant "emit no identity"; at `ensureDef()` the nested `$ref`
            // path called `versionedId()` unconditionally and THREW without one. So a generator built
            // without config emitted a top-level schema with no `$id` at all — silently unaddressable,
            // which since ticket 82 means unfetchable, since `$id` is the door's key — while the same
            // generator threw on any class that nested another versioned class.
            //
            // Measured 2026-08-26: no root in the estate opts out here. Two hosts and the package
            // default declare `schema_metadata`, all three with `$id => true`, and every other root
            // inherits the package default through `mergeConfigFrom`. So this changes no host's
            // output; it removes an undeclared opt-out path that bypassed 64's ruling.
            // `base_uri => false` still wins: an opted-out host mints no versioned identity, so
            // `versionedId()` is null and the short-name `$id` stays behind the chrome switch exactly
            // as before. Only a DECLARED authority is beyond the switch's reach.
            if ($this->config['schema_metadata']['$id'] ?? false) {
                $schema['$id'] = $this->generateId($class);
            } elseif (($versioned = $this->versionedId($class)) !== null) {
                $schema['$id'] = $versioned;
            }
        }

        if (! empty($this->defs)) {
            $schema['$defs'] = $this->defs;
        }

        return $schema;
    }

    protected function buildObjectSchema(ReflectionClass $class): array
    {
        if ($union = MorphUnion::forClass($class)) {
            $arms = [];
            foreach ($union->arms as $tag => $arm) {
                $arms[] = ['allOf' => [
                    ['$ref' => $this->ensureDef(new ReflectionClass($arm))],
                    ['type' => 'object', 'properties' => [$union->discriminator => ['const' => $tag]], 'required' => [$union->discriminator]],
                ]];
            }

            return ['oneOf' => $arms];
        }

        $schema = [
            'type' => 'object',
            // A class-level #[Title] wins over the class short name — the root peer of the
            // class-level #[Description] below (the attribute already declares TARGET_CLASS).
            'title' => $this->text()->classTitle($class, $this->getClassTitle($class)) ?? $this->identifierTitle($class->getShortName()),
            'properties' => [],
        ];
        if ($schema['title'] === null) {
            unset($schema['title']);
        }

        if ($description = $this->text()->classDescription($class, $this->getClassDescription($class))) {
            $schema['description'] = $description;
        }

        $required = [];

        foreach ($class->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->isStatic()) {
                continue;
            }

            // Spatie #[Computed] is output-only: spatie never fills it from input
            // (it is derived in the constructor), so a request/form schema must not
            // present it as an editable field. It stays in response/collapsed output
            // and in the generated `.d.ts`. Honoring it here aligns the request
            // schema with spatie's own fill contract — a generic Data concern, not a
            // frame-specific rule.
            if ($this->mode === 'request' && $this->isComputed($property)) {
                continue;
            }

            // `x-hidden` drops the property from the emitted schema entirely — it
            // never reaches the client, but stays on the Data class for server-side
            // binding. Structurally the `#[Computed]` skip's peer, but mode-independent
            // (hidden means gone in every mode). Skipped BEFORE its schema is built, so
            // the `x-hidden` marker itself never ships. Keyed on the projected keyword
            // NAME, so any owner's constant resolving to `x-hidden` triggers the drop.
            if ($this->isHidden($property)) {
                continue;
            }

            // The KEY is the wire name, not the PHP name — see wireName(). Everything else
            // about the property (its schema, its required-ness) is unchanged; only what it
            // is called in the document moves.
            $wireName = $this->wireName($property);

            $propertySchema = $this->generatePropertySchema($property);

            // The declared default, published as the `default` keyword — see
            // declaredDefault(). Keyed on the SAME $wireName as `required` above, because
            // 54's projection means the document key is no longer the PHP name and the two
            // statements must be about the same property.
            $declared = $this->declaredDefault($property, $propertySchema);

            if ($declared !== []) {
                $propertySchema['default'] = $declared[0];
            }

            $schema['properties'][$wireName] = $propertySchema;

            if ($this->isRequired($property)) {
                $required[] = $wireName;
            }
        }

        if ($this->mode === 'llm_strict') {
            // Strict providers require additionalProperties:false and every property in
            // `required`; properties that would be optional are made nullable instead.
            // They also reject unsupported keywords (examples, title).
            $schema['additionalProperties'] = false;
            unset($schema['title']);

            foreach ($schema['properties'] as $name => $propSchema) {
                // Strip keywords strict providers reject (examples) or that we re-express
                // through the type union / anyOf below (readOnly, nullable). Every `x-*`
                // vendor keyword is an out-of-band annotation for our own consumers
                // (x-lazy and downstream x-beat/x-ground/x-generate) — never
                // part of the LLM-facing contract — so strip all of them.
                //
                // `default` joins them: OpenAI's strict subset REJECTS the keyword at the
                // provider, so a schema that carries it never reaches a completion. Stripping
                // here rather than branching the emit keeps declaredDefault() mode-independent
                // — this removes a keyword from an already-built schema, it does not decide
                // whether a property has a default (see declaredDefault()).
                unset($propSchema['examples'], $propSchema['readOnly'], $propSchema['nullable'], $propSchema['default']);

                foreach (array_keys($propSchema) as $key) {
                    if (is_string($key) && str_starts_with($key, 'x-')) {
                        unset($propSchema[$key]);
                    }
                }

                if (isset($propSchema['$ref']) && array_key_exists('anyOf', $propSchema)) {
                    throw new \LogicException('Strict schema cannot wrap a reference with an existing anyOf: '.$name);
                }

                if (! in_array($name, $required, true)) {
                    $propSchema = $this->makeNullable($propSchema);
                }

                // A strict provider rejects annotations beside $ref. Preserve them on an
                // equivalent single-branch anyOf; the referenced Data contract stays exact.
                if (isset($propSchema['$ref']) && count($propSchema) > 1) {
                    $ref = $propSchema['$ref'];
                    unset($propSchema['$ref']);
                    $propSchema = ['anyOf' => [['$ref' => $ref]]] + $propSchema;
                }

                $schema['properties'][$name] = $propSchema;
            }

            $required = array_keys($schema['properties']);
        }

        if (! empty($required)) {
            $schema['required'] = $required;
        }

        return $schema;
    }

    /**
     * Make a property schema accept null.
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    protected function makeNullable(array $schema): array
    {
        if (isset($schema['not'])) {
            // A negated constraint (including an empty registry vocabulary) can reject null even
            // after widening its type. Add null as a separate alternative to the whole constraint.
            return ['anyOf' => [$schema, ['type' => 'null']]];
        }

        if (array_key_exists('const', $schema) && $schema['const'] !== null) {
            // A pinned value (a `false`/`true` literal type) refuses null whatever its `type` says,
            // so null joins as its own alternative rather than by widening the type.
            return ['anyOf' => [$schema, ['type' => 'null']]];
        }

        if (isset($schema['enum']) && ! in_array(null, $schema['enum'], true)) {
            $schema['enum'][] = null;
        }

        if (isset($schema['$ref'])) {
            $ref = $schema['$ref'];
            unset($schema['$ref'], $schema['nullable']);

            return ['anyOf' => [['$ref' => $ref], ['type' => 'null']]] + $schema;
        }

        unset($schema['nullable']);

        if (isset($schema['anyOf'])) {
            if (! in_array(['type' => 'null'], $schema['anyOf'], true)) {
                $schema['anyOf'][] = ['type' => 'null'];
            }

            return $schema;
        }

        $type = $schema['type'] ?? null;

        if ($type === null) {
            $schema['type'] = 'null';
        } elseif (is_array($type)) {
            if (! in_array('null', $type, true)) {
                $type[] = 'null';
            }
            $schema['type'] = array_values($type);
        } else {
            $schema['type'] = [$type, 'null'];
        }

        return $schema;
    }

    protected function generatePropertySchema(ReflectionProperty $property): array
    {
        $info = $this->analyzeType($property);

        $schema = [];

        if (count($info['refs']) > 1
            || ($info['refs'] !== [] && ($info['jsonTypes'] !== [] || $info['literals'] !== [] || $info['arrayItemRef'] !== null))
            // A #[DataCollectionOf] collection beside another member keeps both arms; the lone
            // arrayItemRef branch below would drop plain JSON types and boolean literals.
            || ($info['arrayItemRef'] !== null && ($info['jsonTypes'] !== [] || $info['literals'] !== []))) {
            // A union admits any member, including overlapping object shapes. A single $ref
            // would discard every other DTO; oneOf would incorrectly reject their overlap.
            $schema['anyOf'] = array_map(fn (string $ref): array => ['$ref' => $ref], $info['refs']);
            $types = array_values(array_unique($info['jsonTypes']));

            if ($types !== []) {
                $schema['anyOf'][] = ['type' => count($types) === 1 ? $types[0] : $types];
            }

            foreach ($info['literals'] as $literal) {
                $schema['anyOf'][] = ['type' => 'boolean', 'const' => $literal];
            }

            if ($info['arrayItemRef'] !== null) {
                $schema['anyOf'][] = ['type' => 'array', 'items' => ['$ref' => $info['arrayItemRef']]];
            }

            if ($info['nullable']) {
                $schema['anyOf'][] = ['type' => 'null'];
            }
        } elseif ($info['ref'] !== null) {
            $schema['$ref'] = $info['ref'];
            if ($info['nullable']) {
                $schema = $this->makeNullable($schema);
            }
        } elseif ($info['arrayItemRef'] !== null) {
            $schema['type'] = 'array';
            $schema['items'] = ['$ref' => $info['arrayItemRef']];
            if ($info['nullable']) {
                $schema['type'] = ['array', 'null'];
            }
        } elseif ($info['literals'] !== []) {
            // A `false`/`true` literal type is a boolean pinned by `const`. Alone it is exactly that;
            // beside other types (`string|false|null`) each member is its own arm, since a `type` list
            // cannot say "false but not true".
            $arms = array_map(fn (string $type): array => ['type' => $type], array_values(array_unique($info['jsonTypes'])));
            foreach ($info['literals'] as $literal) {
                $arms[] = ['type' => 'boolean', 'const' => $literal];
            }
            if ($info['nullable']) {
                $arms[] = ['type' => 'null'];
            }

            if (count($arms) === 1) {
                $schema = $arms[0];
            } else {
                $schema['anyOf'] = $arms;
            }
        } else {
            $types = $info['jsonTypes'];
            if ($info['nullable'] && ! in_array('null', $types, true)) {
                $types[] = 'null';
            }
            $types = array_values(array_unique($types));
            if (count($types) === 1) {
                $schema['type'] = $types[0];
            } elseif (count($types) > 1) {
                $schema['type'] = $types;
            }
        }

        // A binary-format leaf (e.g. an UploadedFile property) carries `format: binary`
        // so OpenAPI consumers render it as a file upload rather than a plain string.
        if ($info['format'] !== null && ! isset($schema['format'])) {
            $schema['format'] = $info['format'];
        }

        // PHP types a LIST and a MAP identically (`array`), so the declaration is the only
        // signal that tells them apart — and without one the generator defaulted every
        // `array<string, T>` to `type: array`, which is a lie about the wire.
        //
        //   #[ArrayItems]  — a list  → type: array,  items
        //   #[MapValues]   — a map   → type: object, additionalProperties
        //
        // Strict providers require `items` on every array, which is what #[ArrayItems]
        // exists for; a backed-enum class as the item/value type inlines its values.
        if ($info['arrayItemRef'] === null && $this->schemaHasType($schema, 'array')) {
            $itemsAttrs = $property->getAttributes(ArrayItems::class);
            $mapAttrs = $property->getAttributes(MapValues::class);

            if (! empty($itemsAttrs) && ! empty($mapAttrs)) {
                throw new InvalidArgumentException(sprintf(
                    '%s::$%s declares both #[ArrayItems] and #[MapValues]; a property is a list or a map, not both.',
                    $property->getDeclaringClass()->getName(),
                    $property->getName(),
                ));
            }

            if (! empty($mapAttrs)) {
                $schema = $this->applyMapValues($schema, $mapAttrs[0]->newInstance()->type);
            } elseif (! empty($itemsAttrs)) {
                $schema['items'] = $this->arrayItemsSchema($itemsAttrs[0]->newInstance()->type);
            } elseif (($mapValueType = $this->spatieMapValueType($property)) !== false) {
                $schema = $this->applyMapValues($schema, $mapValueType);
            }
        }

        // Lazy => present in responses only when included.
        if ($info['lazy']) {
            $schema['readOnly'] = true;
            $schema[Keywords::Lazy] = true;
        }

        // Optionality is represented by absence from `required`, without a vendor keyword.

        if (! empty($titleAttrs = $property->getAttributes(Title::class))) {
            $schema['title'] = $titleAttrs[0]->newInstance()->value;
        }

        if (! empty($descAttrs = $property->getAttributes(Description::class))) {
            $schema['description'] = $descAttrs[0]->newInstance()->value;
        }

        // Run the configured property strategies in order (validation mapping by
        // default; downstream packages may contribute `x-*` keywords). Strategies
        // run before example inference so any `format` they set informs the baseline.
        $context = new SchemaStrategyContext($this->config, $this->mode);
        foreach ($this->strategies() as $strategy) {
            $schema = $strategy->apply($property, $schema, $context);
        }

        // Examples: explicit #[Example] wins, otherwise infer a baseline for leaves.
        $exampleAttrs = $property->getAttributes(Example::class);
        if (! empty($exampleAttrs)) {
            $schema['examples'] = array_map(
                fn (ReflectionAttribute $attr) => $attr->newInstance()->value,
                $exampleAttrs
            );
        } elseif ($info['ref'] === null && $info['arrayItemRef'] === null) {
            $inferred = $this->inferExample($schema);
            if ($inferred !== null) {
                $schema['examples'] = [$inferred];
            }
        }

        return $schema;
    }

    /**
     * Walk a property's type union member-by-member, resolving wrapper tokens,
     * nullability, nested refs and a scalar fallback.
     *
     * `ref`/`arrayItemRef` are full `$ref` STRINGS — either `#/$defs/Short`
     * (legacy inlined nodes) or an absolute versioned `$id` (opt-in addressable
     * nodes).
     *
     * `literals` holds the value of each `false`/`true` literal-type member (never more than one: PHP
     * refuses `true|false`, and `bool` is a plain JSON boolean).
     *
     * @return array{jsonTypes: string[], literals: list<bool>, ref: ?string, refs: list<string>, arrayItemRef: ?string, nullable: bool, optional: bool, lazy: bool, format: ?string}
     */
    protected function analyzeType(ReflectionProperty $property): array
    {
        $type = $property->getType();
        $members = match (true) {
            $type instanceof ReflectionUnionType => $type->getTypes(),
            $type instanceof ReflectionNamedType => [$type],
            default => [],
        };

        $jsonTypes = [];
        $literals = [];
        $refs = [];
        $arrayItemRef = null;
        $nullable = false;
        $optional = false;
        $lazy = false;
        $hasArray = false;
        $format = null;

        foreach ($members as $member) {
            if (! $member instanceof ReflectionNamedType) {
                continue;
            }

            $name = $member->getName();

            if ($member->allowsNull()) {
                $nullable = true;
            }

            if ($name === 'null') {
                $nullable = true;

                continue;
            }

            if ($name === Optional::class) {
                $optional = true;

                continue;
            }

            if ($name === Lazy::class) {
                $lazy = true;

                continue;
            }

            // `self` and `parent` name a class relative to the class that DECLARES the property (an inherited property
            // keeps its declarer's meaning). Reflection reports them verbatim and not builtin, so without this they fall
            // to the unknown-class degrade below and a `?self` tree node projects as `string|null`. A self-reference
            // cycle is safe: ensureDef registers the def before walking its properties.
            if ($name === 'self') {
                $name = $property->getDeclaringClass()->getName();
            } elseif ($name === 'parent') {
                $name = $property->getDeclaringClass()->getParentClass() ? $property->getDeclaringClass()->getParentClass()->getName() : $name;
            }

            if ($member->isBuiltin()) {
                if ($name === 'array') {
                    $hasArray = true;

                    continue;
                }
                // The literal types pin a value, so they are carried apart from the plain JSON types
                // and emitted as `{type: boolean, const: <value>}` by generatePropertySchema().
                if ($name === 'false' || $name === 'true') {
                    $literals[] = $name === 'true';

                    continue;
                }
                $jsonTypes[] = $this->mapBuiltin($name);

                continue;
            }

            // Class-typed member.
            if (is_subclass_of($name, Data::class)) {
                $refs[] = $this->ensureDef(new ReflectionClass($name));

                continue;
            }

            if (is_subclass_of($name, BackedEnum::class)) {
                $refs[] = $this->ensureEnumDef($name);

                continue;
            }

            if (is_a($name, DataCollection::class, true)) {
                $hasArray = true;

                continue;
            }

            if (is_a($name, DateTimeInterface::class, true)) {
                $jsonTypes[] = 'string';

                continue;
            }

            // An uploaded file serializes as a binary string (multipart/form-data).
            // Map it explicitly before the string-degrade catch-all so upload DTOs
            // keep `{type: string, format: binary}` instead of a bare string.
            if (is_a($name, 'Illuminate\\Http\\UploadedFile', true)) {
                $jsonTypes[] = 'string';
                $format = 'binary';

                continue;
            }

            // Unknown class — degrade to string rather than crash.
            $jsonTypes[] = 'string';
        }

        // A #[DataCollectionOf] attribute names the element type of an array/collection.
        $itemClass = $this->dataCollectionItemClass($property);
        if ($itemClass !== null) {
            $arrayItemRef = $this->ensureDef(new ReflectionClass($itemClass));
        } elseif ($hasArray) {
            $jsonTypes[] = 'array';
        }

        return [
            'jsonTypes' => $jsonTypes,
            'literals' => $literals,
            'ref' => $refs[0] ?? null,
            'refs' => array_values(array_unique($refs)),
            'arrayItemRef' => $arrayItemRef,
            'nullable' => $nullable,
            'optional' => $optional,
            'lazy' => $lazy,
            'format' => $format,
        ];
    }

    protected function dataCollectionItemClass(ReflectionProperty $property): ?string
    {
        $class = 'Spatie\\LaravelData\\Attributes\\DataCollectionOf';
        if (! class_exists($class)) {
            return null;
        }

        $attrs = $property->getAttributes($class);
        if (empty($attrs)) {
            return null;
        }

        $args = $attrs[0]->getArguments();
        $value = $args[0] ?? ($args['class'] ?? null);

        if (is_string($value) && (class_exists($value) || enum_exists($value))) {
            return $value;
        }

        return null;
    }

    /**
     * Hoist a nested Data class and return the `$ref` string pointing at it.
     *
     * Opt-in addressing: a nested class implementing {@see SchemaIdentity}
     * projects its OWN absolute versioned `$id` and is referenced by that
     * absolute `$id` (a 2020-12 bundled resource embedded under `$defs` keyed by
     * `$id`). A nested class that does NOT opt in keeps the historical
     * `#/$defs/Short` short-name inlining. A tree may freely mix the two.
     */
    protected function ensureDef(ReflectionClass $class): string
    {
        $versionedId = $this->versionedId($class);

        if ($versionedId !== null) {
            if (! isset($this->visited[$versionedId])) {
                $this->visited[$versionedId] = true;
                // Embedded resource retains its own $id (offline-portable, re-resolvable).
                $this->defs[$versionedId] = ['$id' => $versionedId] + $this->buildObjectSchema($class);
            }

            return $versionedId;
        }

        $short = $class->getShortName();

        if (isset($this->visited[$short])) {
            return '#/$defs/'.$short;
        }

        // Mark before recursing so self-references resolve to the same key.
        $this->visited[$short] = true;
        $this->defs[$short] = $this->buildObjectSchema($class);

        return '#/$defs/'.$short;
    }

    /**
     * The title an object or enum falls back to when it declares no #[Title]: its class short name, unless the host
     * sets `schema_metadata.identifier_titles => false`, in which case none (app-walkthrough APP-09/APP-21). A class
     * name is an identifier, not a label: renderers then show nothing, or the humanized property name, and never
     * "UxType". The default keeps the short name, so a host that does not opt in generates exactly what it did.
     * `title` is outside SchemaFingerprint, so a frozen version does not drift either way.
     */
    protected function identifierTitle(string $short): ?string
    {
        return ($this->config['schema_metadata']['identifier_titles'] ?? true) ? $short : null;
    }

    protected function ensureEnumDef(string $enumClass): string
    {
        $short = (new ReflectionClass($enumClass))->getShortName();

        if (isset($this->visited[$short])) {
            return '#/$defs/'.$short;
        }
        $this->visited[$short] = true;

        $reflection = new ReflectionEnum($enumClass);
        $backingType = $reflection->getBackingType()?->getName();

        $def = [
            'type' => $backingType === 'int' ? 'integer' : 'string',
            // The enum's OWN #[Title] when it opts in (a raw class short-name like "UxType" leaking
            // as a rendered field label is exactly what Title exists to prevent — found live: a
            // property's own #[Title] does override this via the sibling-title RJSF merge, but a
            // property with no override was stuck with the class name regardless). Falls back to the
            // short name, unchanged, for every enum that hasn't opted in.
            'title' => $this->text()->enumTitle($enumClass, $this->getClassTitle($reflection)) ?? $this->identifierTitle($short),
            'enum' => array_map(fn (BackedEnum $case) => $case->value, $enumClass::cases()),
        ];
        if ($def['title'] === null) {
            unset($def['title']);
        }

        // An enum opting into human labels (ProvidesEnumLabel) emits `enumNames`
        // parallel to `enum`, so a rendered <select> shows "Daily", not "DAILY".
        // Absent the contract, only `enum` is emitted (unchanged).
        if (is_subclass_of($enumClass, ProvidesEnumLabel::class)) {
            $def['enumNames'] = array_map(
                fn (ProvidesEnumLabel $case) => $this->text()->enumCaseLabel($case, $case->label()),
                $enumClass::cases(),
            );
        }

        // Strict providers reject `title` on an enum def, as on objects, and `enumNames` is a form
        // hint the LLM-facing contract never carries.
        if ($this->mode === 'llm_strict') {
            unset($def['title'], $def['enumNames']);
        }

        $this->defs[$short] = $def;

        return '#/$defs/'.$short;
    }

    /**
     * Resolve an #[ArrayItems] item type to its `items` schema. A backed-enum class inlines
     * the enum's values (no `$ref`); any other token is treated as a scalar JSON type.
     *
     * @return array<string, mixed>
     */
    /**
     * Ask spatie whether this property is a string-keyed MAP, and what its values are.
     *
     * `array<string, T>` is a docblock generic, invisible to `ReflectionProperty::getType()`,
     * which reports a bare `array` for a list and a map alike. But spatie has already parsed it:
     * `DataIterableAnnotationReader` fills `DataType::$iterableKeyType` / `$iterableItemType`,
     * and it is the SAME annotation the TypeScript transformer reads to emit
     * `Record<string, string>`. Reading spatie's parse, rather than keeping a second, blind copy of
     * the property model — the same defect fixed for `isRequired()`, one axis over (ticket 31) — is
     * what keeps one declaration from producing a correct `.d.ts` and an incorrect schema from the
     * same line of source.
     *
     * Returns `false` when the property is not a map (a list, or a non-Data class the generator
     * still supports by raw reflection), `null` when it is a map with unconstrained values
     * (`array<string, mixed>`, 49 of the estate's 55), and a type token otherwise.
     *
     * @return string|null|false
     */
    protected function spatieMapValueType(ReflectionProperty $property): mixed
    {
        $annotation = $this->iterableAnnotation($property);

        if ($annotation === null || $annotation->keyType !== 'string') {
            return false;
        }

        $itemType = $annotation->type;

        if ($itemType === null || $itemType === 'mixed' || $itemType === 'array-key') {
            return null;
        }

        return match ($itemType) {
            'int' => 'integer',
            'float' => 'number',
            'bool' => 'boolean',
            default => $itemType,
        };
    }

    /**
     * Spatie's own annotation for this property, wherever it is written.
     *
     * A PROMOTED property has no docblock of its own — `getDocComment()` returns false — so the
     * `@param array<string, string> $deliveryHeaders` that declares it lives on the constructor.
     * Spatie stitches the three sites (property, constructor, class) and so must this. Reading
     * spatie's reader rather than re-parsing the generic is the whole point: it is the same
     * parse the TypeScript transformer consumes, so one declaration now drives both projections.
     */
    protected function iterableAnnotation(ReflectionProperty $property): ?DataIterableAnnotation
    {
        $class = $property->getDeclaringClass();
        $name = $property->getName();
        $cacheKey = $class->getName().'::'.$name;

        if (array_key_exists($cacheKey, $this->iterableAnnotations)) {
            return $this->iterableAnnotations[$cacheKey];
        }

        $reader = $this->iterableAnnotationReader ??= new DataIterableAnnotationReader(new ContextResolver);

        $annotation = $reader->getForProperty($property);

        if ($annotation === null && ($constructor = $class->getConstructor()) !== null) {
            $annotation = $reader->getForMethod($constructor)[$name] ?? null;
        }

        $annotation ??= $reader->getForClass($class)[$name] ?? null;

        return $this->iterableAnnotations[$cacheKey] = $annotation;
    }

    /**
     * Turn a schema the type analysis called `array` into the JSON **object** a string-keyed
     * map really is, with its value type declared under `additionalProperties`.
     *
     * `additionalProperties` is not the same keyword as the strict-provider pass's
     * `additionalProperties: false`, despite the name: that one is written on the enclosing
     * OBJECT schema in `buildObjectSchema()`, this one on the property's own sub-schema, so
     * the two never touch the same slot. `makeNullable()` only rewrites `type`, so a nullable
     * map keeps its value declaration in `llm_strict` too.
     */
    protected function applyMapValues(array $schema, string|array|null $type): array
    {
        $current = $schema['type'] ?? null;

        if (is_array($current)) {
            $schema['type'] = array_values(array_unique(array_map(
                fn ($t) => $t === 'array' ? 'object' : $t,
                $current,
            )));
        } else {
            $schema['type'] = 'object';
        }

        // A bare #[MapValues] declares the map WITHOUT a value type: `type: object` and no
        // `additionalProperties`, which is everything that is knowable about an
        // `array<string, mixed>`. Silence here means unconstrained, not undeclared.
        if ($type !== null) {
            $schema['additionalProperties'] = $this->mapValueSchema($type);
        }

        return $schema;
    }

    /**
     * The value schema for a map. Single-string vocabulary matches `arrayItemsSchema()` — scalar token or
     * backed enum — plus a Data/object class, which becomes a `$ref` into `$defs`. #[ArrayItems]
     * deliberately does NOT take the class arm (its docblock sends arrays of Data objects to
     * spatie's #[DataCollectionOf], which carries hydration semantics); a map has no such peer,
     * so the ref has to be reachable from here or `array<string, SomeData>` stays undeclarable.
     */
    protected function mapValueSchema(string|array $type): array
    {
        if (is_array($type)) {
            sort($type, SORT_STRING);

            return ['type' => $type];
        }

        if (class_exists($type) && ! enum_exists($type)) {
            return ['$ref' => $this->ensureDef(new ReflectionClass($type))];
        }

        return $this->arrayItemsSchema($type);
    }

    protected function arrayItemsSchema(string $type): array
    {
        if (enum_exists($type) && is_subclass_of($type, BackedEnum::class)) {
            $backingType = (new ReflectionEnum($type))->getBackingType()?->getName();

            return [
                'type' => $backingType === 'int' ? 'integer' : 'string',
                'enum' => array_map(fn (BackedEnum $case) => $case->value, $type::cases()),
            ];
        }

        return ['type' => $type];
    }

    protected function mapBuiltin(string $name): string
    {
        return match ($name) {
            'int' => 'integer',
            'float' => 'number',
            'bool', 'false', 'true' => 'boolean',
            'string' => 'string',
            'object' => 'object',
            'iterable' => 'array',
            default => 'string',
        };
    }

    /**
     * A spatie #[Computed] property is derived, never input-filled — dropped from
     * request/form schemas (see the request-mode guard in buildObjectSchema).
     */
    protected function isComputed(ReflectionProperty $property): bool
    {
        return ! empty($property->getAttributes(Computed::class));
    }

    /**
     * A property carrying the `x-hidden` keyword (via `#[Keyword]`) is dropped from
     * the emitted schema. Keyed on the resolved keyword NAME, not on the declaring
     * constant, so a host's `Splicewire\Tower\Schema\Keywords::Hidden` and the foundation's
     * `Keywords::Hidden` both trigger the drop — they resolve to the same string.
     */
    protected function isHidden(ReflectionProperty $property): bool
    {
        foreach ($property->getAttributes(Keyword::class) as $attribute) {
            if ($attribute->newInstance()->name === Keywords::Hidden) {
                return true;
            }
        }

        return false;
    }

    /**
     * Is this property listed in the schema's `required`?
     *
     * Two rungs, and they do NOT share a mode. `Optional` and `Lazy` are absent from `required`
     * everywhere; a plain nullable stays required everywhere. A **default value** is a
     * request-axis fact only: a defaulted property may be omitted on the way IN and is
     * guaranteed on the way OUT, because spatie serializes it on every response. Response,
     * collapsed and llm_strict therefore keep the Optional/Lazy-only rule.
     * `buildObjectSchema()` already branches `request` for the #[Computed] skip — same seam,
     * same reason.
     *
     * The has-default question is asked of SPATIE, not of raw reflection. This is
     * api-surface-coherence 31's finding: `ReflectionProperty::hasDefaultValue()` returns
     * **false** for a PROMOTED property whose constructor parameter has a default, so the
     * generator's second copy of the property model reported "no default" for the single most
     * common way to write one, and 533 of 1409 Data properties across the estate landed in
     * `required` that should not have. Re-deriving it with
     * `ReflectionParameter::isDefaultValueAvailable()` was 31's rejected option — the same
     * duplication one layer deeper. Non-Data classes keep the raw-reflection path; the
     * generator is not Data-only.
     */
    protected function isRequired(ReflectionProperty $property): bool
    {
        $info = $this->analyzeType($property);

        // Optional and Lazy are absent from required; plain nullable stays required.
        if ($info['optional'] || $info['lazy']) {
            return false;
        }

        if ($this->mode === 'request' && $this->hasDefaultValue($property)) {
            return false;
        }

        return true;
    }

    /**
     * The name this property answers to ON THE WIRE, for the axis being generated.
     *
     * api-surface-coherence 54, extended to every mode by owner ruling (root 805623d0):
     * **spatie already resolves this and the generator must not keep a second, worse copy of
     * it.** `DataProperty::$inputMappedName` / `$outputMappedName` are already resolved from
     * `#[MapInputName]`, `#[MapOutputName]`, `#[MapName]` (property- AND class-level, including a
     * mapper class) and the host's global `name_mapping_strategy` — the exact same fact hydration
     * and validation key on. Keying the document on `ReflectionProperty::getName()` instead
     * published a key the server does not accept; the SDK generated from that document sent it,
     * and the field was silently dropped at both ends (a mapped body part produces no error — the
     * server just sees an absent optional field).
     *
     * **ONE code path for every mode.** `request` keys on the INPUT name (what `from()` accepts);
     * every other mode keys on the OUTPUT name (what `toArray()` emits). The stored/collapsed
     * shape — the registry/migration-ladder shape read back by key in `Migration\Rungs\*` and
     * fingerprinted by `SchemaFingerprint` — therefore names the key storage actually writes, and
     * `llm_strict` names the key a provider actually emits. Where spatie resolves no mapping on
     * the axis the value is null and the key falls back to the PHP name, so an unmapped property
     * is untouched on every axis.
     *
     * Asked of spatie, never re-derived, because re-deriving it is the defect: a global mapper is
     * configured per host, so no attribute scan can see it and no annotation can substitute for
     * it. Non-Data classes (the generator is not Data-only) and an unbooted container both fall
     * back to the PHP name, which is what they already answered to; a booted container that cannot
     * resolve the model fails loudly in {@see spatieProperty()} rather than silently publishing a
     * reflection-derived contract. Because `collapsed` now feeds {@see SchemaFingerprint} and the
     * frozen artifacts, that unbooted fallback is for standalone use only — generate a collapsed /
     * frozen schema from a BOOTED application, or the PHP-name fallback becomes the frozen contract
     * rather than the resolved one. `MappedNameProjectionTest` pins the contract on all four modes,
     * including the unbooted fallback and a global output strategy.
     */
    protected function wireName(ReflectionProperty $property): string
    {
        $name = $property->getName();

        $dataProperty = $this->spatieProperty($property);

        if ($dataProperty === null) {
            return $name;
        }

        return ($this->mode === 'request'
            ? $dataProperty->inputMappedName
            : $dataProperty->outputMappedName) ?? $name;
    }

    /**
     * Does this property have a default value — asked of spatie for a Data class, of raw
     * reflection otherwise. See {@see isRequired()} for why the distinction is the whole bug.
     */
    protected function hasDefaultValue(ReflectionProperty $property): bool
    {
        $dataProperty = $this->spatieProperty($property);

        if ($dataProperty !== null) {
            return $dataProperty->hasDefaultValue;
        }

        return $property->hasDefaultValue();
    }

    /**
     * The declared default value, ready to publish as the `default` keyword — or `[]` when
     * this property must not carry one. A one-element list, so a legitimately falsy default
     * (`0`, `''`, `false`, `[]`) is not mistaken for "no default".
     *
     * api-surface-coherence 72. The keyword's consumer is a DATA path, not a document one:
     * `Migration\Rungs\*` were written against `array_key_exists('default', $prop)` and every
     * branch was dead, so a newly-added field migrated to `emptyForType()` — a meaningless
     * typed empty — where the class declares a real value. Measured over 577 Data classes /
     * 3032 properties: 58 properties migrate to their declared value after this, 39 are
     * carved out by the type guard below, and nothing else moves.
     *
     * **One value-level rule, applied identically on every mode — deliberately no mode
     * branch.** `isRequired()` already carries a request-mode default rule; a second,
     * independent mode-dependent rule over the same property is exactly the drift 54's
     * inbound warned about (the two statements must agree about the same property under the
     * same name). Uniformity makes disagreement structurally impossible instead of
     * test-enforced. `llm_strict`'s strip is not a reintroduction: it removes the keyword
     * from an already-built schema, it does not decide whether a property has one.
     *
     * Three gates, in order:
     *
     * 1. **Ask spatie** (via {@see hasDefaultValue()} / `DataProperty::$defaultValue`), never
     *    re-derive — the 31/70, 54 and `wireName()` precedents all ruled this way, and raw
     *    reflection answers `false` for a promoted property, the commonest way to write one.
     * 2. **Never `null`.** 82% of the estate's 1304 defaults are literal `null`, and `null`
     *    is the destructive value in both consumers: it would migrate the majority of new
     *    fields to null instead of a typed empty, and RJSF would submit an explicit `null`
     *    for every untouched optional field instead of omitting the key.
     * 3. **Only where the value is type-consistent with the property's own schema** — see
     *    {@see defaultIsTypeConsistent()}, where the reason is correctness, not tidiness.
     *
     * Serialization is `is_scalar() || is_array() || BackedEnum` (a case emits `$case->value`,
     * the same rule `ensureEnumDef()` already applies to the `enum` list). The estate's four
     * object defaults — all `SourceRef` — emit nothing.
     *
     * @return array{0: mixed}|array{}
     */
    protected function declaredDefault(ReflectionProperty $property, array $propertySchema): array
    {
        if (! $this->hasDefaultValue($property)) {
            return [];
        }

        $dataProperty = $this->spatieProperty($property);

        $value = $dataProperty !== null
            ? $dataProperty->defaultValue
            : ($property->hasDefaultValue() ? $property->getDefaultValue() : null);

        if ($value === null) {
            return [];
        }

        if ($value instanceof BackedEnum) {
            $value = $value->value;
        }

        if (! is_scalar($value) && ! is_array($value)) {
            return [];
        }

        if (! $this->defaultIsTypeConsistent($value, $propertySchema)) {
            return [];
        }

        return [$value];
    }

    /**
     * Would this default value VALIDATE against the schema of the property carrying it?
     *
     * ⚠️ This guard is correctness, not tidiness — do not relax it as cosmetic.
     * `MigrationRung::attempt()` puts every candidate through
     * `AcceptanceGate::accepts($candidate, $request->to)` — real `opis/json-schema`
     * validation against the target — and **a candidate the gate rejects makes the rung
     * abstain, demoting the ladder to the next, weaker rung.** So publishing `default: []`
     * on a property the schema types `object` does not merely look wrong in the document:
     * `StructuralRung` fills the field with `[]`, the gate fails it against `type: object`,
     * and a field that migrates correctly today silently routes to `LlmTryRung` or fails.
     * The damage is to the ladder's ROUTING, and it would surface only as "migrations got
     * worse".
     *
     * This is what carves out 72's 39: 33 `object`-typed properties declaring PHP `[]`
     * (which encodes as `[]`, a JSON array, not `{}`) and 6 array-typed properties whose
     * default is a string-keyed structure (which encodes as an object). 72 ruled skip, do not
     * coerce — coercing would make the generator a second, worse reader of a fact the type
     * system already holds.
     *
     * A schema whose type cannot be read — a bare `$ref` to something with no judgeable
     * shape, or an untyped leaf — is not consistent by default; unprovable is treated as
     * unsafe, on the same gate-demotion logic. `$ref`s ARE followed into `$defs` (already
     * populated by `generatePropertySchema()` before this runs), which is how an enum-typed
     * property's declared case is checked against the enum's own value list.
     */
    protected function defaultIsTypeConsistent(mixed $value, array $propertySchema): bool
    {
        $resolved = $propertySchema;

        if (isset($resolved['$ref']) && isset($this->defs[$this->defKey($resolved['$ref'])])) {
            $resolved = $this->defs[$this->defKey($resolved['$ref'])];
        }

        // An enum def states the admissible values outright — a stronger check than the type.
        if (! empty($resolved['enum'])) {
            return in_array($value, $resolved['enum'], true);
        }

        // Anything else behind a `$ref` is a nested OBJECT default — the estate's four
        // `SourceRef`s. Spatie hands these back already flattened to an associative array
        // (`DataProperty::$defaultValue`), so they are indistinguishable from a genuine map
        // by value alone; the `$ref` is the signal. 72 ruled skip: a nested default duplicates
        // the referenced class's own declared defaults, which the `$defs` entry already
        // publishes property-by-property.
        if (isset($propertySchema['$ref'])) {
            return false;
        }

        $types = $resolved['type'] ?? null;
        $types = is_array($types) ? $types : ($types === null ? [] : [$types]);

        if ($types === []) {
            return false;
        }

        $kind = match (true) {
            is_bool($value) => 'boolean',
            is_int($value) => 'integer',
            is_float($value) => 'number',
            is_string($value) => 'string',
            // PHP types a list and a map identically; the encoded JSON does not. An empty
            // array encodes as `[]`, so it is an array — never the `{}` an `object` wants.
            is_array($value) => array_is_list($value) ? 'array' : 'object',
            default => null,
        };

        if ($kind === null) {
            return false;
        }

        // An integer is a valid `number` in JSON Schema; the reverse is not true.
        if ($kind === 'integer' && in_array('number', $types, true)) {
            return true;
        }

        return in_array($kind, $types, true);
    }

    /**
     * The `$defs` key a `$ref` string points at — either the `#/$defs/Short` legacy form or
     * an absolute versioned `$id`, which is its own key. See {@see ensureDef()}.
     */
    protected function defKey(string $ref): string
    {
        return str_starts_with($ref, '#/$defs/')
            ? substr($ref, strlen('#/$defs/'))
            : $ref;
    }

    /**
     * Spatie's own model of this property, when there is one and Laravel can build it.
     *
     * `DataConfig::getDataClass()` goes through `DataContainer`, so it needs a booted
     * application. Outside one — the generator is usable standalone — there is no spatie
     * answer and callers fall back to reflection. Once Laravel is booted, however, a failure
     * to resolve that model is a broken projection, not permission to publish a different
     * reflection-derived contract.
     */
    protected function spatieProperty(ReflectionProperty $property): ?DataProperty
    {
        $class = $property->getDeclaringClass()->getName();
        $cacheKey = $class.'::'.$property->getName();

        if (array_key_exists($cacheKey, $this->spatieProperties)) {
            return $this->spatieProperties[$cacheKey];
        }

        if (! is_subclass_of($class, BaseData::class)) {
            return $this->spatieProperties[$cacheKey] = null;
        }

        $container = Container::getInstance();

        // A flushed Testbench application (and other dormant containers) may remain the global
        // Container instance. The config binding is established during Laravel bootstrap and
        // removed by flush(), so it distinguishes a live application from standalone use without
        // making exception handling decide which mode the generator is in.
        if (! $container instanceof Application || ! $container->bound('config')) {
            return $this->spatieProperties[$cacheKey] = null;
        }

        try {
            $resolved = $this->spatieDataConfig($container)
                ->getDataClass($class)
                ->properties[$property->getName()] ?? null;
        } catch (\Throwable $exception) {
            throw new RuntimeException(sprintf(
                'Unable to resolve Spatie DataConfig for %s::$%s: %s: %s',
                $class,
                $property->getName(),
                $exception::class,
                $exception->getMessage(),
            ), previous: $exception);
        }

        return $this->spatieProperties[$cacheKey] = $resolved;
    }

    /**
     * Resolve Spatie's declaration model without making application boot depend on a
     * database-backed structure-cache table that migrations have not created yet.
     *
     * The structure cache is an optimization over `DataConfig::createFromConfig()`, not
     * the declaration's authority. A database query failure while reading that cache can
     * therefore fall back to the same uncached builder Spatie uses when caching is disabled.
     * Other failures still reach {@see spatieProperty()} and fail loudly: a broken Data
     * declaration must never silently publish reflection-derived wire names.
     */
    protected function spatieDataConfig(Container $container): DataConfig
    {
        if ($this->spatieDataConfig !== null) {
            return $this->spatieDataConfig;
        }

        try {
            return $this->spatieDataConfig = $container->make(DataConfig::class);
        } catch (QueryException) {
            $config = $container->make('config')->get('data', []);

            return $this->spatieDataConfig = DataConfig::createFromConfig(
                is_array($config) ? $config : [],
            );
        }
    }

    protected function inferExample(array $schema): mixed
    {
        $format = $schema['format'] ?? null;
        $example = match ($format) {
            'email' => 'user@example.com',
            'uri' => 'https://example.com',
            'uuid' => '00000000-0000-0000-0000-000000000000',
            'date-time' => '2024-01-01T00:00:00Z',
            default => null,
        };
        if ($example !== null) {
            return $example;
        }

        if (! empty($schema['enum'])) {
            return $schema['enum'][0];
        }

        // No baseline example for a bare-typed leaf. The former placeholders (`'string'`, `0`,
        // `true`, `[]`) were the type name echoed back — they carry no information, and a form
        // renderer (RJSF) turns a lone `examples` entry into a phantom `<datalist>` dropdown on
        // what should be a plain text/number input. Only format- and enum-derived examples above
        // (email, uri, uuid, date-time, first enum) are meaningful, so only those are emitted.
        return null;
    }

    /**
     * The document `$id`.
     *
     * Opt-in versioning: a class implementing {@see SchemaIdentity} emits an
     * absolute versioned URI carried natively in `$id`
     * (`<base_uri>/<schemaName>/<schemaVersion>`). Any other class keeps the
     * historical short-name `$id` — unchanged, backward compatible.
     */
    protected function generateId(ReflectionClass $class): string
    {
        return $this->versionedId($class) ?? $class->getShortName();
    }

    /**
     * The absolute versioned `$id` for a class that opts into versioning, or
     * null when it does not implement {@see SchemaIdentity} — or when this host
     * has opted out of versioned identity with `base_uri => false`.
     *
     * `base_uri` is deliberately tri-state and has NO default: a `$id` names the
     * origin that serves the schema, so the authority belongs to the host, never
     * to this package. Unconfigured is a decision nobody has made yet, and an
     * `$id` is write-once — so it throws rather than guessing.
     * See {@see MissingSchemaBaseUri}.
     */
    protected function versionedId(ReflectionClass $class): ?string
    {
        if (! $class->implementsInterface(SchemaIdentity::class)) {
            return null;
        }

        $base = $this->config['base_uri'] ?? null;

        // Opted out: fall back to the short-name `$id`, exactly as if the class
        // had never implemented SchemaIdentity.
        if ($base === false) {
            return null;
        }

        if (! is_string($base) || trim($base) === '') {
            throw new MissingSchemaBaseUri($class->getName(), $this->config['base_uri_hint'] ?? null);
        }

        // Declared, but not an ORIGIN. `/schemas` clears the guard above and mints a relative `$id`
        // that opis cannot parse — see {@see NonAbsoluteSchemaBaseUri} and ticket 112. Checked here,
        // on the identity half, because this is the line that would freeze it.
        if (! SchemaAuthority::isAbsolute($base)) {
            throw new NonAbsoluteSchemaBaseUri($class->getName(), $base);
        }

        $name = $class->getName();

        // The concatenation used to live here, spelled by hand. It is the SAME grammar
        // {@see \Schemastud\DataSchemas\Ids\RelativeSchemaIdParser} declares — a relative ref
        // completed by the declared authority — and beam-facade ticket 140 routes it through the
        // seam so there is one implementation of it rather than two drifting beside each other
        // (the reason {@see SchemaAuthority} exists, one tier down).
        //
        // Output is unchanged for every state a class reaches here in: the three guards above have
        // already ruled out `false`, unset and non-origin, so the parser only ever sees the
        // absolute-authority branch on this path. The guards stay HERE rather than moving into the
        // parser because they name the CLASS whose `$id` was about to be frozen, which is the fact
        // the author can act on; the parser's own throw names the ref, because a ref has no class.
        return $this->idResolver($base)->resolveId(
            trim($name::schemaName(), '/').'/'.$name::schemaVersion()
        );
    }

    /**
     * The ref-grammar seam, built from the authority this generator is actually minting under.
     *
     * The base is passed IN rather than read from config, because a generator may be constructed
     * with an explicit config array (tests do, and so does any host generating under a non-default
     * authority) — reading `config()` here would silently ignore it. The parser list does come from
     * config, because that is where packages append.
     */
    protected function idResolver(string|bool|null $base): SchemaIdResolver
    {
        return new SchemaIdResolver(
            $base,
            $this->config['id_parsers'] ?? $this->idParserConfigFromContainer(),
        );
    }

    /**
     * Read the registered ref grammars from a booted container, tolerating its absence — the
     * generator is constructed bare in unit tests.
     *
     * @return array<int, mixed>
     */
    protected function idParserConfigFromContainer(): array
    {
        if (! function_exists('config')) {
            return [];
        }

        try {
            $configured = config('data-schemas.id_parsers');
        } catch (\Throwable) {
            return [];
        }

        return is_array($configured) ? array_values($configured) : [];
    }

    /**
     * The display-text hook for the text written outside the property-strategy loop (class and enum titles, a class's
     * description, enum case labels). The identity default leaves output unchanged; a package above this one binds
     * {@see SchemaText} to translate it. Resolved once per generator.
     */
    protected function text(): SchemaText
    {
        return $this->text ??= IdentitySchemaText::current();
    }

    protected function getClassTitle(ReflectionClass $class): ?string
    {
        $titleAttrs = $class->getAttributes(Title::class);

        return ! empty($titleAttrs) ? $titleAttrs[0]->newInstance()->value : null;
    }

    protected function getClassDescription(ReflectionClass $class): ?string
    {
        $descAttrs = $class->getAttributes(Description::class);

        return ! empty($descAttrs) ? $descAttrs[0]->newInstance()->value : null;
    }

    /**
     * Resolve the ordered property strategies for this generator.
     *
     * Resolution order: an explicit `strategies` config slot wins; otherwise the
     * app's `config('data-schemas.strategies')` (where downstream packages append
     * their own); falling back to the built-in default set when no container is
     * available (the generator is constructed bare in unit tests). String entries
     * are resolved to instances via the container when present, else `new`.
     *
     * @return array<int, SchemaStrategy>
     */
    protected function strategies(): array
    {
        if ($this->resolvedStrategies !== null) {
            return $this->resolvedStrategies;
        }

        $configured = $this->config['strategies'] ?? $this->strategyConfigFromContainer();

        if (! is_array($configured)) {
            $configured = $this->defaultStrategies();
        }

        $this->resolvedStrategies = array_values(array_filter(array_map(
            fn ($strategy) => $this->resolveStrategy($strategy),
            $configured
        )));

        return $this->resolvedStrategies;
    }

    /**
     * The built-in default strategy set, used when no config is reachable.
     *
     * @return array<int, class-string<SchemaStrategy>>
     */
    protected function defaultStrategies(): array
    {
        return [
            ValidationAttributeStrategy::class,
            // Versioned-only migration vocabulary projection; a no-op for any
            // class that does not opt into SchemaIdentity, so the default set
            // never changes non-migration schema output.
            MigrationAttributesStrategy::class,
            // Generic #[Keyword('x-…', value)] projection; a no-op for
            // properties without the attribute.
            KeywordAttributesStrategy::class,
        ];
    }

    /**
     * Read the configured strategies from a booted container, tolerating its
     * absence (bare unit tests construct the generator without one).
     *
     * @return array<int, mixed>|null
     */
    protected function strategyConfigFromContainer(): ?array
    {
        if (! function_exists('config')) {
            return $this->defaultStrategies();
        }

        try {
            $configured = config('data-schemas.strategies');
        } catch (\Throwable) {
            return $this->defaultStrategies();
        }

        return is_array($configured) ? $configured : $this->defaultStrategies();
    }

    protected function resolveStrategy(SchemaStrategy|string $strategy): ?SchemaStrategy
    {
        if ($strategy instanceof SchemaStrategy) {
            return $strategy;
        }

        if (function_exists('app')) {
            try {
                $resolved = app($strategy);
                if ($resolved instanceof SchemaStrategy) {
                    return $resolved;
                }
            } catch (\Throwable) {
                // Fall through to a plain instantiation.
            }
        }

        return class_exists($strategy) ? new $strategy : null;
    }

    protected function schemaHasType(array $schema, string $needle): bool
    {
        $type = $schema['type'] ?? null;

        return $type === $needle || (is_array($type) && in_array($needle, $type, true));
    }
}
