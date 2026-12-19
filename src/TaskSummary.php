<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\SampleTasks;

final readonly class TaskSummary
{
    public function __construct(
        public int $total,
        public int $open,
        public int $inProgress,
        public int $completed,
        public int $notApplicable,
        public int $overdue,
    ) {}
}
