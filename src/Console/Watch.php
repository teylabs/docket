<?php

namespace Tey\Docket\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Sleep;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Output\StreamOutput;
use Tey\Docket\Dispatch\Staleness;
use Tey\Docket\Log;
use Tey\Docket\Run;
use Tey\Docket\RunStatus;
use Tey\Docket\Trees\Traversal;

/**
 * @internal
 *
 * Follows a run and its children in a terminal until the run finishes. The console is the operator's own, so it reads the stored tree
 * directly rather than through a viewer's policy.
 */
class Watch extends Command
{
    protected $signature = 'docket:watch
                            {run : A run token, or the name of the newest run to follow}
                            {--depth=1 : How many levels of children to show}
                            {--interval=1 : Seconds between reads}';

    protected $description = 'Follow a run and its children until it finishes';

    public function handle(): int
    {
        $argument = $this->input->getArgument('run');
        $argument = is_string($argument) ? $argument : '';
        $run = Run::query()->where('token', $argument)->first()
            ?? Run::query()->where('name', $argument)->orderByDesc('created_at')->orderByDesc('id')->first();

        if ($run === null) {
            $this->components->error("No run has the token or name [$argument].");

            return self::FAILURE;
        }

        $depth = max(0, (int) $this->option('depth'));
        $interval = max(0.1, (float) $this->option('interval'));
        $output = $this->output->getOutput();
        // Redraw in place on a terminal; a log or a pipe gets a new frame only when something changed. Not a console section: Symfony
        // clears those only when colour is on, so under NO_COLOR they would append.
        $terminal = $output instanceof StreamOutput && stream_isatty($output->getStream());
        $drawn = null;

        while (true) {
            if (Staleness::reap($run)) {
                $run->refresh();
            }

            $frame = $this->frame($run, $depth);
            if ($frame !== $drawn) {
                if ($terminal && $drawn !== null) {
                    $output->write(sprintf("\x1b[%dA\x1b[0J", count($drawn)), false, OutputInterface::OUTPUT_RAW);
                }
                $this->output->writeln($frame);
                $drawn = $frame;
            }

            if ($run->finished() && ! $run->settling()) {
                break;
            }

            Sleep::for($interval)->seconds();
            $run->refresh();
        }

        return in_array($run->status, [RunStatus::Failed, RunStatus::Cancelled], true) ? self::FAILURE : self::SUCCESS;
    }

    /** @return list<string> */
    private function frame(Run $root, int $depth): array
    {
        /** @var Collection<int, Run> $runs */
        $runs = $depth === 0 ? new Collection : app(Traversal::class)->descendants($root, $depth);
        $ids = [$root->id, ...$runs->pluck('id')->all()];
        $logs = Log::query()->whereIn('id', Log::query()->selectRaw('max(id)')->whereIn('run_id', $ids)->groupBy('run_id'))->pluck('code', 'run_id');

        $lines = [$this->row($root, '', $logs, $this->rollUp($root))];
        $this->branch($root, $runs->groupBy('parent_run_id'), $logs, '', $lines);

        $width = max([0, ...array_map(fn (array $line) => mb_strlen($line[0]), $lines)]);

        return array_map(fn (array $line) => rtrim(' '.$line[0].str_repeat(' ', $width - mb_strlen($line[0])).'  '.$line[1]), $lines);
    }

    /**
     * @param  Collection<string, Collection<int, Run>>  $children
     * @param  Collection<string, mixed>  $logs
     * @param  list<array{string, string}>  $lines
     */
    private function branch(Run $parent, Collection $children, Collection $logs, string $indent, array &$lines): void
    {
        $siblings = $children->get($parent->id, collect())->values();

        foreach ($siblings as $index => $child) {
            $last = $index === $siblings->count() - 1;
            $lines[] = $this->row($child, $indent.($last ? '└ ' : '├ '), $logs, null);
            $this->branch($child, $children, $logs, $indent.($last ? '  ' : '│ '), $lines);
        }
    }

    /**
     * @param  Collection<string, mixed>  $logs
     * @return array{string, string}
     */
    private function row(Run $run, string $prefix, Collection $logs, ?string $extra): array
    {
        $status = str_pad($run->status->value, 9);
        $status = match ($run->status) {
            RunStatus::Failed => "<fg=red>$status</>",
            RunStatus::Partial, RunStatus::Cancelled => "<fg=yellow>$status</>",
            RunStatus::Succeeded => "<fg=green>$status</>",
            default => $status,
        };
        $log = $logs->get($run->id);

        return [$prefix.$run->name, $status.'  '.str_pad((string) $run->progress, 24).'  '.($extra ?? (is_string($log) ? $log : ''))];
    }

    private function rollUp(Run $run): string
    {
        if ($run->children_total === 0) {
            return '';
        }

        $parts = ["children {$run->children_total}"];
        foreach (['running', 'succeeded', 'partial', 'failed'] as $state) {
            $count = $run->getAttribute("children_$state");
            $count = is_numeric($count) ? (int) $count : 0;
            if ($count > 0) {
                $parts[] = "$count $state";
            }
        }

        return implode(' · ', $parts);
    }
}
