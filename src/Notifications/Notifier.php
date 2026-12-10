<?php

namespace Tey\Docket\Notifications;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;
use InertiaUI\Notifications\InboxMessage;
use Tey\Docket\Run;
use Tey\Docket\RunStatus;

/**
 * Tells a run's initiator, in inertiaui/notifications' inbox, that the run finished. Only runs that opted in with `notify()`
 * (or `docket.notifications.default`), and only when that package is installed.
 *
 * @internal
 */
class Notifier
{
    /** @var (Closure(InboxMessage, Run): InboxMessage)|null */
    private ?Closure $describe = null;

    /** @param  Closure(InboxMessage, Run): InboxMessage  $describe */
    public function describeUsing(Closure $describe): void
    {
        $this->describe = $describe;
    }

    public function finished(Run $run): void
    {
        if ($run->notify === null || $run->status === RunStatus::Cancelled || ! $run->finished() || ! class_exists(InboxMessage::class)) {
            return;
        }

        $initiator = $run->initiator;
        if (! $initiator instanceof Authenticatable || ! method_exists($initiator, 'notify')) {
            return;
        }

        $initiator->notify(new RunNotification($run, $this->describe, Gate::forUser($initiator)->allows('retry', $run)));
    }
}
