<?php

namespace Tey\Docket\Console;

use Symfony\Component\Console\Helper\ProgressBar as Bar;
use Symfony\Component\Console\Output\OutputInterface;
use Tey\Docket\ItemStatus;
use Tey\Docket\Run;

/**
 * @internal
 *
 * Draws one run's progress in a console while its work runs in this process, then prints the outcome counts. It redraws from the stored
 * run whenever the run or a run in its tree reports, at most every 100 ms, so it shows the same numbers a page would. The bars drawing
 * now live in the scoped ProgressBars service.
 */
class ProgressBar
{
    private Bar $bar;

    private float $drawnAt = 0;

    public function __construct(public readonly Run $run, private OutputInterface $output)
    {
        $this->bar = new Bar($output);
        $this->bar->setBarCharacter('▓');
        $this->bar->setEmptyBarCharacter('░');
        $this->bar->setProgressCharacter('');
    }

    public function start(): void
    {
        $this->draw(true, start: true);
    }

    /** Redraws when a run in this bar's tree changed. */
    public function changed(Run $run): void
    {
        if ($run->id === $this->run->id || ($run->root_run_id !== null && $run->root_run_id === ($this->run->root_run_id ?? $this->run->id))) {
            $this->draw(false);
        }
    }

    public function finish(): void
    {
        // Not Symfony's finish(), which fills the bar: a failed or cancelled run stops where it stopped.
        $this->draw(true);
        $run = $this->run;

        $failed = $run->items()->where('status', ItemStatus::Failed)->whereNotNull('code')
            ->selectRaw('code, count(*) as aggregate')->groupBy('code')->orderByDesc('aggregate')->orderBy('code')
            ->pluck('aggregate', 'code')
            ->map(fn (mixed $count, string $code) => $code.' '.number_format(is_numeric($count) ? (int) $count : 0))->implode(', ');

        $this->output->writeln(['', '']);
        $this->output->writeln(sprintf(
            ' %s  <info>Succeeded</info> %s   <error>Failed</error> %s%s   <comment>Skipped</comment> %s',
            $run->status->value,
            number_format($run->succeeded_count),
            number_format($run->failed_count),
            $failed === '' ? '' : " ($failed)",
            number_format($run->skipped_count),
        ));
    }

    private function draw(bool $force, bool $start = false): void
    {
        $now = microtime(true);
        if (! $force && $now - $this->drawnAt < 0.1) {
            return;
        }
        $this->drawnAt = $now;

        $run = $this->run->refresh();
        $total = $run->total;
        $this->bar->setFormat($total === null
            ? " %message%\n %current% [%bar%] %elapsed:6s%  %memory:6s%"
            : " %message%\n %current%/%max% [%bar%] %percent:3s%%  %elapsed:6s%  %memory:6s%");
        $this->bar->setMessage($run->step === null ? $run->name : "{$run->name} · {$run->step}");
        if ($start) {
            $this->bar->start($total ?? 0);
        } else {
            $this->bar->setMaxSteps($total ?? 0);
        }
        $this->bar->setProgress($total === null ? $run->done : min($run->done, $total));
        if ($force) {
            // setProgress() skips frames Symfony thinks came too soon; the first and last frames must show.
            $this->bar->display();
        }
    }
}
