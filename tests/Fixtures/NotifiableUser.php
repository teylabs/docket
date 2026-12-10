<?php

namespace Tey\Docket\Tests\Fixtures;

use Illuminate\Notifications\Notifiable;

class NotifiableUser extends User
{
    use Notifiable;

    protected $table = 'users';
}
