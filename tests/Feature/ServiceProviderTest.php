<?php

use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Tey\Docket\DocketServiceProvider;
use Tey\Docket\Http\OutputSignature;
use Tey\Docket\Http\RunContext;
use Tey\Docket\Http\RunRequest;
use Tey\Docket\Run;
use Tey\Docket\Tests\Fixtures\ReadOnlyRunPolicy;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\travel;

it('boots the provider and merges the schema and snapshot config', function () {
    expect(app()->isBooted())->toBeTrue()
        ->and(app()->getProvider(DocketServiceProvider::class))->toBeInstanceOf(DocketServiceProvider::class)
        ->and(config('docket'))->toBe([
            'connection' => null,
            'ttl' => 86400,
            'stale_after' => 3600,
            'poll_after_ms' => 2000,
            'limiter_store' => null,
            'output_link_ttl' => 600,
            'settle_seconds' => 30,
            'stream' => ['seconds' => 60, 'heartbeat_seconds' => 15, 'check_ms' => 1000],
            'runs' => [
                'limit' => 10, 'max_limit' => 50, 'scan' => 200, 'linger_seconds' => 30, 'max_linger_seconds' => 3600, 'failed_linger_seconds' => 600,
                'slow_after' => 120, 'timeout_after' => null, 'idle_poll_ms' => 15000, 'help_url' => null, 'labels' => [],
                'reasons' => ['run.stalled' => 'It stopped responding.'],
                'copy' => [
                    'queued' => 'Waiting to start…', 'running' => 'Working…', 'slow' => 'Taking longer than usual', 'timed_out' => 'Timed out', 'finishing' => 'Finishing…',
                    'succeeded' => 'Done', 'partial' => 'Finished with some problems', 'failed' => 'Something went wrong', 'cancelled' => 'Cancelled',
                    'reason' => 'Something went wrong.', 'timed_out_reason' => 'This is taking much longer than expected. It may have stopped.', 'empty' => 'Nothing running.',
                    'output' => 'Open', 'help' => 'Get help',
                ],
            ],
            'notifications' => ['default' => false, 'category' => 'runs'],
            'max_depth' => 10,
            'expired_link' => ['url' => null, 'label' => 'Back'],
            'routes' => ['enabled' => true, 'prefix' => 'docket', 'middleware' => ['web']],
        ]);
});

it('preserves unspecified route defaults and replaces middleware lists', function (array $overrides, array $expected) {
    config(['docket' => ['routes' => $overrides, 'ttl' => 60]]);
    (new DocketServiceProvider(app()))->register();

    expect(config('docket.routes'))->toBe($expected)
        ->and(config('docket.ttl'))->toBe(60)
        ->and(config('docket.runs.copy.slow'))->toBe('Taking longer than usual')
        ->and(config('docket.poll_after_ms'))->toBe(2000);

    Route::setRoutes(new RouteCollection);
    (new DocketServiceProvider(app()))->boot();
    Route::getRoutes()->refreshNameLookups();
    $route = Route::getRoutes()->getByName('docket.show');
    if ($expected['enabled']) {
        expect($route)->not->toBeNull()
            ->and($route->uri())->toBe(trim($expected['prefix'].'/runs/{token}', '/'))
            ->and($route->gatherMiddleware())->toBe([RunRequest::class, ...$expected['middleware'], RunContext::class]);
    } else {
        expect($route)->toBeNull();
    }
})->with([
    'disabled only' => [['enabled' => false], ['enabled' => false, 'prefix' => 'docket', 'middleware' => ['web']]],
    'prefix only' => [['prefix' => 'api/work'], ['enabled' => true, 'prefix' => 'api/work', 'middleware' => ['web']]],
    'middleware only' => [['middleware' => ['api']], ['enabled' => true, 'prefix' => 'docket', 'middleware' => ['api']]],
    'empty middleware' => [['middleware' => []], ['enabled' => true, 'prefix' => 'docket', 'middleware' => []]],
    'empty prefix' => [['prefix' => ''], ['enabled' => true, 'prefix' => '', 'middleware' => ['web']]],
]);

