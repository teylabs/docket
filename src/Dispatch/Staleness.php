<?php

namespace Tey\Docket\Dispatch;

use Carbon\CarbonInterface;
use Tey\Docket\Run;
use Tey\Docket\RunStatus;

/**
 * Fails a run whose work stopped reporting for longer than its stale interval (`run.stalled`). `docket:prune --stale` sweeps
 * every unfinished run with it; reading a run (its poll routes, `Docket::find()`) checks that one, so an app with no frequent
 * scheduler still answers a dead run as failed.
 *
 * @internal
 */
class Staleness
{
    /** Whether the run was past its interval with no report; cheap enough to call on every read. */
    public static function due(Run $run): bool
    {
        if ($run->finished() || $run->pending_children > 0) {
            return false;
        }
        $reported = $run->getAttribute('last_report_at');
        $seconds = $run->stale_after ?? config()->integer('docket.stale_after');

        return $reported instanceof CarbonInterface && $reported->copy()->addSeconds($seconds)->lessThan(now()->startOfSecond());
    }

    /** Fails the run if it is stale, re-checked under a row lock so a racing read or prune fails it once. Returns whether it did. */
    public static function reap(Run $candidate): bool
    {
        if (! self::due($candidate)) {
            return false;
        }

        return $candidate->getConnection()->transaction(function () use ($candidate): bool {
            $run = Run::query()->lockForUpdate()->find($candidate->id);
            if ($run === null || ! self::due($run)) {
                return false;
            }

            app(Lifecycle::class)->finish($run->id, RunStatus::Failed, ['code' => 'run.stalled', 'params' => []]);

            return true;
        }, 5);
    }
}
