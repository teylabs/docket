<?php

use Illuminate\Contracts\Queue\Job;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Multitenancy\Contracts\IsTenant;
use Spatie\Multitenancy\Multitenancy;
use Spatie\Multitenancy\MultitenancyServiceProvider;
use Tey\Docket\Facades\Docket;
use Tey\Docket\Run;
use Tey\Docket\Tests\Fixtures\RlsWorkspace;
use Tey\Docket\Tests\Fixtures\RowSecurity;
use Tey\Docket\Tests\Fixtures\WorkspaceWork;

use function Pest\Laravel\artisan;

beforeEach(function () {
    if (! getenv('DOCKET_TEST_PGSQL_DATABASE')) {
        return;
    }

    config(['queue.default' => 'database', 'queue.connections.database.after_commit' => false, 'queue.failed.driver' => 'database-uuids', 'queue.failed.database' => 'runtime']);

    Schema::create('jobs', function (Blueprint $table) {
        $table->bigIncrements('id');
        $table->string('queue')->index();
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });
    Schema::create('failed_jobs', function (Blueprint $table) {
        $table->id();
        $table->string('uuid')->unique();
        $table->text('connection');
        $table->text('queue');
        $table->longText('payload');
        $table->longText('exception');
        $table->timestamp('failed_at')->useCurrent();
    });
    Schema::create('work_results', fn (Blueprint $table) => $table->string('label'));
    Schema::create('tenants', fn (Blueprint $table) => $table->id());
    DB::table('tenants')->insert(['id' => 7]);
    RowSecurity::protect();

    config([
        'multitenancy.tenant_model' => RlsWorkspace::class, 'multitenancy.switch_tenant_tasks' => [], 'multitenancy.tenant_finder' => null,
        'multitenancy.queues_are_tenant_aware_by_default' => true,
    ]);
    app()->register(MultitenancyServiceProvider::class);
    app(Multitenancy::class)->start();
});

afterEach(function () {
    if (! getenv('DOCKET_TEST_PGSQL_DATABASE')) {
        return;
    }

    if (app()->bound(IsTenant::class)) {
        RlsWorkspace::forgetCurrent();
    }

    // The owner rolls the migrations back, as it ran them.
    DB::purge('runtime');
    config(['database.default' => 'testing', 'docket.connection' => null]);
});

/**
 * The host's hook: enter the workspace the job was dispatched in, which spatie/laravel-multitenancy carries in the job's Context.
 *
 * @return ArrayObject<int, string> the jobs the hook was given
 */
function enterDispatchingWorkspace(): ArrayObject
{
    /** @var ArrayObject<int, string> $hooked */
    $hooked = new ArrayObject;
    Docket::queueContextUsing(function (Closure $next, Job $job) use ($hooked) {
        $hooked[] = $job->resolveName();
        $workspace = RlsWorkspace::query()->find(Context::get('tenantId'));

        return $workspace instanceof RlsWorkspace ? $workspace->execute($next) : $next();
    });

    return $hooked;
}

function dispatchInWorkspace(object $work): string
{
    return RlsWorkspace::query()->findOrFail(7)->execute(fn (): string => Docket::job($work)->name('import.apply')->dispatch()->id);
}

function work(): void
{
    RlsWorkspace::forgetCurrent();
    artisan('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--sleep' => 0, '--tries' => 1])->assertSuccessful();
}

/** @return array{string, int, int} */
function runInWorkspace(string $id): array
{
    return RowSecurity::enter(7, function () use ($id): array {
        $run = Run::query()->findOrFail($id);

        return [$run->status->value, $run->succeeded_count, $run->failed_count];
    });
}

it('starts and finishes a queued run about a workspace record on a real worker under row-level security', function () {
    expect(DB::scalar('select rolsuper or rolbypassrls from pg_roles where rolname = current_user'))->toBeFalse();
    $hooked = enterDispatchingWorkspace();
    $id = dispatchInWorkspace(new WorkspaceWork);

    // Outside every workspace the runtime role can't see the run, as a worker can't before it enters one.
    expect(Run::query()->find($id))->toBeNull();

    work();

    expect(DB::table('failed_jobs')->pluck('exception')->all())->toBe([])
        ->and(DB::table('work_results')->pluck('label')->all())->toBe(['workspace:7'])
        ->and(runInWorkspace($id))->toBe(['succeeded', 1, 0])
        ->and(array_unique($hooked->getArrayCopy()))->toBe([WorkspaceWork::class])
        ->and(RowSecurity::current())->toBeNull();
})->skip(! getenv('DOCKET_TEST_PGSQL_DATABASE'), 'Row-level security needs PostgreSQL: set DOCKET_TEST_PGSQL_DATABASE.');

it('records a failed job inside the workspace', function () {
    enterDispatchingWorkspace();
    $id = dispatchInWorkspace(new WorkspaceWork(fails: true));

    work();

    expect(DB::table('failed_jobs')->count())->toBe(1)
        ->and(runInWorkspace($id))->toBe(['failed', 1, 0])
        ->and(RowSecurity::current())->toBeNull();
})->skip(! getenv('DOCKET_TEST_PGSQL_DATABASE'), 'Row-level security needs PostgreSQL: set DOCKET_TEST_PGSQL_DATABASE.');

it('gives a queued closure its run inside the workspace', function () {
    enterDispatchingWorkspace();
    $id = dispatchInWorkspace(function (Run $run): void {
        DB::table('work_results')->insert(['label' => 'closure:'.$run->name]);
    });

    work();

    expect(DB::table('failed_jobs')->pluck('exception')->all())->toBe([])
        ->and(DB::table('work_results')->pluck('label')->all())->toBe(['closure:import.apply'])
        ->and(runInWorkspace($id)[0])->toBe('succeeded');
})->skip(! getenv('DOCKET_TEST_PGSQL_DATABASE'), 'Row-level security needs PostgreSQL: set DOCKET_TEST_PGSQL_DATABASE.');

it('gives every wrap the job\'s Context from before the handler, even after the handler forgets the tenant there', function () {
    config(['queue.default' => 'database', 'queue.failed.driver' => null]);
    Schema::create('jobs', function (Blueprint $table) {
        $table->bigIncrements('id');
        $table->string('queue')->index();
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });
    /** @var ArrayObject<int, mixed> $seen */
    $seen = new ArrayObject;
    Docket::queueContextUsing(function (Closure $next) use ($seen) {
        $seen[] = Context::get('tenantId');

        return $next();
    });
    Context::add('tenantId', 7);
    $id = Docket::job(function (): void {
        Context::forget('tenantId'); // the handler leaves its workspace, as a host's workspace exit does
    })->name('import.apply')->dispatch()->id;
    Context::forget('tenantId');

    artisan('queue:work', ['--once' => true, '--sleep' => 0])->assertSuccessful();

    expect(Run::query()->findOrFail($id)->status->value)->toBe('succeeded')
        ->and(count($seen))->toBeGreaterThan(2)
        ->and(array_unique($seen->getArrayCopy()))->toBe([7])
        ->and(Context::get('tenantId'))->toBeNull();
})->skip((bool) getenv('DOCKET_TEST_PGSQL_DATABASE'), 'The PostgreSQL run creates its own queue tables; this checks Context on SQLite.');