it('publishes the Vue components under docket-vue to the README\'s @/docket folder, without the kit-drawn set', function () {
    $vue = DocketServiceProvider::pathsToPublish(DocketServiceProvider::class, 'docket-vue');

    foreach (['index.ts', 'headless.ts', 'run.ts', 'runs.ts', 'useDocketRun.ts', 'useDocketRuns.ts', 'DocketProgress.vue', 'DocketRunModal.vue', 'DocketRunDialog.vue', 'DocketRunsWidget.vue', 'DocketTree.vue', 'useDocketChildren.ts', 'ExternalLinkIcon.vue'] as $file) {
        expect($vue)->toContain(resource_path('js/docket/'.$file));
    }
    foreach ($vue as $source => $target) {
        expect($source)->toBeFile()->and(dirname($target))->toBe(resource_path('js/docket'));
    }
});

it('publishes only the composables and helpers under docket-js, with the component-free barrel as the index', function () {
    $js = DocketServiceProvider::pathsToPublish(DocketServiceProvider::class, 'docket-js');
    $vue = __DIR__.'/../../resources/js/docket';

    expect(array_map(basename(...), array_values($js)))->toEqualCanonicalizing(['index.ts', 'headless.ts', 'run.ts', 'runs.ts', 'useDocketRun.ts', 'useDocketRuns.ts', 'useDocketChildren.ts'])
        ->and(file_get_contents((string) array_search(resource_path('js/docket/index.ts'), $js, true)))->toContain("export * from './headless';")
        // docket-vue still installs the full index, with the components.
        ->and(realpath((string) array_search(resource_path('js/docket/index.ts'), DocketServiceProvider::pathsToPublish(DocketServiceProvider::class, 'docket-vue'), true)))->toBe(realpath($vue.'/index.ts'));
    foreach (array_keys($js) as $source) {
        expect(file_get_contents($source))->not->toContain('.vue');
    }
});

it('no longer publishes the kit-drawn set removed in 0.11', function () {
    expect(DocketServiceProvider::pathsToPublish(DocketServiceProvider::class, 'docket-kit'))->toBe([])
        ->and(DocketServiceProvider::pathsToPublish(DocketServiceProvider::class, 'docket-vue'))->not->toContain(resource_path('js/docket/kit'));
});

it('publishes the migration and configuration under their documented tags', function () {
    $migrations = DocketServiceProvider::pathsToPublish(DocketServiceProvider::class, 'docket-migrations');
    $configuration = DocketServiceProvider::pathsToPublish(DocketServiceProvider::class, 'docket-config');

    expect(array_values($migrations))->toBe(array_map(
        fn (string $file) => database_path('migrations/'.basename($file)),
        glob(__DIR__.'/../../database/migrations/*.php'),
    ))
        ->and($configuration)->toHaveCount(1)
        ->and(array_values($configuration))->toBe([config_path('docket.php')]);
});

