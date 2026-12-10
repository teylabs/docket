<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Tey\Docket\Dispatch\Lifecycle;
use Tey\Docket\Facades\Docket;
use Tey\Docket\Run;
use Tey\Docket\RunStatus;
use Tey\Docket\Tests\Fixtures\QueuedWork;
use Tey\Docket\Ticket;

function shardTree(): Ticket
{
    return Docket::run('shards.rebuild', function (Run $run) {
        foreach ([1, 2, 3] as $shard) {
            Docket::run("shard.$shard", function (Run $child) use ($shard) {
                $child->total(4)->itemSucceeded('a')->itemSucceeded('b');
                if ($shard === 2) {
                    $child->itemFailed('c', code: 'row.invalid');
                }
                if ($shard === 1) {
                    Docket::run('shard.1.part', fn (Run $part) => $part->log('part.done'));
                }
                $child->log('shard.indexed');
            });
        }
    });
}

/**
 * @param  array<string, mixed>  $arguments
 * @return array{int, string}
 */
function watch(array $arguments): array
{
    $code = Artisan::call('docket:watch', $arguments);

    return [$code, Artisan::output()];
}

it('prints the root roll-up and one line per child, by name, to the requested depth', function () {
    shardTree();

    [$code, $text] = watch(['run' => 'shards.rebuild']);
    $lines = array_values(array_filter(explode("\n", $text)));

    expect($code)->toBe(0)
        ->and($lines)->toHaveCount(4)
        ->and($lines[0])->toContain('shards.rebuild')->toContain('partial')->toContain('children 3 · 2 succeeded · 1 partial')
        ->and($lines[1])->toContain('├ shard.1')->toContain('succeeded')->toContain('3 of 5 (60%)')->toContain('shard.indexed')
        ->and($lines[2])->toContain('├ shard.2')->toContain('partial')->toContain('3 of 4 (75%)')
        ->and($lines[3])->toContain('└ shard.3')
        ->and($text)->not->toContain('shard.1.part');

    [, $deep] = watch(['run' => 'shards.rebuild', '--depth' => 2]);
    expect($deep)->toContain('│ └ shard.1.part')->toContain('part.done');
});

it('follows a run by token and refuses an unknown run', function () {
    $ticket = Docket::run('report.build', fn () => null);

    [$code, $text] = watch(['run' => $ticket->token]);
    expect($code)->toBe(0)->and($text)->toContain('report.build')->toContain('succeeded');

    [$code, $text] = watch(['run' => 'nothing.here']);
    expect($code)->toBe(1)->and($text)->toContain('No run has the token or name [nothing.here]');
});

it('redraws until the run finishes and exits non-zero when it failed', function () {
    Queue::fake();
    $ticket = Docket::job(new QueuedWork)->name('rows.import')->dispatch();

    Sleep::fake();
    Sleep::whenFakingSleep(function () use ($ticket) {
        app(Lifecycle::class)->finish($ticket->id, RunStatus::Failed, ['code' => 'run.exception', 'params' => []]);
    });

    [$code, $text] = watch(['run' => 'rows.import', '--interval' => 5]);

    expect($code)->toBe(1)
        ->and(substr_count($text, 'rows.import'))->toBe(2)
        ->and($text)->toContain('queued')->toContain('failed');
    Sleep::assertSleptTimes(1);
});
