<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\SampleTasks\Examples;

use Illuminate\Contracts\Auth\Access\Gate;
use VnrLabs\Beehive\PlatformHookContracts\FilterHook;
use VnrLabs\Beehive\PlatformHookContracts\HookArguments;
use VnrLabs\Beehive\SampleTasks\TaskAccess;
use VnrLabs\Beehive\SampleTasks\TaskPermissions;
use VnrLabs\Beehive\SampleTasks\TaskPolicy;

final readonly class TaskActionAvailabilityFilter implements FilterHook
{
    public function __construct(private Gate $gate, private TaskAccess $tasks) {}

    public function priority(): int
    {
        return 50;
    }

    public function handle(mixed $value, mixed ...$args): mixed
    {
        $arguments = $args[1] ?? null;
        if (! $arguments instanceof HookArguments || ! is_array($value) || ! $this->gate->allows(TaskPermissions::READ)) {
            return $value;
        }

        $ids = $arguments->get('taskIds', []);
        if (! is_array($ids) || $ids === [] || count($ids) > 100
            || array_filter($ids, static fn (mixed $id): bool => ! is_string($id) || (string) (int) $id !== $id || (int) $id < 1) !== []) {
            return $value;
        }

        $readable = $this->tasks->query(TaskPermissions::READ)->whereKey($ids)->get()->filter(
            fn ($task): bool => $this->gate->allows(TaskPolicy::ACCESS, $task),
        );
        if ($readable->isEmpty()) {
            return $value;
        }

        $eligible = [];
        $ids = $readable->modelKeys();
        foreach ([TaskPermissions::UPDATE, TaskPermissions::DELETE, TaskPermissions::ASSIGN, TaskPermissions::STATUS_UPDATE] as $operation) {
            $eligible[$operation] = $this->gate->allows($operation)
                ? array_fill_keys($this->tasks->query($operation)->whereKey($ids)->pluck('id')->all(), true)
                : [];
        }

        foreach ($readable as $task) {
            $id = $task->getKey();
            $value[$id]['sample_tasks'] = [
                'can_update' => $task->status->editable() && isset($eligible[TaskPermissions::UPDATE][$id]),
                'can_delete' => isset($eligible[TaskPermissions::DELETE][$id]),
                'can_assign' => $task->status->editable() && isset($eligible[TaskPermissions::ASSIGN][$id]),
                'allowed_statuses' => isset($eligible[TaskPermissions::STATUS_UPDATE][$id])
                    ? array_column($task->status->allowedTransitions(), 'value')
                    : [],
            ];
        }

        return $value;
    }
}
