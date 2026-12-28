<?php

namespace ResourceTs\DTO;

class ResourceDefinition
{
    /**
     * @param  string  $className  Fully qualified PHP class name
     * @param  string  $typeName  TypeScript type name
     * @param  FieldDefinition[]  $fields
     * @param  string[]  $unknownFields  Names of the fields whose type could not be inferred
     * @param  bool  $complete  Whether every field of the resource could be determined
     */
    public function __construct(
        public readonly string $className,
        public readonly string $typeName,
        public readonly array $fields,
        public readonly array $unknownFields = [],
        public readonly bool $complete = true,
    ) {}
}
