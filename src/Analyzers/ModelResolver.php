<?php

namespace ResourceTs\Analyzers;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use ReflectionClass;
use ResourceTs\Attributes\Typescript;
use ResourceTs\Support\SourceFile;

/**
 * Finds the model behind a resource and what is known about its attributes.
 */
class ModelResolver
{
    /**
     * Resolve the model from the resource, or else from its parent classes.
     */
    public function resolve(string $resourceClass): ?object
    {
        if (! config('resource-ts.auto_discover_models', true)) {
            return null;
        }

        $reflection = new ReflectionClass($resourceClass);

        do {
            $modelClass = $this->fromAttribute($reflection) ?? $this->fromMixin($reflection);

            if ($modelClass !== null) {
                try {
                    return new $modelClass;
                } catch (\Throwable) {
                    return null;
                }
            }
        } while ($reflection = $reflection->getParentClass());

        return null;
    }

    /**
     * @return array<string, string>
     */
    public function casts(?object $model): array
    {
        if ($model === null || ! method_exists($model, 'getCasts')) {
            return [];
        }

        $casts = $model->getCasts();

        // Eloquent handles its timestamps as dates without listing them as casts
        if ($model instanceof Model && $model->usesTimestamps()) {
            foreach (array_filter([$model->getCreatedAtColumn(), $model->getUpdatedAtColumn()]) as $column) {
                $casts[$column] ??= 'datetime';
            }
        }

        return $casts;
    }

    /**
     * List the nullable columns of the model's table.
     *
     * @return string[]
     */
    public function nullableColumns(?object $model): array
    {
        if (! $model instanceof Model || ! config('resource-ts.nullable_from_database', false)) {
            return [];
        }

        $columns = Schema::connection($model->getConnectionName())->getColumns($model->getTable());

        return array_column(array_filter($columns, fn (array $column) => $column['nullable']), 'name');
    }

    /**
     * @param  ReflectionClass<object>  $reflection
     */
    protected function fromAttribute(ReflectionClass $reflection): ?string
    {
        $attributes = $reflection->getAttributes(Typescript::class);
        $modelClass = $attributes === [] ? null : $attributes[0]->newInstance()->model;

        return $modelClass !== null && class_exists($modelClass) ? $modelClass : null;
    }

    /**
     * @param  ReflectionClass<object>  $reflection
     */
    protected function fromMixin(ReflectionClass $reflection): ?string
    {
        $docComment = $reflection->getDocComment();
        $filePath = $reflection->getFileName();

        if ($docComment === false || $filePath === false || ! preg_match_all('/@mixin\s+([\w\\\\]+)/', $docComment, $matches)) {
            return null;
        }

        $source = SourceFile::parse($filePath);

        foreach ($matches[1] as $name) {
            // Fall back to the name as written, for full names without a leading backslash
            foreach ([$source->resolveClassName($name), $name] as $candidate) {
                if (class_exists($candidate)) {
                    return $candidate;
                }
            }
        }

        return null;
    }
}