it('publishes each migration once however often an app publishes', function () {
    // The publish registry is static, so a second boot in one process would add to the first boot's paths.
    $registry = Closure::bind(function (?array $set = null): array {
        $current = [ServiceProvider::$publishes, ServiceProvider::$publishGroups, ServiceProvider::$publishableMigrationPaths];
        if ($set !== null) {
            [ServiceProvider::$publishes, ServiceProvider::$publishGroups, ServiceProvider::$publishableMigrationPaths] = $set;
        }

        return $current;
    }, null, ServiceProvider::class);
    $saved = $registry();
    $database = app()->databasePath();
    $directory = sys_get_temp_dir().'/docket-publish-'.bin2hex(random_bytes(4));
    mkdir($directory.'/migrations', 0755, true);
    $source = __DIR__.'/../../database/migrations';
    // One earlier copy re-dated by a past publish, one under Docket's own name, and an unrelated app migration.
    copy($source.'/2026_10_13_000000_create_docket_tables.php', $directory.'/migrations/2026_12_01_120000_create_docket_tables.php');
    copy($source.'/2026_11_03_000000_add_output_to_docket_runs.php', $directory.'/migrations/2026_11_03_000000_add_output_to_docket_runs.php');
    file_put_contents($directory.'/migrations/2026_12_02_000000_create_widgets_table.php', '<?php');
    $publish = function () use ($registry) {
        $registry([[], [], []]);
        app()->register(DocketServiceProvider::class, true);
        expect(Artisan::call('vendor:publish', ['--tag' => 'docket-migrations']))->toBe(0);
    };

    try {
        app()->useDatabasePath($directory);
        $publish();
        // A later publish gets later dates, as an upgrade would.
        travel(1)->hours();
        $publish();
        $undated = array_map(fn (string $path) => preg_replace('/^\d{4}_\d{2}_\d{2}_\d{6}_/', '', basename($path)), glob($directory.'/migrations/*.php'));
        sort($undated);
        $expected = array_map(fn (string $path) => preg_replace('/^\d{4}_\d{2}_\d{2}_\d{6}_/', '', basename($path)), glob($source.'/*.php'));
        $expected[] = 'create_widgets_table.php';
        sort($expected);

        expect($undated)->toBe($expected)
            ->and(file_exists($directory.'/migrations/2026_12_01_120000_create_docket_tables.php'))->toBeTrue();
    } finally {
        app()->useDatabasePath($database);
        $registry($saved);
        File::deleteDirectory($directory);
    }
});

it('registers only the six JSON routes, the event stream, the runs list and its stream, the download redirect and the two signed output routes with web middleware and cacheable controller actions', function () {
    $routes = collect(Route::getRoutes()->getRoutes())->filter(fn ($route) => str_starts_with($route->getName() ?? '', 'docket.'));
    expect($routes)->toHaveCount(12);
    $cacheable = new RouteCollection;
    foreach ($routes as $route) {
        expect($route->gatherMiddleware())->toContain('web');
        $route->prepareForSerialization();
        $cacheable->add($route);
    }
    expect($cacheable->compile()['attributes'])->toHaveKeys(['docket.runs', 'docket.runs.stream', 'docket.show', 'docket.stream', 'docket.items', 'docket.logs', 'docket.children', 'docket.cancel', 'docket.retry', 'docket.output', 'docket.output.view']);
    expect($routes->filter(fn ($route) => str_starts_with($route->getName(), 'docket.output'))->every(fn ($route) => in_array(OutputSignature::class, $route->gatherMiddleware(), true)))->toBeTrue();
    getJson('/docket/runs/unknown/watch')->assertNotFound();
});

it('supports disabling routes or configuring their prefix and middleware without replacing an application policy', function (bool $enabled) {
    Route::setRoutes(new RouteCollection);
    config(['docket.routes' => ['enabled' => $enabled, 'prefix' => 'api/work', 'middleware' => ['api']]]);
    Gate::policy(Run::class, ReadOnlyRunPolicy::class);
    (new DocketServiceProvider(app()))->boot();
    $run = Run::create(['name' => 'configured']);
    getJson('/docket/runs/'.$run->token)->assertNotFound();
    if ($enabled) {
        getJson('/api/work/runs/'.$run->token)->assertOk()->assertJsonPath('links.poll', 'http://localhost/api/work/runs/'.$run->token);
        $middleware = Route::getRoutes()->getByName('docket.show')->gatherMiddleware();
        expect($middleware)->toContain('api')->and($middleware)->not->toContain('web');
    } else {
        getJson('/api/work/runs/'.$run->token)->assertNotFound();
    }
    expect(Gate::getPolicyFor(Run::class))->toBeInstanceOf(ReadOnlyRunPolicy::class);
})->with([true, false]);

it('keeps CSRF protection on the default web control routes', function () {
    app()->instance('env', 'production');
    try {
        postJson('/docket/runs/unknown/cancel')->assertStatus(419)->assertHeader('Cache-Control', 'no-store, private');
    } finally {
        app()->instance('env', 'testing');
    }
});
