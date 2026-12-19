<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\SampleTasks;

use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class TaskQueryScope
{
    public function __construct(private readonly Gate $gate) {}

    /** @param Builder<Task> $query */
    public function apply(Builder $query, Model $actor, string $operation): Builder
    {
        $query->where(fn (Builder $host) => $this->constrain($host, $actor, $operation));
        if ($this->gate->forUser($actor)->allows(TaskPermissions::MANAGE_ALL)) {
            return $query;
        }

        return $query->where(static function (Builder $owned) use ($actor): void {
            $owned->where('sample_tasks.owner_id', $actor->getKey())->orWhere('sample_tasks.assignee_id', $actor->getKey());
        });
    }

    /** Apply additional host boundaries before the grouped relationship predicate. */
    protected function constrain(Builder $query, Model $actor, string $operation): void {}
}
