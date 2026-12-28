<?php

namespace ResourceTs\Analyzers;

/**
 * What the static analyzer knows about the method it is reading.
 */
class AnalysisContext
{
    /**
     * @param  string  $resourceClass  The resource being analyzed
     * @param  string  $declaringClass  The class that declares the method being read
     * @param  array<string, string>  $casts
     * @param  string[]  $nullableColumns
     */
    public function __construct(
        public readonly string $resourceClass,
        public readonly string $declaringClass,
        public readonly array $casts = [],
        public readonly array $nullableColumns = [],
    ) {}

    public function in(string $declaringClass): self
    {
        return new self($this->resourceClass, $declaringClass, $this->casts, $this->nullableColumns);
    }
}
