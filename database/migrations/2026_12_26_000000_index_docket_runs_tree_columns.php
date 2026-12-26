<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tey\Docket\Database\Connection;

return new class extends Migration
{
    /** The self-referencing foreign keys. PostgreSQL and SQLite don't index a foreign key on their own; MySQL does. */
    private const COLUMNS = ['parent_run_id', 'root_run_id', 'retry_of_run_id', 'linked_from_run_id'];

    public function getConnection(): string
    {
        return app(Connection::class)->name();
    }

    public function up(): void
    {
        $schema = Schema::connection($this->getConnection());

        foreach (self::COLUMNS as $column) {
            if (! $schema->hasIndex('docket_runs', [$column])) {
                $schema->table('docket_runs', function (Blueprint $table) use ($column) {
                    $table->index($column, 'docket_runs_'.$column.'_index');
                });
            }
        }
    }

    public function down(): void
    {
        $schema = Schema::connection($this->getConnection());

        foreach (self::COLUMNS as $column) {
            $index = 'docket_runs_'.$column.'_index';

            if ($schema->hasTable('docket_runs') && $schema->hasIndex('docket_runs', $index)) {
                $schema->table('docket_runs', function (Blueprint $table) use ($index) {
                    $table->dropIndex($index);
                });
            }
        }
    }
};
