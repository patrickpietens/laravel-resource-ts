<?php

namespace ResourceTs\DTO;

class ArrayShape
{
    /**
     * @param  array<string, InferredType>  $fields
     * @param  bool  $complete  Whether every key of the array could be determined
     */
    public function __construct(
        public readonly array $fields = [],
        public readonly bool $complete = true,
    ) {}

    public static function unknown(): self
    {
        return new self([], false);
    }

    /**
     * Combine the shapes an array can have into one.
     *
     * Fields that are missing from any of the shapes become optional.
     */
    public static function union(self ...$shapes): self
    {
        $complete = array_reduce($shapes, fn (bool $carry, self $shape) => $carry && $shape->complete, true);

        // A shape we know nothing about says nothing about which keys are optional
        $known = array_filter($shapes, fn (self $shape) => $shape->complete || $shape->fields !== []);

        $fields = [];

        foreach ($known as $shape) {
            foreach ($shape->fields as $name => $type) {
                $fields[$name][] = $type;
            }
        }

        return new self(
            array_map(function (array $types) use ($known) {
                $type = InferredType::union(...$types);

                return count($types) < count($known) ? $type->withOptional() : $type;
            }, $fields),
            $complete,
        );
    }

    public function optional(): self
    {
        return new self(
            array_map(fn (InferredType $type) => $type->withOptional(), $this->fields),
            $this->complete,
        );
    }

    /**
     * @return FieldDefinition[]
     */
    public function toFields(): array
    {
        $fields = [];

        foreach ($this->fields as $name => $type) {
            $fields[] = $type->toField((string) $name);
        }

        return $fields;
    }

    public function toInlineType(): string
    {
        $declarations = array_map(fn (FieldDefinition $field) => $field->toDeclaration(), $this->toFields());

        return '{ '.implode('; ', $declarations).' }';
    }
}
