<?php

namespace ResourceTs\DTO;

use ResourceTs\Support\TypeSyntax;

class InferredType
{
    public function __construct(
        public readonly string $type,
        public readonly bool $optional = false,
        public readonly bool $nullable = false,
    ) {}

    public static function unknown(bool $optional = false): self
    {
        return new self('unknown', $optional);
    }

    /**
     * Combine the types a value can have into one.
     *
     * The result is optional when any of the given types is.
     */
    public static function union(self ...$types): self
    {
        $members = [];
        $optional = false;
        $nullable = false;

        foreach ($types as $type) {
            $optional = $optional || $type->optional;
            $nullable = $nullable || $type->nullable;
            array_push($members, ...TypeSyntax::splitUnion($type->type));
        }

        // unknown absorbs every other member
        if (in_array('unknown', $members, true)) {
            return self::unknown($optional);
        }

        $nullable = $nullable || in_array('null', $members, true);
        $members = array_unique(array_filter($members, fn (string $member) => $member !== 'null'));

        return new self($members === [] ? 'null' : implode(' | ', $members), $optional, $nullable);
    }

    public function withOptional(bool $optional = true): self
    {
        return new self($this->type, $optional, $this->nullable);
    }

    public function withoutNull(): self
    {
        return new self($this->type, $this->optional);
    }

    public function toField(string $name): FieldDefinition
    {
        return new FieldDefinition($name, $this->type, $this->optional, $this->nullable);
    }

    /**
     * Build the type of a list holding values of this type.
     */
    public function toListType(): string
    {
        $type = $this->toField('')->toTypeString();

        return count(TypeSyntax::splitUnion($type)) > 1 ? "({$type})[]" : "{$type}[]";
    }
}
