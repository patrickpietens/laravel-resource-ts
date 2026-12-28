<?php

namespace ResourceTs\Analyzers;

use Illuminate\Database\Eloquent\Model;
use ReflectionClass;
use ResourceTs\Attributes\Typescript;
use ResourceTs\DTO\InferredType;
use ResourceTs\Support\SourceFile;
use ResourceTs\TypeMapper;

/**
 * Finds the model behind a resource and what is known about its attributes.
 */
class ModelResolver
{
    /** @var array<string, string> */
    protected array $problems = [];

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
        foreach ($this->timestamps($model) as $column) {
            $casts[$column] ??= 'datetime';
        }

        return $casts;
    }

    /**
     * Read the types of the columns in the model's table.
     *
     * @return array<string, InferredType>
     */
    public function columns(?object $model): array
    {
        if (! $model instanceof Model || ! config('resource-ts.read_database', true)) {
            return [];
        }

        $name = $model->getConnectionName() ?? config('database.default');

        // Don't wait for the same unreachable database again
        if (isset($this->problems[$name])) {
            return [];
        }

        try {
            $connection = $model->getConnection();
            $columns = $connection->getSchemaBuilder()->getColumns($model->getTable());
            $driver = $connection->getDriverName();
        } catch (\Throwable $exception) {
            $reason = ($exception->getPrevious() ?? $exception)->getMessage();
            $this->problems[$name] = "Could not read the [{$name}] database: {$reason}";

            return [];
        }

        if ($columns === []) {
            $this->problems["{$name}.{$model->getTable()}"] = "Table [{$model->getTable()}] was not found in the [{$name}] database.";
        }

        $timestamps = $this->timestamps($model);
        $types = [];

        foreach ($columns as $column) {
            // An accessor can return something else than the column holds
            if ($model->hasAnyGetMutator($column['name'])) {
                continue;
            }

            $types[$column['name']] = new InferredType(
                TypeMapper::fromColumn($column['type_name'], $driver) ?? 'unknown',
                // Laravel's migrations make timestamps nullable, but Eloquent always fills them
                nullable: $column['nullable'] && ! in_array($column['name'], $timestamps, true),
            );
        }

        return $types;
    }

    /**
     * List what went wrong while reading the database.
     *
     * @return string[]
     */
    public function problems(): array
    {
        return array_values($this->problems);
    }

    /**
     * @return string[]
     */
    protected function timestamps(object $model): array
    {
        return $model instanceof Model && $model->usesTimestamps()
            ? array_filter([$model->getCreatedAtColumn(), $model->getUpdatedAtColumn()])
            : [];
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
