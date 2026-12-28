# Changelog

All notable changes to `laravel-resource-ts` will be documented in this file.

## v0.2.0 - 2026-12-28

### Added

- Fields without a cast get their type from the database column, on SQLite, MySQL, MariaDB and PostgreSQL. When the database can't be read, the command shows a warning and uses the casts alone.

### Changed

- The `read_database` setting replaces `nullable_from_database` and is on by default, so nullable columns now get `| null` unless you turn it off. If you published the config file, replace the old setting.
- `created_at` and `updated_at` never get `| null`, because Eloquent always fills them.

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
