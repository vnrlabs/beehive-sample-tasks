<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\SampleTasks;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Factory as Auth;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/** @internal */
final readonly class TaskAccess
{
    public function __construct(private Gate $gate, private Auth $auth, private TaskQueryScope $scope) {}

    public function actor(): Model&Authenticatable
    {
        $actor = $this->auth->guard()->user();
        $class = config('user-management.model');
        if (! is_string($class) || ! $actor instanceof Model || ! is_a($actor, $class) || ! $actor->exists
            || $actor->getRawOriginal($actor->getKeyName()) !== $actor->getKey()) {
            throw new AuthorizationException('sample-tasks::tasks.local_actor_required');
        }
        $configured = new $class;
        if ($configured->getConnection() !== $actor->getConnection() || $configured->getTable() !== $actor->getTable()
            || $configured->getKeyName() !== $actor->getKeyName() || $configured->getKeyType() !== $actor->getKeyType()) {
            throw new AuthorizationException('sample-tasks::tasks.local_actor_required');
        }

        return $actor;
    }

    public function accountKey(int|string $id): int|string
    {
        $type = $this->actor()->getKeyType();
        if ($type === 'int' ? ! is_int($id) || $id < 1 : ! is_string($id) || $id === '' || strlen($id) > 255 || str_contains($id, "\0") || ! mb_check_encoding($id, 'UTF-8')) {
            throw new InvalidArgumentException('sample-tasks::tasks.invalid_account_key');
        }

        return $id;
    }

    public function create(): Model&Authenticatable
    {
        $this->gate->authorize(TaskPermissions::CREATE);
        $actor = $this->actor();
        $this->gate->authorize(TaskPolicy::CREATE, Task::class);

        return $actor;
    }

    public function authorizeInitialAssignment(): void
    {
        $this->gate->authorize(TaskPermissions::ASSIGN);
    }

    /** @return Builder<Task> */
    public function query(string $operation): Builder
    {
        $this->gate->authorize($operation);

        return $this->scope->apply(Task::query(), $this->actor(), $operation);
    }

    public function target(string $operation, int|string $id, bool $lock = false): Task
    {
        $query = $this->query($operation);
        $task = ($lock ? $query->lockForUpdate() : $query)->findOrFail($id);

        return $this->authorizeTarget($task);
    }

    public function authorizeTarget(Task $task): Task
    {
        $this->gate->authorize(TaskPolicy::ACCESS, $task);

        return $task;
    }
}
