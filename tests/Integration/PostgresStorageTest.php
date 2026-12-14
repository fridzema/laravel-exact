<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fridzema\Exact\ExactServiceProvider;
use Fridzema\Exact\Tests\Integration\IntegrationHelpers;
use Fridzema\Exact\Tokens\EloquentTokenRepository;
use Fridzema\Exact\Tokens\StoredTokens;
use Fridzema\Exact\Tokens\TokenRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;

it('creates the table with the published migration on the connection exact.database_connection selects', function (): void {
    // The token connection gets a schema of its own, so the table shows where it was made.
    $tokens = $this->createSchema("{$this->schema}_tokens");
    $this->share([
        'database.connections.exact_tokens.search_path' => $tokens,
        'exact.database_connection' => 'exact_tokens',
    ]);

    $published = ServiceProvider::pathsToPublish(ExactServiceProvider::class, 'exact-migrations');

    expect($published)->toHaveCount(1);

    $migrations = "{$this->directory}/migrations";
    mkdir($migrations);
    copy((string) array_key_first($published), $migrations.'/'.basename((string) reset($published)));

    $this->artisan('migrate', ['--path' => $migrations, '--realpath' => true, '--force' => true])->assertSuccessful();

    expect(Schema::connection('exact_tokens')->hasTable('exact_connections'))->toBeTrue()
        ->and(Schema::connection('pgsql')->hasTable('exact_connections'))->toBeFalse()
        ->and(DB::connection('pgsql')->table('migrations')->count())->toBe(1);

    $this->storePair('access', 'refresh', 600);

    expect($this->storedPair()?->refreshToken)->toBe('refresh');
})->group('integration');

it('runs its sessions in UTC and keeps token instants in a session of any zone', function (): void {
    $this->share(['exact.database_connection' => 'exact_tokens']);
    $this->migrateTokenTable();

    // Workers check their own sessions before they report ready.
    expect(IntegrationHelpers::sessionTimezone('pgsql'))->toBeIn(['UTC', 'Etc/UTC'])
        ->and(IntegrationHelpers::sessionTimezone('exact_tokens'))->toBeIn(['UTC', 'Etc/UTC'])
        ->and(DB::connection('exact_tokens')->scalar("select data_type from information_schema.columns where table_schema = current_schema() and table_name = 'exact_connections' and column_name = 'expires_at'"))
        ->toBe('timestamp without time zone');

    // The first 02:55 of the fall-back night in Amsterdam: a column that converted between
    // the session zone and UTC would shift it.
    $expires = CarbonImmutable::parse('2026-10-25 00:55:00', 'UTC');
    DB::connection('exact_tokens')->statement("set time zone 'Europe/Amsterdam'");
    app(TokenRepository::class)->store('default', new StoredTokens('access', 'refresh', $expires));

    expect(DB::connection('exact_tokens')->table('exact_connections')->where('name', 'default')->value('expires_at'))->toBe('2026-10-25 00:55:00')
        ->and(app(TokenRepository::class)->get('default')?->expiresAt->getTimestamp())->toBe($expires->getTimestamp())
        ->and($this->storedPair()?->expiresAt->getTimestamp())->toBe($expires->getTimestamp());
})->group('integration');

it('lets one of two concurrent conditional replacements of the same pair win', function (): void {
    $this->migrateTokenTable();
    $this->storePair('old-access', 'old-refresh', 600);
    $tokens = app(TokenRepository::class);
    assert($tokens instanceof EloquentTokenRepository);
    $connection = $tokens->databaseConnection();

    // The first replacement keeps its row lock until this transaction commits.
    $connection->beginTransaction();

    try {
        $first = $tokens->replace('default', 'old-refresh', new StoredTokens('first-access', 'first-refresh', CarbonImmutable::now()->addSeconds(600)));

        $second = $this->artisanWorker('it:replace', 'old-refresh', 'second-access', 'second-refresh');
        $this->startTogether($second);
        // The second replacement waits for the row: it reads the pair only after the commit.
        $this->waitForLockWait();
        $connection->commit();
    } finally {
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }
    }

    $this->finish($second);
    $this->expectExitCode($second, 0);

    expect($first)->toBeTrue()
        ->and(trim($second->getOutput()))->toBe('refused')
        ->and($this->storedPair()?->refreshToken)->toBe('first-refresh');
})->group('integration');
