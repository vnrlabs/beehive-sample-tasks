<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\SampleTasks;

use SensitiveParameter;

final readonly class TaskFilters
{
    public array $extensions;

    /** @param TaskStatus|list<TaskStatus> $statuses
     * @param  TaskPriority|list<TaskPriority>  $priorities
     */
    public function __construct(
        public ?string $search = null,
        public TaskStatus|array $statuses = [],
        public TaskPriority|array $priorities = [],
        public int|string|null $ownerId = null,
        public int|string|null $assigneeId = null,
        public bool $unassigned = false,
        public ?string $dueFrom = null,
        public ?string $dueThrough = null,
        public bool $overdue = false,
        public ?string $createdFrom = null,
        public ?string $createdThrough = null,
        public string $sort = 'created_at',
        public string $direction = 'desc',
        public ?int $perPage = null,
        public int $page = 1,
        #[SensitiveParameter] array $extensions = [],
    ) {
        $this->extensions = TaskExtensionValues::validate($extensions);
    }
}
