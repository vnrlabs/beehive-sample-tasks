<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\SampleTasks;

final readonly class TaskMutationResult
{
    public function __construct(public int $id) {}
}
