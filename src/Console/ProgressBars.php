<?php

namespace Tey\Docket\Console;

use Symfony\Component\Console\Output\OutputInterface;
use Tey\Docket\Run;

/** @internal The console progress bars drawing in this process, keyed by run id. */
class ProgressBars
{
    /** @var array<string, ProgressBar> */
    private array $drawing = [];

    public function start(Run $run, OutputInterface $output): ProgressBar
    {
        $bar = $this->drawing[$run->id] = new ProgressBar($run, $output);
        $bar->start();

        return $bar;
    }

    public function finish(ProgressBar $bar): void
    {
        unset($this->drawing[$bar->run->id]);
        $bar->finish();
    }

    /** Called by the reporter after each change it writes. */
    public function changed(Run $run): void
    {
        foreach ($this->drawing as $bar) {
            $bar->changed($run);
        }
    }
}
