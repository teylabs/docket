<?php

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use InertiaUI\Notifications\InboxMessage;
use InertiaUI\Notifications\NotificationsServiceProvider;
use Tey\Docket\Events\RunFinished;
use Tey\Docket\Exceptions\RunFailed;
use Tey\Docket\Facades\Docket;
use Tey\Docket\Notifications\Notifier;
use Tey\Docket\Policies\RunPolicy;
use Tey\Docket\Run;
use Tey\Docket\RunStatus;
use Tey\Docket\Tests\Fixtures\NotifiableUser;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

beforeEach(function () {
    app()->register(NotificationsServiceProvider::class);
    foreach (glob(__DIR__.'/../../vendor/inertiaui/notifications/database/migrations/*.php') ?: [] as $path) {
        (require $path)->up();
    }
    signInAs(1);
    actingAs(NotifiableUser::query()->findOrFail(1));
});

/** @return list<array<string, mixed>> */
function inbox(): array
{
    return DB::table('inbox_notifications')->get()->map(fn ($row) => [...json_decode($row->data, true), 'category' => $row->category, 'unique_key' => $row->unique_key])->all();
}

it('sends the initiator a success row, with Download for an output recorded by a RunFinished listener', function () {
    Storage::fake('local');
    Storage::disk('local')->put('r.pdf', '%PDF-1.7');
    Event::listen(RunFinished::class, fn (RunFinished $event) => Run::query()->findOrFail($event->run->id)->output('r.pdf', 'local', mime: 'application/pdf'));

    $run = Docket::name('report.build')->notify()->run(fn () => null)->run();

    $rows = inbox();
    expect($rows)->toHaveCount(1)
        ->and($rows[0]['title'])->toBe('report.build')
        ->and($rows[0]['body'])->toBe('Done')
        ->and($rows[0]['category'])->toBe('runs')
        ->and($rows[0]['unique_key'])->toContain($run->id)
        ->and(json_encode($rows[0], JSON_UNESCAPED_SLASHES))->toContain('/docket/runs/'.$run->token.'/download')
        ->and(json_encode($rows[0], JSON_UNESCAPED_SLASHES))->not->toContain('/retry');
});

it('sends a failed run\'s reason with Retry, under the run\'s own category', function () {
    config(['docket.runs.reasons' => ['report.broken' => 'The template is missing.']]);

    try {
        Docket::name('report.build')->notify('reports')->run(fn () => throw new RunFailed('report.broken'));
    } catch (Throwable) {
    }

    $rows = inbox();
    expect($rows)->toHaveCount(1)
        ->and($rows[0]['body'])->toBe('The template is missing.')
        ->and($rows[0]['category'])->toBe('reports')
        ->and(json_encode($rows[0], JSON_UNESCAPED_SLASHES))->toContain('/retry')
        ->and(json_encode($rows[0], JSON_UNESCAPED_SLASHES))->not->toContain('/download');
});

it('leaves out Retry when the initiator may not retry', function () {
    Gate::policy(Run::class, DenyRetry::class);

    try {
        Docket::name('report.build')->notify()->run(fn () => throw new RuntimeException('boom'));
    } catch (Throwable) {
    }

    expect(inbox())->toHaveCount(1)->and(json_encode(inbox()[0], JSON_UNESCAPED_SLASHES))->not->toContain('/retry');
});

it('sends nothing for a run that did not opt in, a cancelled run, or a child under the config default', function () {
    Docket::name('quiet')->run(fn () => null);
    config(['docket.notifications.default' => true]);
    Docket::name('opted-out')->notify(false)->run(fn () => null);
    Docket::name('parent')->run(fn () => Docket::name('child')->run(fn () => null));
    $cancelled = Run::create(['name' => 'stopped', 'status' => RunStatus::Cancelled, 'finished_at' => now(), 'notify' => 'runs', 'initiator_type' => NotifiableUser::class, 'initiator_id' => '1']);
    app(Notifier::class)->finished($cancelled);

    expect(array_column(inbox(), 'title'))->toBe(['parent']);
});

it('sends a run\'s notification once, even when its finish is handled twice', function () {
    $run = Docket::name('report.build')->notify()->run(fn () => null)->run();
    app(Notifier::class)->finished($run->fresh());

    expect(inbox())->toHaveCount(1);
});

it('lets the app adjust the message', function () {
    Docket::notifyUsing(fn (InboxMessage $message, Run $run) => $message->url('/reports/'.$run->name));
    Docket::name('weekly')->notify()->run(fn () => null);

    expect(inbox()[0]['url'])->toBe('/reports/weekly');
});

it('redirects a viewer to a freshly signed output link, and hides the run from anyone else', function () {
    Storage::fake('local');
    Storage::disk('local')->put('r.pdf', '%PDF-1.7');
    $run = Docket::name('report.build')->run(fn () => null)->run();
    $run->output('r.pdf', 'local', mime: 'application/pdf');

    $location = get('/docket/runs/'.$run->token.'/download')->assertRedirect()->headers->get('Location');
    expect($location)->toContain('/docket/runs/'.$run->token.'/output?')->toContain('signature=');
    get($location)->assertOk();

    actingAs(signInAs(2));
    get('/docket/runs/'.$run->token.'/download')->assertNotFound();
});

class DenyRetry extends RunPolicy
{
    public function retry(Authenticatable $user, Run $run): bool
    {
        return false;
    }
}
