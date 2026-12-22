<?php

namespace Tey\Docket\Tests\Fixtures;

/**
 * A workspace that is a spatie/laravel-multitenancy tenant whose execute() enters row-level security, as a host's workspace does.
 *
 * @property int $id
 */
class RlsWorkspace extends Tenant
{
    protected $table = 'tenants';

    public function execute(callable $callable): mixed
    {
        return RowSecurity::enter($this->id, fn (): mixed => parent::execute($callable));
    }
}
