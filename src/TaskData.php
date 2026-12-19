<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\SampleTasks;

final readonly class TaskData
{
    public function __construct(
        public int $id,
        public string $title,
        public ?string $description,
        public int|string $ownerId,
        public int|string|null $assigneeId,
        public TaskStatus $status,
        public TaskPriority $priority,
        public ?string $dueDate,
        public ?string $completedAt,
        public ?string $createdAt,
        public ?string $updatedAt,
        public array $extensions = [],
        public ?string $ownerName = null,
        public ?string $assigneeName = null,
    ) {}

    /** @internal Project a task after applying permission and resource checks. */
    public static function fromTask(Task $task, array $extensions = []): self
    {
        return new self(
            $task->getKey(), $task->title, $task->description, $task->owner_id, $task->assignee_id,
            $task->status, $task->priority, $task->due_date?->format('Y-m-d'),
            $task->completed_at?->format(DATE_ATOM), $task->created_at?->format(DATE_ATOM),
            $task->updated_at?->format(DATE_ATOM), $extensions, $task->getAttributes()['owner_name'] ?? null, $task->getAttributes()['assignee_name'] ?? null,
        );
    }
}
