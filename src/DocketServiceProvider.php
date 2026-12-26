<?php

namespace Tey\Docket;

use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Queue;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Tey\Docket\Dispatch\Tracking;
use Tey\Docket\Dispatch\Transactions;

/** @api */
class DocketServiceProvider extends ServiceProvider
{
    /** @internal */
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/docket.php', 'docket');

        if (! $this->app->configurationIsCached()) {
            $defaults = require __DIR__.'/../config/docket.php';
            $this->app->make('config')->set('docket.routes', array_replace(
                $defaults['routes'], $this->app->make('config')->array('docket.routes'),
            ));
            // A config published before the runs list existed, or one that overrides a few of its keys, keeps the other defaults.
            $this->app->make('config')->set('docket.runs', array_replace_recursive(
                $defaults['runs'], $this->app->make('config')->array('docket.runs', []),
            ));
        }

        $this->app->singleton(Listing\RunList::class);
        $this->app->singleton(Notifications\Notifier::class);
        $this->app->singleton(Dispatch\QueueContext::class);
        $this->app->scoped(CurrentRun::class);
        $this->app->scoped(Console\ProgressBars::class);
        $this->app->scoped(Tracking::class);
        $this->app->scoped(Transactions::class, fn ($app) => new Transactions($app->make('db.transactions')));
    }

    /** @internal */
    public function boot(): void
    {
        if (Gate::getPolicyFor(Run::class) === null) {
            Gate::policy(Run::class, Policies\RunPolicy::class);
        }

        $this->loadViewsFrom(__DIR__.'/../resources/views', 'docket');

        if (config()->boolean('docket.routes.enabled')) {
            $this->loadRoutesFrom(__DIR__.'/../routes/docket.php');
        }

        Queue::createPayloadUsing(static fn ($connection, $queue, array $payload) => app(Tracking::class)->payload($payload));

        Event::listen(JobProcessing::class, [Tracking::class, 'processing']);
        Event::listen(JobProcessing::class, [CurrentRun::class, 'processing']);
        Event::listen(JobProcessed::class, [CurrentRun::class, 'finished']);
        Event::listen(JobFailed::class, [CurrentRun::class, 'finished']);
        Event::listen(JobExceptionOccurred::class, [CurrentRun::class, 'finished']);
        Event::listen(JobProcessed::class, [Tracking::class, 'processed']);
        Event::listen(JobFailed::class, [Tracking::class, 'failed']);
        Event::listen(TransactionCommitted::class, [Transactions::class, 'committed']);
        Event::listen(TransactionRolledBack::class, [Transactions::class, 'rolledBack']);

        foreach (['RequestReceived', 'RequestTerminated', 'TaskReceived', 'TaskTerminated', 'TickReceived', 'TickTerminated'] as $event) {
            Event::listen('Laravel\\Octane\\Events\\'.$event, OctaneBoundary::class);
        }

        if ($this->app->runningInConsole()) {
            $this->commands([Console\Prune::class, Console\Watch::class]);

            $this->publishes([
                __DIR__.'/../config/docket.php' => config_path('docket.php'),
            ], 'docket-config');

            // The components and the helpers they share. Apps on tey/kit draw their run UI with a kit recipe over these.
            $vue = __DIR__.'/../resources/js/docket';
            $this->publishes(collect(scandir($vue) ?: [])
                ->filter(fn (string $file) => (bool) preg_match('/\.(vue|ts)$/', $file))
                ->mapWithKeys(fn (string $file) => [$vue.'/'.$file => resource_path('js/docket/'.$file)])
                ->all(), 'docket-vue');

            // The composables and helpers only, for an app that draws its own run UI (a kit or Bakery recipe): no components, and the
            // component-free barrel as `@/docket`'s index.
            $this->publishes(collect(scandir($vue) ?: [])
                ->filter(fn (string $file) => str_ends_with($file, '.ts') && $file !== 'index.ts')
                ->mapWithKeys(fn (string $file) => [$vue.'/'.$file => resource_path('js/docket/'.$file)])
                ->put(__DIR__.'/../stubs/docket-js-index.ts', resource_path('js/docket/index.ts'))
                ->all(), 'docket-js');

            $this->publishes([
                __DIR__.'/../resources/views' => resource_path('views/vendor/docket'),
            ], 'docket-views');

            // Publishing re-dates each copy, so Laravel's own "already exists" check (by file name) never matches
            // an earlier copy. Offer only migrations whose name, without its date, the app doesn't have yet.
            $undated = fn (string $path) => preg_replace('/^\d{4}_\d{2}_\d{2}_\d{6}_/', '', basename($path));
            $published = array_map($undated, glob(database_path('migrations/*.php')) ?: []);
            $this->publishesMigrations(collect(glob(__DIR__.'/../database/migrations/*.php') ?: [])
                ->reject(fn (string $file) => in_array($undated($file), $published, true))
                ->mapWithKeys(fn (string $file) => [$file => database_path('migrations/'.basename($file))])
                ->all(), 'docket-migrations');
        }
    }
}
