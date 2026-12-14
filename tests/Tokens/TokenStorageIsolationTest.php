<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fridzema\Exact\Exceptions\ExactTransportException;
use Fridzema\Exact\Facades\Exact;
use Fridzema\Exact\Models\ExactConnectionRecord;
use Fridzema\Exact\Tokens\StoredTokens;
use Fridzema\Exact\Tokens\TokenRepository;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

const ISOLATION_STUB = __DIR__.'/../../database/migrations/create_exact_connections_table.php.stub';

/**
 * @return array<int, string>
 */
function &isolationRegistry(): array
{
    static $files = [];

    return $files;
}

function isolationFile(string $label): string
{
    $path = sys_get_temp_dir().'/exact-isolation-'.$label.'-'.bin2hex(random_bytes(6)).'.sqlite';
    touch($path);
    isolationRegistry()[] = $path;

    return $path;
}

function isolationSqlite(string $name, string $path): void
{
    config()->set("database.connections.{$name}", ['driver' => 'sqlite', 'database' => $path, 'prefix' => '', 'foreign_key_constraints' => true]);
}

function isolationMigration(): object
{
    return include ISOLATION_STUB;
}

function isolationPair(string $refresh): StoredTokens
{
    return new StoredTokens('access-'.$refresh, $refresh, CarbonImmutable::now()->addSeconds(600));
}

afterEach(function (): void {
    $files = &isolationRegistry();
    foreach ($files as $path) {
        File::delete($path);
    }
    $files = [];
});

it('keeps a refreshed pair when the caller rolls back another connection', function (): void {
    isolationSqlite('exact', isolationFile('exact'));
    config()->set('exact.database_connection', 'exact');
    isolationMigration()->up();
    Http::fake([
        'https://start.exactonline.nl/api/oauth2/token' => Http::response(['access_token' => 'new-access', 'refresh_token' => 'new-refresh', 'expires_in' => '600']),
        'https://start.exactonline.nl/api/v1/1/crm/Accounts*' => Http::response(['d' => ['results' => []]]),
    ]);
    app(TokenRepository::class)->store('default', new StoredTokens('old-access', 'old-refresh', CarbonImmutable::now()->addSeconds(5)));

    try {
        DB::transaction(fn () => [Exact::connection()->get('crm/Accounts'), throw new RuntimeException('local')]);
    } catch (RuntimeException) {
        // the caller's own rollback
    }

    expect(app(TokenRepository::class)->get('default')?->refreshToken)->toBe('new-refresh');
});

it('fails loudly when a saving listener cancels the write', function (): void {
    ExactConnectionRecord::saving(fn (): bool => false);

    expect(fn () => app(TokenRepository::class)->store('default', isolationPair('r1')))
        ->toThrow(ExactTransportException::class, 'Storing the tokens of Exact connection "default" was cancelled.');
});

it('reads tokens from the write connection', function (): void {
    $read = isolationFile('read');
    $write = isolationFile('write');
    isolationSqlite('read', $read);
    isolationSqlite('write', $write);
    config()->set('database.connections.split', [
        'driver' => 'sqlite',
        'database' => $write,
        'prefix' => '',
        'read' => ['database' => $read],
        'write' => ['database' => $write],
    ]);
    foreach (['read', 'write'] as $name) {
        config()->set('exact.database_connection', $name);
        isolationMigration()->up();
    }
    config()->set('exact.database_connection', 'split');

    app(TokenRepository::class)->store('default', isolationPair('first'));
    expect(app(TokenRepository::class)->get('default'))->not->toBeNull();

    app(TokenRepository::class)->store('default', isolationPair('second'));

    expect(DB::connection('write')->table('exact_connections')->count())->toBe(1)
        ->and(app(TokenRepository::class)->get('default')?->refreshToken)->toBe('second')
        ->and(DB::connection('read')->table('exact_connections')->count())->toBe(0);
});

it('creates and drops the table only on the selected connection when called directly', function (): void {
    isolationSqlite('exact', isolationFile('direct'));
    config()->set('exact.database_connection', 'exact');
    Schema::dropIfExists('exact_connections'); // the default connection

    isolationMigration()->up();

    expect(Schema::connection('exact')->hasTable('exact_connections'))->toBeTrue()
        ->and(Schema::connection('testing')->hasTable('exact_connections'))->toBeFalse();

    Schema::connection('testing')->create('exact_connections', fn ($table) => $table->id());
    isolationMigration()->down();

    expect(Schema::connection('exact')->hasTable('exact_connections'))->toBeFalse()
        ->and(Schema::connection('testing')->hasTable('exact_connections'))->toBeTrue();
});

it('migrates the published migration onto the selected connection through artisan', function (): void {
    isolationSqlite('exact', isolationFile('artisan'));
    config()->set('exact.database_connection', 'exact');
    Schema::dropIfExists('exact_connections'); // the default connection
    $dir = sys_get_temp_dir().'/exact-isolation-migrations-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($dir);
    File::copy(ISOLATION_STUB, $dir.'/2026_01_01_000000_create_exact_connections_table.php');

    try {
        Artisan::call('migrate', ['--path' => $dir, '--realpath' => true, '--database' => 'testing', '--force' => true]);

        expect(Schema::connection('exact')->hasTable('exact_connections'))->toBeTrue()
            ->and(Schema::connection('testing')->hasTable('exact_connections'))->toBeFalse();

        Artisan::call('migrate:rollback', ['--path' => $dir, '--realpath' => true, '--database' => 'testing', '--force' => true]);

        expect(Schema::connection('exact')->hasTable('exact_connections'))->toBeFalse();
    } finally {
        File::deleteDirectory($dir);
    }
});
