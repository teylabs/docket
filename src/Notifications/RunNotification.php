<?php

namespace Tey\Docket\Notifications;

use Closure;
use Illuminate\Notifications\Notification;
use InertiaUI\Notifications\InboxMessage;
use InertiaUI\Notifications\ToastAction;
use InertiaUI\Notifications\ToastType;
use Tey\Docket\Run;

/**
 * The inbox row for a finished run: its label as the title, the outcome (or the failure reason) as the body, Download for an
 * output and Retry for a run the recipient may retry. Sent once per run, so a retried worker does not send it twice.
 *
 * @api
 */
class RunNotification extends Notification
{
    /** @param  (Closure(InboxMessage, Run): InboxMessage)|null  $describe */
    public function __construct(public readonly Run $run, private readonly ?Closure $describe = null, private readonly bool $mayRetry = false) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['inbox'];
    }

    public function toInbox(object $notifiable): InboxMessage
    {
        $run = $this->run;
        $labels = config()->array('docket.runs.labels', []);
        $label = is_string($labels[$run->name] ?? null) ? $labels[$run->name] : $run->name;
        $poll = url(trim(config()->string('docket.routes.prefix'), '/').'/runs/'.$run->token);
        $succeeded = $run->succeeded();

        $message = InboxMessage::make($label)
            ->body($succeeded ? $this->copy('succeeded', 'Done') : ($run->failed() ? Run::reasonFor($run->failureCode()) : $this->copy('partial', 'Finished with some problems')))
            ->toast($succeeded ? ToastType::Success : ToastType::Error)
            ->category($run->notify)
            ->once('docket-run-'.$run->id);

        if (config()->boolean('docket.routes.enabled')) {
            if ($succeeded && $run->output !== null) {
                $message->action(ToastAction::make('Download')->url($poll.'/download'));
            }

            if (! $succeeded && $this->mayRetry) {
                $message->action(ToastAction::make($this->copy('retry', 'Try again'))->post($poll.'/retry'));
            }
        }

        return $this->describe === null ? $message : ($this->describe)($message, $run);
    }

    private function copy(string $key, string $default): string
    {
        $copy = config('docket.runs.copy.'.$key);

        return is_string($copy) ? $copy : $default;
    }
}
