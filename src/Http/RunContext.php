<?php

namespace Tey\Docket\Http;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tey\Docket\Listing\RunList;
use Tey\Docket\Run;

/**
 * Runs the rest of a Docket request inside the host's `contextUsing()` wrap, given the run its token names (found without that
 * context, which is why the wrap can enter the run's tenant). The controller's own lookup and policy checks then run inside it.
 *
 * @internal
 */
class RunContext
{
    public function __construct(private readonly RunList $list) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->route('token');
        $run = is_string($token) ? Run::query()->where('token', $token)->first() : null;

        return $this->list->inContext($request, $run, fn (): Response => $next($request));
    }
}
