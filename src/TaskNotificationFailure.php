<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\SampleTasks;

use RuntimeException;

/** @internal */
final class TaskNotificationFailure extends RuntimeException
{
    public function __construct(private readonly string $channel, private readonly string $operationId)
    {
        parent::__construct('sample-tasks::tasks.notification_failed');
    }

    public function context(): array
    {
        return ['channel' => $this->channel, 'operationId' => $this->operationId];
    }
}
