<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use ResourceTs\Analyzers\AttributeAnalyzer;
use ResourceTs\Analyzers\ResourceAnalyzer;
use ResourceTs\Analyzers\StaticAnalyzer;
use ResourceTs\DTO\FieldDefinition;
use ResourceTs\Tests\Fixtures\App\AccountResource;
use ResourceTs\Tests\Fixtures\App\ChildResource;
use ResourceTs\Tests\Fixtures\App\InheritingResource;
use ResourceTs\Tests\Fixtures\App\PatternsResource;
use ResourceTs\Tests\Fixtures\Database\ColumnsResource;
use ResourceTs\Tests\Fixtures\Gaps\RelationsResource;
use ResourceTs\Tests\Fixtures\Models\Account;

function declarations(string $resourceClass): array
{
    $definition = (new ResourceAnalyzer(new StaticAnalyzer, new AttributeAnalyzer))->analyze($resourceClass);

    return array_map(fn (FieldDefinition $field) => $field->toDeclaration(), $definition->fields);
}

it('combines return statements and resolves casts from an imported mixin', function () {
    expect(declarations(AccountResource::class))->toBe([
        'flag: boolean',
        'compact?: number',
        'price?: string',
        'secret?: unknown[] | Record<string, unknown>',
        'status?: "draft" | "published"',
        'status_value?: "draft" | "published" | null',
        'statuses?: ("draft" | "published")[]',
        'closed_at?: string',
    ]);
});

it('infers optional, nullable and nested values', function () {
    expect(declarations(PatternsResource::class))->toBe([
        '"kebab-key": number',
        'overridden?: string',
        'coalesce_null: boolean | null',
        'coalesce_value: boolean | string',
        'when_default: number | string',
        'when_null?: null',
        'when_has?: boolean',
        'when_counted?: number',
        'when_pivot?: number',
        'unless?: string',
        'loaded_new?: CustomAccount | null',
        'loaded_list?: CustomAccount[]',
        'nested: { id: number; tags: string[]; extra?: number }',
        'mixed_list: (string | null)[]',
        'spread: number',
        'merged: number',
        'merged_when?: number',
        'closed_at: string',
        'overridden_list: Array<string | null>',
        'overridden_null: string | null',
    ]);
});

it('allows null for single relations, but not for lists or the model itself', function () {
    expect(declarations(RelationsResource::class))->toBe([
        'owner: CustomAccount | null',
        'new_owner: CustomAccount | null',
        'loaded_owner?: CustomAccount | null',
        'loaded_accounts?: CustomAccount[]',
        'accounts: CustomAccount[]',
        'same: CustomAccount',
        'fixed: CustomAccount',
        'created_at: string',
        'updated_at: string',
    ]);
});

it('matches the json laravel returns for empty relations', function () {
    $account = (new Account)->setRelation('owner', null)->setRelation('accounts', collect());

    expect((new RelationsResource($account))->resolve(request()))
        ->loaded_owner->toBeNull()
        ->and(json_decode((new RelationsResource($account))->toJson(), true))
        ->toMatchArray(['owner' => null, 'new_owner' => null, 'loaded_owner' => null, 'loaded_accounts' => []]);
});

it('includes fields from parent resources', function () {
    expect(declarations(InheritingResource::class))->toBe(['parent: number']);
    expect(declarations(ChildResource::class))->toBe(['parent: number', 'child: boolean']);
});

it('reads column types and nullability from the database', function () {
    config([
        'database.default' => 'testing',
        'database.connections.testing' => ['driver' => 'sqlite', 'database' => ':memory:'],
    ]);

    Schema::create('accounts', function (Blueprint $table) {
        $table->id();
        $table->boolean('flag');
        $table->timestamp('closed_at')->nullable();
        $table->string('name');
        $table->text('bio')->nullable();
        $table->integer('visits');
        $table->string('nickname')->nullable();
        $table->binary('avatar');
        $table->timestamps();
    });

    expect(declarations(AccountResource::class))
        ->toContain('flag: boolean')
        ->toContain('closed_at?: string | null');

    expect(declarations(ColumnsResource::class))->toBe([
        'name: string',
        'bio: string | null',
        'visits: number',
        'nickname: unknown',
        'avatar: unknown',
        'missing: unknown',
        'has_bio?: string | null',
        'created_at: string',
    ]);

    config(['resource-ts.read_database' => false]);

    expect(declarations(ColumnsResource::class))->toContain('name: unknown', 'created_at: string');
});
