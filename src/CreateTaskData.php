<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\SampleTasks;

use SensitiveParameter;

final readonly class CreateTaskData
{
    public array $extensions;

    public function __construct(
        public string $title,
        public ?string $description = null,
        public TaskPriority $priority = TaskPriority::Normal,
        public ?string $dueDate = null,
        #[SensitiveParameter] array $extensions = [],
        public int|string|null $assigneeId = null,
    ) {
        $this->extensions = TaskExtensionValues::validate($extensions);
    }
}
