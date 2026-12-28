<?php

namespace ResourceTs\Support;

/**
 * Helpers for reading and writing TypeScript type expressions.
 */
class TypeSyntax
{
    /**
     * Split a type on its top-level union separators.
     *
     * Separators inside brackets or string literals are left alone, so
     * `Array<string | null> | number` yields two members, not three.
     *
     * @return string[]
     */
    public static function splitUnion(string $type): array
    {
        $members = [];
        $current = '';
        $depth = 0;
        $quote = null;
        $length = strlen($type);

        for ($i = 0; $i < $length; $i++) {
            $char = $type[$i];

            if ($quote !== null) {
                $current .= $char;

                if ($char === '\\' && $i + 1 < $length) {
                    $current .= $type[++$i];
                } elseif ($char === $quote) {
                    $quote = null;
                }

                continue;
            }

            if ($char === '>' && $i > 0 && $type[$i - 1] === '=') {
                // A top-level function type owns everything after its arrow
                if ($depth === 0) {
                    return [trim($type)];
                }
            } elseif (in_array($char, ['"', "'", '`'], true)) {
                $quote = $char;
            } elseif (in_array($char, ['(', '[', '{', '<'], true)) {
                $depth++;
            } elseif (in_array($char, [')', ']', '}', '>'], true)) {
                $depth--;
            } elseif ($char === '|' && $depth === 0) {
                $members[] = trim($current);
                $current = '';

                continue;
            }

            $current .= $char;
        }

        $members[] = trim($current);

        return array_values(array_filter($members, fn (string $member) => $member !== ''));
    }

    /**
     * Quote a property name when it is not a valid TypeScript identifier.
     */
    public static function propertyName(string $name): string
    {
        return preg_match('/^[A-Za-z_$][\w$]*$/D', $name) ? $name : static::literal($name);
    }

    /**
     * Write a PHP scalar as a TypeScript literal.
     */
    public static function literal(string|int $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * List the type names a type expression refers to.
     *
     * @return string[]
     */
    public static function references(string $type): array
    {
        $withoutStrings = preg_replace('/"(?:\\\\.|[^"\\\\])*"|\'(?:\\\\.|[^\'\\\\])*\'/', '""', $type) ?? $type;

        // Identifiers followed by a colon are property names, not types
        preg_match_all('/(?<![\w$.])[A-Za-z_$][\w$]*(?![\w$]|\s*\??\s*:)/', $withoutStrings, $matches);

        return array_values(array_unique($matches[0]));
    }
}
