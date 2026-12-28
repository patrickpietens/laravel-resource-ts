# Changelog

All notable changes to `laravel-resource-ts` will be documented in this file.

## v0.1.0 - 2026-12-28

First release, for PHP 8.3 and later with Laravel 12 or 13.

### Added

- `php artisan typescript:generate` turns API Resources into TypeScript types, with one file per type or all types in a single file.
- Type inference from `toArray()`: PHP casts, literals, nested resources, nested arrays, conditional fields, and merged, spread and inherited fields.
- Type inference from the model's casts, including backed enums, through `#[Typescript(model: ...)]` or an `@mixin` docblock.
- Single nested resources are typed as nullable, because Laravel returns `null` for an empty relation.
- Warnings for fields that can't be determined or can only be typed as `unknown`.
- The `#[Typescript]` attribute to rename a type, override field types and exclude fields.
- The `nullable_from_database` setting to add `| null` for nullable columns.

### Known limitations

- Columns without a cast become `unknown`.
- A `toArray()` that returns a variable becomes `Record<string, unknown>`, and so does a `ResourceCollection` class.
