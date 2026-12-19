<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\SampleTasks;

/** @internal */
enum TaskChange: string
{
    case Created = 'task.created';
    case Updated = 'task.updated';
    case Assignment = 'task.assignment-changed';
    case Status = 'task.status-changed';
    case Completed = 'task.completed';
    case Reopened = 'task.reopened';
    case Deleted = 'task.deleted';

    public function fields(): array
    {
        return match ($this) {
            self::Created => ['title', 'description', 'priority', 'due_date', 'owner_id', 'assignee_id', 'status', 'completed_at'],
            self::Updated => ['title', 'description', 'priority', 'due_date'],
            self::Assignment => ['assignee_id'],
            self::Status, self::Completed, self::Reopened => ['status', 'completed_at'],
            self::Deleted => ['deleted_at'],
        };
    }
}
