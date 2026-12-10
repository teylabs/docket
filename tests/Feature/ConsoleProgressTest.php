<?php

use Symfony\Component\Console\Output\BufferedOutput;
use Tey\Docket\Facades\Docket;
use Tey\Docket\Run;
use Tey\Docket\RunStatus;
use Tey\Docket\Tests\Fixtures\ReportingWork;

it('draws an inline run\'s progress and its outcome counts by failure code', function () {
    $output = new BufferedOutput;

    $ticket = Docket::withProgressBar($output)->run('legacy.import', function (Run $run) {
        $run->step('import')->total(5);
        $run->itemSucceeded('row:1')->itemSucceeded('row:2');
        $run->itemFailed('row:3', code: 'row.invalid')->itemFailed('row:4', code: 'row.invalid');
        $run->itemFailed('row:5', code: 'row.duplicate');
    });

    $text = $output->fetch();
    expect($ticket->status)->toBe(RunStatus::Partial)
        ->and($text)->toContain('legacy.import · import')
        ->and($text)->toContain('5/5')
        ->and($text)->toContain('100%')
        ->and($text)->toContain('Succeeded 2')
        ->and($text)->toContain('Failed 3 (row.invalid 2, row.duplicate 1)')
        ->and($text)->toContain('Skipped 0');
});

it('finishes the bar and rethrows when the work throws', function () {
    $output = new BufferedOutput;

    expect(fn () => Docket::withProgressBar($output)->run('broken', function (Run $run) {
        $run->total(3)->itemSucceeded('a');
        throw new RuntimeException('boom');
    }))->toThrow(RuntimeException::class, 'boom');

    $text = $output->fetch();
    expect($text)->toContain('failed')->and($text)->toContain('1/3')->and($text)->toContain('Succeeded 1');
});

it('draws a job run with dispatchSync and refuses a queued dispatch', function () {
    $output = new BufferedOutput;
    $ticket = Docket::job(new ReportingWork('one'))->withProgressBar($output)->dispatchSync();

    expect($ticket->status->value)->toBeIn(['succeeded', 'partial'])
        ->and($output->fetch())->toContain('Succeeded');

    expect(fn () => Docket::job(new ReportingWork('two'))->withProgressBar(new BufferedOutput)->dispatch())
        ->toThrow(InvalidArgumentException::class, 'use run() or dispatchSync()');
});
