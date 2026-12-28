<?php

namespace ResourceTs\Support;

use ReflectionClass;
use ResourceTs\Attributes\Typescript;

class TypeName
{
    /**
     * Determine the TypeScript type name for a resource class.
     */
    public static function for(string $resourceClass): string
    {
        $attributes = (new ReflectionClass($resourceClass))->getAttributes(Typescript::class);
        $customName = $attributes === [] ? null : $attributes[0]->newInstance()->name;

        // Explicit name from attribute takes priority
        if ($customName !== null) {
            return $customName;
        }

        $shortName = class_basename($resourceClass);
        $stripSuffix = config('resource-ts.strip_resource_suffix', true);

        if ($stripSuffix && $shortName !== 'Resource' && str_ends_with($shortName, 'Resource')) {
            $shortName = substr($shortName, 0, -8);
        }

        return $shortName;
    }
}
