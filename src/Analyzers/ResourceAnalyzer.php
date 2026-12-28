<?php

namespace ResourceTs\Analyzers;

use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\File;
use ReflectionClass;
use ResourceTs\DTO\FieldDefinition;
use ResourceTs\DTO\ResourceDefinition;
use ResourceTs\Support\SourceFile;
use ResourceTs\Support\TypeName;

class ResourceAnalyzer
{
    public function __construct(
        protected StaticAnalyzer $staticAnalyzer,
        protected AttributeAnalyzer $attributeAnalyzer,
    ) {}

    /**
     * Analyze a single resource class and return its definition.
     */
    public function analyze(string $resourceClass): ResourceDefinition
    {
        // Get fields from static analysis
        $shape = $this->staticAnalyzer->analyzeShape($resourceClass);
        $staticFields = $shape->toFields();

        // Get attribute overrides
        $attributeFields = $this->attributeAnalyzer->analyze($resourceClass);
        $attribute = $this->attributeAnalyzer->getAttribute($resourceClass);

        // Merge: attribute overrides take precedence over static analysis
        $fields = $this->mergeFields($staticFields, $attributeFields);

        // Apply exclusions from attribute
        if ($attribute !== null && ! empty($attribute->exclude)) {
            $fields = array_values(array_filter(
                $fields,
                fn (FieldDefinition $field) => ! in_array($field->name, $attribute->exclude),
            ));
        }

        $overridden = array_column($attributeFields, 'name');
        $unknownFields = array_filter(
            $fields,
            fn (FieldDefinition $field) => $field->typescriptType === 'unknown' && ! in_array($field->name, $overridden, true),
        );

        // Overrides for fields the analyzer didn't find show that the gap is known
        $addsFields = array_diff($overridden, array_column($staticFields, 'name')) !== [];

        return new ResourceDefinition(
            className: $resourceClass,
            typeName: TypeName::for($resourceClass),
            fields: $fields,
            unknownFields: array_column($unknownFields, 'name'),
            complete: $shape->complete || $addsFields,
        );
    }

    /**
     * Discover and analyze all resource classes from configured paths.
     *
     * @return ResourceDefinition[]
     */
    public function analyzeAll(): array
    {
        $definitions = array_map($this->analyze(...), $this->discoverAll());

        if (config('resource-ts.sort_types', true)) {
            usort($definitions, fn (ResourceDefinition $a, ResourceDefinition $b) => strcmp($a->typeName, $b->typeName));
        }

        return $definitions;
    }

    /**
     * Map every resource class in the configured paths to its TypeScript type name.
     *
     * @return array<string, string>
     */
    public function typeNames(): array
    {
        $names = [];

        foreach ($this->discoverAll() as $class) {
            $names[$class] = TypeName::for($class);
        }

        return $names;
    }

    /**
     * Discover the resource classes in all configured paths.
     *
     * @return string[]
     */
    protected function discoverAll(): array
    {
        $classes = [];

        foreach (config('resource-ts.paths', []) as $path) {
            if (is_dir($path)) {
                array_push($classes, ...$this->discoverResourceClasses($path));
            }
        }

        return array_values(array_unique($classes));
    }

    /**
     * Discover all JsonResource subclasses in a directory.
     *
     * @return string[]
     */
    protected function discoverResourceClasses(string $path): array
    {
        $classes = [];

        $files = File::allFiles($path);

        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            foreach (SourceFile::parse($file->getRealPath())->classNames() as $className) {
                if (! is_subclass_of($className, JsonResource::class)) {
                    continue;
                }

                if ((new ReflectionClass($className))->isAbstract()) {
                    continue;
                }

                $classes[] = $className;
            }
        }

        return $classes;
    }

    /**
     * Merge static analysis fields with attribute overrides.
     *
     * Attribute overrides take precedence for any field that exists in both.
     *
     * @param  FieldDefinition[]  $staticFields
     * @param  FieldDefinition[]  $attributeFields
     * @return FieldDefinition[]
     */
    protected function mergeFields(array $staticFields, array $attributeFields): array
    {
        $merged = [];

        // Index attribute fields by name for quick lookup
        $overridesByName = [];
        foreach ($attributeFields as $field) {
            $overridesByName[$field->name] = $field;
        }

        // Apply overrides to static fields
        foreach ($staticFields as $field) {
            $override = $overridesByName[$field->name] ?? null;

            // An override replaces the type, but the field can still be absent
            $merged[] = $override === null ? $field : new FieldDefinition(
                name: $field->name,
                typescriptType: $override->typescriptType,
                optional: $field->optional,
                nullable: $override->nullable,
            );
            unset($overridesByName[$field->name]);
        }

        // Append any attribute-only fields (not found in static analysis)
        foreach ($overridesByName as $field) {
            $merged[] = $field;
        }

        return $merged;
    }
}
