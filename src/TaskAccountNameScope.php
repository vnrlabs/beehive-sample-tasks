<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\SampleTasks;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class TaskAccountNameScope
{
    /** Add host tenant and contextual name disclosure predicates to the related account query. */
    public function constrain(Builder $accounts, Model&Authenticatable $viewer): void {}
}
