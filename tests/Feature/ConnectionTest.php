<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Grammars\SQLiteGrammar;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tey\Docket\Database\Connection;
use Tey\Docket\Facades\Docket;

it('reuses its generated connection while Laravel temporarily makes it the default', function () {
    $original = DB::getDefaultConnection();
    $name = app(Connection::class)->name();
    $connection = DB::connection($name);

    try {
        DB::setDefaultConnection($name);
        expect(app(Connection::class)->name())->toBe($name)
            ->and(DB::connection(app(Connection::class)->name()))->toBe($connection);
        DB::purge($name);
        expect(app(Connection::class)->name())->toBe($name);
    } finally {
        DB::setDefaultConnection($original);
    }
});

it('rolls back migration writes on the same connection the migrator opened', function () {
    $original = DB::getDefaultConnection();
    $name = app(Connection::class)->name();
    $connection = DB::connection($name);
    // Exercise PostgreSQL's transactional migration path using isolated SQLite.
    $connection->setSchemaGrammar(new class($connection) extends SQLiteGrammar
    {
        public function supportsSchemaTransactions(): bool
        {
            return true;
        }
    });
    $migration = new class extends Migration
    {
        public function getConnection(): string
        {
            return app(Connection::class)->name();
        }

        public function up(): void
        {
            Schema::connection($this->getConnection())->create('docket_connection_probe', function (Blueprint $table): void {
                $table->id();
            });

            throw new RuntimeException('Stop after creating the probe.');
        }
    };

    $run = new ReflectionMethod(Migrator::class, 'runMigration');
    expect(fn () => $run->invoke(app('migrator'), $migration, 'up'))
        ->toThrow(RuntimeException::class, 'Stop after creating the probe.');
    expect(DB::getDefaultConnection())->toBe($original)
        ->and(Schema::connection($name)->hasTable('docket_connection_probe'))->toBeFalse();
});

it('does not mistake an application connection name for a generated connection', function () {
    $original = DB::getDefaultConnection();
    config(['database.connections.docket_application' => config('database.connections.'.$original)]);

    try {
        DB::setDefaultConnection('docket_application');
        expect(app(Connection::class)->name())->toBe('docket_docket_application');
    } finally {
        DB::setDefaultConnection($original);
    }
});

it('honours an explicitly configured connection during a default switch', function () {
    $original = DB::getDefaultConnection();
    config(['docket.connection' => $original]);

    try {
        DB::setDefaultConnection('unconfigured-temporary-default');
        expect(app(Connection::class)->name())->toBe($original);
    } finally {
        DB::setDefaultConnection($original);
    }
});

it('shares an in-memory SQLite default connection, so runs and app tables are in one database', function () {
    $original = DB::getDefaultConnection();
    config(['database.connections.memory' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);

    try {
        DB::setDefaultConnection('memory');
        expect(app(Connection::class)->name())->toBe('memory');

        expect(Artisan::call('migrate', ['--database' => 'memory', '--path' => realpath(__DIR__.'/../../database/migrations'), '--realpath' => true]))->toBe(0);
        Schema::connection('memory')->create('notes', fn (Blueprint $table) => $table->id());
        DB::connection('memory')->table('notes')->insert(['id' => 7]);

        $ticket = Docket::run('notes.count', fn () => DB::table('notes')->count());

        expect($ticket->result())->toBe(1)
            ->and(DB::connection('memory')->table('docket_runs')->where('id', $ticket->id)->value('status'))->toBe('succeeded');
    } finally {
        DB::setDefaultConnection($original);
    }
});

it('keeps a separate connection for a file-backed SQLite default', function () {
    expect(app(Connection::class)->name())->toBe('docket_'.DB::getDefaultConnection());
})->skip(fn () => (bool) getenv('DOCKET_TEST_PGSQL_DATABASE'), 'PostgreSQL run');
