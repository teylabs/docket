<?php

namespace Tey\Docket\Tests\Fixtures;

use Closure;
use Illuminate\Support\Facades\DB;

/**
 * A strict row-level security workspace on PostgreSQL, as a host app runs one: the workspace is a transaction-local setting, and a
 * runtime role that is neither superuser nor `bypassrls` sees only the rows of the workspace it is in. Outside every workspace it
 * sees only app-wide rows.
 */
class RowSecurity
{
    public const SETTING = 'docket_test.workspace_id';

    public const ROLE = 'docket_runtime';

    /** Protects Docket's tables, then makes the runtime role the default and Docket connection. Run as the owner, after the migrations. */
    public static function protect(): void
    {
        $owner = DB::connection();
        $workspace = "nullif(current_setting('".self::SETTING."', true), '')::bigint";
        // Fixed test DDL, built from the class constants above.
        $owner->getPdo()->exec(implode(";\n", [
            'do $$ begin if not exists (select from pg_roles where rolname = \''.self::ROLE.'\') then create role '.self::ROLE.' login password \''.self::ROLE.'\' nosuperuser nobypassrls; end if; end $$',
            'grant usage on schema public to '.self::ROLE,
            'grant select, insert, update, delete on all tables in schema public to '.self::ROLE,
            'grant usage, select on all sequences in schema public to '.self::ROLE,
            "alter table docket_runs add column workspace_id bigint default {$workspace}",
            'alter table docket_runs enable row level security',
            'alter table docket_runs force row level security',
            "create policy workspace on docket_runs using (workspace_id is not distinct from {$workspace})",
            ...collect(['docket_work', 'docket_fingerprints', 'docket_items', 'docket_logs'])->flatMap(fn (string $table) => [
                "alter table {$table} enable row level security",
                "alter table {$table} force row level security",
                "create policy by_run on {$table} using (exists (select 1 from docket_runs where docket_runs.id = {$table}.run_id))",
            ])->all(),
        ]));

        config([
            'database.connections.runtime' => array_merge(config()->array('database.connections.testing'), ['username' => self::ROLE, 'password' => self::ROLE]),
            'database.default' => 'runtime',
            'docket.connection' => 'runtime',
        ]);
    }

    /** Runs the callback inside the workspace, and leaves it when the callback returns or throws. */
    public static function enter(int $workspace, Closure $callback): mixed
    {
        return DB::transaction(function () use ($workspace, $callback): mixed {
            DB::selectOne("select set_config('".self::SETTING."', ?, true)", [(string) $workspace]);

            return $callback();
        });
    }

    /** The workspace the connection is in now, or null outside every workspace. */
    public static function current(): ?string
    {
        $value = DB::scalar("select nullif(current_setting('".self::SETTING."', true), '')");

        return is_string($value) ? $value : null;
    }
}
