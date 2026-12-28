<?php

use Illuminate\Support\Facades\File;
use ResourceTs\Tests\Fixtures\App\PatternsResource;
use ResourceTs\Tests\Fixtures\Conflicts\AccountResource;

beforeEach(function () {
    $this->output = sys_get_temp_dir().'/resource-ts-'.bin2hex(random_bytes(8));

    config([
        'resource-ts.paths' => [__DIR__.'/../Fixtures/App'],
        'resource-ts.output.path' => $this->output,
    ]);
});

afterEach(function () {
    File::deleteDirectory($this->output);
});

it('writes a file per resource and imports referenced types', function () {
    $this->artisan('typescript:generate')->assertSuccessful();

    $files = array_map(fn ($file) => $file->getFilename(), File::files($this->output));

    expect($files)->toEqualCanonicalizing([
        'Child.d.ts', 'CustomAccount.d.ts', 'Inheriting.d.ts', 'Parent.d.ts', 'Patterns.d.ts',
    ]);
    expect(File::get($this->output.'/Patterns.d.ts'))
        ->toContain("import type { CustomAccount } from './CustomAccount';\n\nexport type Patterns = {");
    expect(File::get($this->output.'/Parent.d.ts'))->not->toContain('import');
});

it('imports referenced types when generating one resource', function () {
    $this->artisan('typescript:generate', ['--resource' => PatternsResource::class])->assertSuccessful();

    expect(File::files($this->output))->toHaveCount(1);
    expect(File::get($this->output.'/Patterns.d.ts'))->toContain("from './CustomAccount'");
});

it('writes a single file without imports', function () {
    $this->artisan('typescript:generate', ['--single-file' => true])->assertSuccessful();

    expect(File::files($this->output))->toHaveCount(1);
    expect(File::get($this->output.'/resources.d.ts'))
        ->toContain('export type CustomAccount = {')
        ->toContain('export type Patterns = {')
        ->not->toContain('import');
});

it('keeps the single file intact when asked for one resource', function (bool $separateFiles, array $options) {
    config(['resource-ts.separate_files' => $separateFiles]);

    $this->artisan('typescript:generate', ['--single-file' => true])->assertSuccessful();
    $before = File::get($this->output.'/resources.d.ts');

    $this->artisan('typescript:generate', ['--resource' => PatternsResource::class, ...$options])->assertFailed();

    expect(File::get($this->output.'/resources.d.ts'))->toBe($before);
})->with([
    'option' => [true, ['--single-file' => true]],
    'config' => [false, []],
]);

it('generates one resource with --separate-files when the config uses a single file', function () {
    config(['resource-ts.separate_files' => false]);

    $this->artisan('typescript:generate', [
        '--resource' => PatternsResource::class,
        '--separate-files' => true,
    ])->assertSuccessful();

    expect(File::exists($this->output.'/Patterns.d.ts'))->toBeTrue();
});

it('fails without writing files when type names conflict', function (array $options) {
    config(['resource-ts.paths' => [__DIR__.'/../Fixtures/Conflicts']]);

    $this->artisan('typescript:generate', $options)->assertFailed();

    expect(is_dir($this->output))->toBeFalse();
})->with([
    'all resources' => [[]],
    'one resource' => [['--resource' => AccountResource::class]],
]);

it('warns about fields it cannot determine or type', function () {
    config(['resource-ts.paths' => [__DIR__.'/../Fixtures/Gaps']]);

    $this->artisan('typescript:generate')
        ->expectsOutputToContain('Unknown: no type found for name.')
        ->expectsOutputToContain('Variable: some fields could not be determined')
        ->doesntExpectOutputToContain('Relations:')
        ->assertSuccessful();
});

it('falls back to casts when the database cannot be read', function (array $connection, string $warning) {
    config([
        'database.default' => 'testing',
        'database.connections.testing' => $connection,
        'resource-ts.paths' => [__DIR__.'/../Fixtures/Database'],
    ]);

    $this->artisan('typescript:generate')->expectsOutputToContain($warning)->assertSuccessful();

    expect(File::get($this->output.'/Columns.d.ts'))->toContain('name: unknown;')->toContain('created_at: string;');
})->with([
    'no connection' => [['driver' => 'sqlite', 'database' => '/missing/database.sqlite'], 'Could not read the [testing] database'],
    'no table' => [['driver' => 'sqlite', 'database' => ':memory:'], 'Table [accounts] was not found'],
]);

it('rejects invalid input', function (array $options) {
    $this->artisan('typescript:generate', $options)->assertFailed();

    expect(is_dir($this->output))->toBeFalse();
})->with([
    'missing class' => [['--resource' => 'Missing']],
    'not a resource' => [['--resource' => stdClass::class]],
    'conflicting modes' => [['--separate-files' => true, '--single-file' => true]],
]);
