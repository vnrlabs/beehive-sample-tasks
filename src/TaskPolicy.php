<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\SampleTasks;

use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Eloquent\Model;

class TaskPolicy
{
    public const string ACCESS = 'accessSampleTask';

    public const string CREATE = 'createSampleTask';

    public function __construct(private readonly Gate $gate) {}

    public function accessSampleTask(Model $actor, Task $task): bool
    {
        return $this->gate->forUser($actor)->allows(TaskPermissions::MANAGE_ALL)
            || $task->owner_id === $actor->getKey() || $task->assignee_id === $actor->getKey();
    }

    public function createSampleTask(Model $actor): bool
    {
        return true;
    }
}
