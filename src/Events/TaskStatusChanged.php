<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\SampleTasks\Events;

use VnrLabs\Beehive\PlatformContracts\AuditContext;
use VnrLabs\Beehive\SampleTasks\TaskStatus;

final readonly class TaskStatusChanged
{
    public function __construct(
        public string $taskId,
        public string $action,
        public AuditContext $context,
        public TaskStatus $previousStatus,
        public TaskStatus $newStatus,
    ) {}
}
