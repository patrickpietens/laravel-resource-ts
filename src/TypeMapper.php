<?php

namespace ResourceTs;

use BackedEnum;
use Illuminate\Database\Eloquent\Casts\AsArrayObject;
use Illuminate\Database\Eloquent\Casts\AsCollection;
use Illuminate\Database\Eloquent\Casts\AsEncryptedArrayObject;
use Illuminate\Database\Eloquent\Casts\AsEncryptedCollection;
use Illuminate\Database\Eloquent\Casts\AsEnumArrayObject;
use Illuminate\Database\Eloquent\Casts\AsEnumCollection;
use Illuminate\Database\Eloquent\Casts\AsStringable;
use ResourceTs\DTO\InferredType;
use ResourceTs\Support\TypeSyntax;

class TypeMapper
{
    /**
     * A PHP array serializes to a JSON list or object, depending on its keys.
     */
    public const JSON_ARRAY = 'unknown[] | Record<string, unknown>';

    /**
     * Eloquent cast types to TypeScript types.
     *
     * @var array<string, string>
     */
    protected static array $castMap = [
        'int' => 'number',
        'integer' => 'number',
        'float' => 'number',
        'double' => 'number',
        'real' => 'number',
        'string' => 'string',
        'bool' => 'boolean',
        'boolean' => 'boolean',
        'date' => 'string',
        'datetime' => 'string',
        'immutable_date' => 'string',
        'immutable_datetime' => 'string',
        'timestamp' => 'number',
        'array' => self::JSON_ARRAY,
        'json' => 'unknown',
        'object' => 'Record<string, unknown>',
        'collection' => self::JSON_ARRAY,
        'decimal' => 'string',
        'encrypted' => 'string',
        'hashed' => 'string',
    ];

    /**
     * Laravel's class-based casts to TypeScript types.
     *
     * @var array<class-string, string>
     */
    protected static array $classCastMap = [
        AsArrayObject::class => self::JSON_ARRAY,
        AsCollection::class => self::JSON_ARRAY,
        AsEncryptedArrayObject::class => self::JSON_ARRAY,
        AsEncryptedCollection::class => self::JSON_ARRAY,
        AsStringable::class => 'string',
    ];

    /**
     * PHP scalar type names to TypeScript types.
     *
     * @var array<string, string>
     */
    protected static array $phpTypeMap = [
        'int' => 'number',
        'integer' => 'number',
        'float' => 'number',
        'double' => 'number',
        'string' => 'string',
        'bool' => 'boolean',
        'boolean' => 'boolean',
        'array' => 'unknown[]',
        'null' => 'null',
        'mixed' => 'unknown',
        'void' => 'void',
    ];

    /**
     * Map an Eloquent cast type to a TypeScript type.
     */
    public static function fromCast(string $cast): string
    {
        // Handle parameterized casts like "decimal:2" or "encrypted:array"
        [$baseCast, $parameter] = explode(':', $cast, 2) + [1 => ''];

        if (enum_exists($baseCast)) {
            return static::fromEnum($baseCast);
        }

        if (in_array($baseCast, [AsEnumCollection::class, AsEnumArrayObject::class], true)) {
            $enumType = enum_exists($parameter) ? static::fromEnum($parameter) : 'unknown';

            return (new InferredType($enumType))->toListType();
        }

        if (isset(static::$classCastMap[$baseCast])) {
            return static::$classCastMap[$baseCast];
        }

        // An encrypted cast yields the type it decrypts to
        if (strtolower($baseCast) === 'encrypted' && $parameter !== '') {
            return static::fromCast($parameter);
        }

        return static::$castMap[strtolower($baseCast)] ?? 'unknown';
    }

    /**
     * Map a database column to the type of the value PHP reads from it.
     */
    public static function fromColumn(string $typeName, string $driver): ?string
    {
        // SQL Server returns numbers as strings or numbers, depending on the connection's options
        if (! in_array($driver, ['sqlite', 'mysql', 'mariadb', 'pgsql'], true)) {
            return null;
        }

        return match (strtolower($typeName)) {
            'tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint', 'int2', 'int4', 'int8' => 'number',
            'float', 'double', 'real' => 'number',
            // PostgreSQL's floats are strings before PHP 8.4
            'float4', 'float8' => PHP_VERSION_ID >= 80400 ? 'number' : 'string',
            'decimal', 'numeric' => $driver === 'sqlite' ? 'number' : 'string',
            'bool' => 'boolean',
            'char', 'bpchar', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext', 'enum', 'set' => 'string',
            'json', 'jsonb', 'uuid', 'inet', 'inet4', 'inet6', 'cidr', 'macaddr', 'macaddr8' => 'string',
            'date', 'time', 'timetz', 'datetime', 'timestamp', 'timestamptz', 'year' => 'string',
            default => null,
        };
    }

    /**
     * Map a backed enum to a union of its values.
     */
    public static function fromEnum(string $enum): string
    {
        // Enums without values cannot be serialized to JSON
        if (! is_subclass_of($enum, BackedEnum::class) || $enum::cases() === []) {
            return 'unknown';
        }

        return implode(' | ', array_map(
            fn (BackedEnum $case) => TypeSyntax::literal($case->value),
            $enum::cases(),
        ));
    }

    /**
     * Map a PHP type name to a TypeScript type.
     */
    public static function fromPhpType(string $phpType): string
    {
        $lower = strtolower($phpType);

        return static::$phpTypeMap[$lower] ?? 'unknown';
    }

    /**
     * Resolve a TypeScript type from model casts for a given property.
     *
     * @param  array<string, string>  $casts
     */
    public static function fromModelProperty(string $property, array $casts): ?string
    {
        if (! isset($casts[$property])) {
            return null;
        }

        return static::fromCast($casts[$property]);
    }
}
