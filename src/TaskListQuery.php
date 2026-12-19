<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\SampleTasks;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as SearchBuilder;
use InvalidArgumentException;

/** Native query contribution passed as the mixed filter value. */
final class TaskListQuery
{
    public const string HOOK = 'sample-tasks.task.list.query';

    private array $handledFilters = [];

    private array $handledSorts = [];

    private array $projection = [];

    private array $aliases = [];

    /**
     * @param  Builder<Task>  $query  Add native joins, predicates, selected aliases and allowed ordering.
     * @param  SearchBuilder|null  $search  Add OR predicates here for the caller's global search.
     */
    public function __construct(public readonly Builder $query, public readonly ?SearchBuilder $search) {}

    public function acknowledgeFilters(string $namespace): void
    {
        $this->handledFilters[] = $namespace;
    }

    public function acknowledgeSort(string $sort): void
    {
        $this->handledSorts[] = $sort;
    }

    /** Register already-authorized selected aliases in one extension namespace. */
    public function project(string $namespace, array $fields): void
    {
        TaskExtensionValues::validate([$namespace => []]);
        foreach ($fields as $field => $alias) {
            if (! is_string($field) || ! preg_match('/\A[a-z][a-z0-9_]{0,62}\z/', $field)
                || ! is_string($alias) || ! preg_match('/\Atask_extension_[a-z0-9_]{1,48}\z/', $alias)
                || isset($this->projection[$namespace][$field]) || isset($this->aliases[$alias])) {
                throw new InvalidArgumentException('sample-tasks::tasks.invalid_query_extension');
            }

            $this->projection[$namespace][$field] = $alias;
            $this->aliases[$alias] = true;
        }
    }

    /** @internal */
    public function requireAcknowledgements(array $extensions, ?string $sort): void
    {
        $requested = array_keys($extensions);
        $handled = $this->handledFilters;
        sort($requested, SORT_STRING);
        sort($handled, SORT_STRING);
        if ($requested !== $handled || $this->handledSorts !== ($sort === null ? [] : [$sort])) {
            throw new InvalidArgumentException('sample-tasks::tasks.unhandled_query_extension');
        }
    }

    /** @internal */
    public function extensionsFor(Task $task): array
    {
        $extensions = [];
        $attributes = $task->getAttributes();
        foreach ($this->projection as $namespace => $fields) {
            foreach ($fields as $field => $alias) {
                if (! array_key_exists($alias, $attributes)) {
                    throw new InvalidArgumentException('sample-tasks::tasks.invalid_query_extension');
                }
                $extensions[$namespace][$field] = $attributes[$alias];
            }
        }

        return TaskExtensionValues::validate($extensions);
    }
}
