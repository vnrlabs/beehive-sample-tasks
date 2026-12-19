<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\SampleTasks;

use SensitiveParameter;

final readonly class UpdateTaskData
{
    public array $extensions;

    public function __construct(
        public string|Omitted $title = Omitted::Field,
        public string|Omitted|null $description = Omitted::Field,
        public TaskPriority|Omitted $priority = Omitted::Field,
        public string|Omitted|null $dueDate = Omitted::Field,
        #[SensitiveParameter] array $extensions = [],
    ) {
        $this->extensions = TaskExtensionValues::validate($extensions);
    }
}
