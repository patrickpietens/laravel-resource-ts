<?php

namespace ResourceTs\Commands;

use Illuminate\Console\Command;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\File;
use ResourceTs\Analyzers\AttributeAnalyzer;
use ResourceTs\Analyzers\ResourceAnalyzer;
use ResourceTs\Analyzers\StaticAnalyzer;
use ResourceTs\DTO\ResourceDefinition;
use ResourceTs\TypescriptGenerator;

class GenerateTypescriptCommand extends Command
{
    public $signature = 'typescript:generate
                        {--output= : Output directory path (overrides config)}
                        {--resource= : Generate for a specific resource class only}
                        {--separate-files : Generate a separate file for each resource type}
                        {--single-file : Write all types to a single file}';

    public $description = 'Generate TypeScript type definitions from Laravel API Resources';

    public function handle(): int
    {
        if ($this->option('separate-files') && $this->option('single-file')) {
            $this->components->error('The --separate-files and --single-file options cannot be combined.');

            return self::FAILURE;
        }

        $separateFiles = ! $this->option('single-file')
            && ($this->option('separate-files') || config('resource-ts.separate_files', false));

        // The single file holds every type, so writing one resource would drop the others
        if ($this->option('resource') !== null && ! $separateFiles) {
            $this->components->error('The --resource option only works with separate files. Add --separate-files, or leave out --resource to generate all types.');

            return self::FAILURE;
        }

        $this->components->info('Generating TypeScript definitions...');

        $staticAnalyzer = new StaticAnalyzer;
        $analyzer = new ResourceAnalyzer(
            $staticAnalyzer,
            new AttributeAnalyzer,
        );

        $resourceClass = $this->option('resource');

        if ($resourceClass !== null) {
            if (! class_exists($resourceClass)) {
                $this->components->error("Class [{$resourceClass}] does not exist.");

                return self::FAILURE;
            }

            if (! is_subclass_of($resourceClass, JsonResource::class)) {
                $this->components->error("Class [{$resourceClass}] is not an API Resource.");

                return self::FAILURE;
            }

            $definitions = [$analyzer->analyze($resourceClass)];
        } else {
            $definitions = $analyzer->analyzeAll();
        }

        if (empty($definitions)) {
            $this->components->warn('No API Resources found.');

            return self::SUCCESS;
        }

        $generator = new TypescriptGenerator;
        $typeNames = $analyzer->typeNames();

        if ($this->reportNameConflicts($definitions, $typeNames)) {
            return self::FAILURE;
        }

        $outputPath = $this->option('output') ?? config('resource-ts.output.path');
        $outputFile = config('resource-ts.output.file');

        // Ensure the output directory exists
        if (! is_dir($outputPath)) {
            File::makeDirectory($outputPath, 0755, true);
        }

        if ($separateFiles) {
            $this->generateSeparateFiles($generator, $definitions, $outputPath, array_values($typeNames));
        } else {
            $this->generateSingleFile($generator, $definitions, $outputPath, $outputFile);
        }

        $count = count($definitions);
        $this->components->info("Generated {$count} ".str('type')->plural($count)." in {$outputPath}");

        $this->table(
            ['Type', 'Fields'],
            collect($definitions)->map(fn ($def) => [
                $def->typeName,
                count($def->fields),
            ])->toArray(),
        );

        foreach ($staticAnalyzer->problems() as $problem) {
            $this->components->warn($problem);
        }

        $this->reportGaps($definitions);

        return self::SUCCESS;
    }

    /**
     * Warn about the fields that could not be determined or typed.
     *
     * @param  ResourceDefinition[]  $definitions
     */
    protected function reportGaps(array $definitions): void
    {
        $hasGaps = false;

        foreach ($definitions as $definition) {
            if (! $definition->complete) {
                $hasGaps = true;
                $this->components->warn("{$definition->typeName}: some fields could not be determined and may be missing.");
            }

            if ($definition->unknownFields !== []) {
                $hasGaps = true;
                $this->components->warn("{$definition->typeName}: no type found for ".implode(', ', $definition->unknownFields).'.');
            }
        }

        if ($hasGaps) {
            $this->line('  Add a cast to the model, or set the types with #[Typescript(overrides: [...])].');
        }
    }

    /**
     * Report resources that would generate a type with the same name.
     *
     * Names are compared case-insensitively, as many file systems do.
     *
     * @param  ResourceDefinition[]  $definitions
     * @param  array<string, string>  $typeNames
     */
    protected function reportNameConflicts(array $definitions, array $typeNames): bool
    {
        $classesByName = [];

        foreach ($definitions as $definition) {
            $typeNames[$definition->className] = $definition->typeName;
        }

        foreach ($typeNames as $class => $name) {
            $classesByName[strtolower($name)][] = $class;
        }

        $hasConflicts = false;

        foreach (array_unique(array_map(fn ($definition) => $definition->typeName, $definitions)) as $name) {
            $classes = $classesByName[strtolower($name)];

            if (count($classes) > 1) {
                $hasConflicts = true;
                $this->components->error(
                    "Type name [{$name}] is used by more than one resource: ".implode(', ', $classes)
                    .'. Set a unique name with #[Typescript(name: ...)].'
                );
            }
        }

        return $hasConflicts;
    }

    /**
     * Generate all types into a single file.
     */
    protected function generateSingleFile(TypescriptGenerator $generator, array $definitions, string $outputPath, string $outputFile): void
    {
        $typescript = $generator->generate($definitions);
        $fullPath = $outputPath.'/'.$outputFile;

        File::put($fullPath, $typescript);
    }

    /**
     * Generate a separate file for each resource definition.
     *
     * @param  ResourceDefinition[]  $definitions
     * @param  string[]  $availableTypes
     */
    protected function generateSeparateFiles(TypescriptGenerator $generator, array $definitions, string $outputPath, array $availableTypes): void
    {
        foreach ($definitions as $definition) {
            $typescript = $generator->generateSingle($definition, $availableTypes);
            $filePath = $outputPath.'/'.$definition->typeName.'.d.ts';

            File::put($filePath, $typescript);
        }
    }
}
