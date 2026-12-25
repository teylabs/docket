<?php

namespace Tey\Docket\Dispatch;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Tey\Docket\Run;
use Tey\Docket\RunStatus;

/**
 * Fails a run whose work stopped reporting for longer than its stale interval (`run.stalled`). `docket:prune --stale` sweeps
 * every unfinished run with it; reading a run (its poll routes, `Docket::find()`) checks that one, and a parent waiting on
 * children checks them (at most once a minute per parent), so an app with no frequent scheduler still answers a dead run, or a
 * parent whose child was lost, as failed.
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

    /** Seconds between checks of one waiting parent's children on read. */
    private const CHILDREN_EVERY = 60;

    /**
     * Fails the run if it is stale, re-checked under a row lock so a racing read or prune fails it once. A parent waiting on children
     * checks its unfinished children the same way instead, so a lost child fails and rolls up into it. Returns whether any run failed.
     */
    public static function reap(Run $candidate): bool
    {
        if (! $candidate->finished() && $candidate->pending_children > 0) {
            return self::reapChildren($candidate);
        }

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

    private static function reapChildren(Run $parent): bool
    {
        if (! Cache::add('docket:stale-children:'.$parent->id, true, self::CHILDREN_EVERY)) {
            return false;
        }

        $reaped = false;
        foreach ($parent->children()->unfinished()->lazyById() as $child) {
            $reaped = self::reap($child) || $reaped;
        }

        return $reaped;
    }
}
