<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\SampleTasks;

use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;
use VnrLabs\Beehive\PlatformHookContracts\HookArguments;
use VnrLabs\Beehive\PlatformHookContracts\HookDispatcher;

/** @internal */
final readonly class TaskRead
{
    public const string ENRICH = 'sample-tasks.task.enrich';

    public function __construct(private Container $app) {}

    /** @param list<Task> $tasks Already authorized task page or detail. @return list<TaskData> */
    public function project(array $tasks, ?TaskListQuery $query = null): array
    {
        $projected = [];
        foreach (array_chunk($tasks, 100) as $batch) {
            $extensions = $this->enrich(array_map(static fn (Task $task): string => (string) $task->getKey(), $batch));
            foreach ($batch as $task) {
                $information = $extensions[$task->getKey()] ?? [];
                $selected = $query?->extensionsFor($task) ?? [];
                foreach ($selected as $namespace => $fields) {
                    $extra = $information[$namespace] ?? [];
                    if (array_intersect_key($fields, $extra) !== []) {
                        $this->warn('sample-tasks::tasks.query_projection_collision');
                    }
                    $information[$namespace] = $fields + $extra;
                }
                $projected[] = TaskData::fromTask($task, $information);
            }
        }

        return $projected;
    }

    private function enrich(array $ids): array
    {
        if (! $this->app->bound(HookDispatcher::class)) {
            return [];
        }

        try {
            $results = $this->app->make(HookDispatcher::class)->applyFilters(self::ENRICH, [], new HookArguments(['taskIds' => $ids]));
            if (! is_array($results) || array_diff_key($results, array_fill_keys($ids, true)) !== []) {
                throw new InvalidArgumentException('sample-tasks::tasks.invalid_extensions');
            }
            foreach ($results as $id => $extensions) {
                if (! is_array($extensions)) {
                    throw new InvalidArgumentException('sample-tasks::tasks.invalid_extensions');
                }
                $results[$id] = TaskExtensionValues::validate($extensions, allowSampleTasks: true);
            }

            return $results;
        } catch (Throwable) {
            $this->warn('sample-tasks::tasks.enrichment_failed');

            return [];
        }
    }

    private function warn(string $key): void
    {
        try {
            Log::warning($key);
        } catch (Throwable) {
            // Optional enrichment reporting must not hide an authorized result.
        }
    }
}
