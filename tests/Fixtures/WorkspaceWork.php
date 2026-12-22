<?php

namespace Tey\Docket\Tests\Fixtures;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Tey\Docket\Docketable;

/** Work about a workspace record that enters the workspace itself, as a host's job does, and reports inside it. */
class WorkspaceWork implements ShouldQueue
{
    use Docketable, Queueable;

    public function __construct(public bool $fails = false) {}

    public function handle(): void
    {
        $workspace = RlsWorkspace::current();

        if (! $workspace instanceof RlsWorkspace) {
            throw new \LogicException('The worker made no workspace current.');
        }

        $workspace->execute(function (): void {
            DB::table('work_results')->insert(['label' => 'workspace:'.RowSecurity::current()]);
            $this->docket()?->total(1)->itemSucceeded('row-1');
        });

        if ($this->fails) {
            throw new \RuntimeException('The work failed.');
        }
    }
}
