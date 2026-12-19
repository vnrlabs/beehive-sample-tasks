<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\SampleTasks\Events;

use VnrLabs\Beehive\PlatformContracts\AuditContext;

final readonly class TaskUpdated
{
    public function __construct(
        public string $taskId,
        public string $action,
        public AuditContext $context,
    ) {}
}
