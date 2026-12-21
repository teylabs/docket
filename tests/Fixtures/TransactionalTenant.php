<?php

namespace Tey\Docket\Tests\Fixtures;

use Illuminate\Support\Facades\DB;

/** A tenant whose context lives in a transaction, as a row-level security tenant's does: it is entered and left with the transaction around it. */
class TransactionalTenant extends Tenant
{
    protected $table = 'tenants';

    public function execute(callable $callable): mixed
    {
        return DB::transaction(fn (): mixed => parent::execute($callable));
    }
}
