<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\SampleTasks;

use Illuminate\Contracts\Config\Repository;
use InvalidArgumentException;

final readonly class TaskPagination
{
    public function __construct(private Repository $config) {}

    public function validate(): void
    {
        $default = $this->config->get('sample-tasks.pagination.per_page');
        $max = $this->config->get('sample-tasks.pagination.max_per_page');
        if (! is_int($default) || ! is_int($max) || $default < 1 || $default > $max || $max > 100) {
            throw new InvalidArgumentException('sample-tasks::tasks.invalid_pagination_configuration');
        }
    }
}
