<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\SampleTasks;

use DateTimeImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as SearchBuilder;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;
use Throwable;
use VnrLabs\Beehive\PlatformHookContracts\HookArguments;
use VnrLabs\Beehive\PlatformHookContracts\HookDispatcher;

/** @internal */
final readonly class TaskListing
{
    private const array NAME_SORTS = [
        'owner_name' => 'task_owner_account.display_name',
        'assignee_name' => 'task_assignee_account.display_name',
    ];

    public function __construct(private TaskAccess $access, private TaskNames $names, private Container $app) {}

    public function query(TaskFilters $filters): TaskListQuery
    {
        $query = $this->access->query(TaskPermissions::READ);
        $this->perPage($filters);
        $coreSort = in_array($filters->sort, ['title', 'priority', 'due_date', 'status', 'created_at', ...array_keys(self::NAME_SORTS)], true);
        if ((! $coreSort && (strlen($filters->sort) > 128 || ! preg_match('/\A[a-z][a-z0-9-]*(?:\.[a-z][a-z0-9_-]*){2,}\z/', $filters->sort)))
            || ! in_array($filters->direction, ['asc', 'desc'], true)) {
            throw new InvalidArgumentException('sample-tasks::tasks.invalid_filters');
        }

        $search = $filters->search;
        $terms = null;
        if ($search !== null && $search !== '') {
            if (! mb_check_encoding($search, 'UTF-8') || mb_strlen($search) > 255 || str_contains($search, "\0")) {
                throw new InvalidArgumentException('sample-tasks::tasks.invalid_filters');
            }
            $terms = $query->getQuery()->forNestedWhere();
            $this->search($terms, $search);
        }

        foreach (['status' => [$filters->statuses, TaskStatus::class], 'priority' => [$filters->priorities, TaskPriority::class]] as $column => [$selected, $enum]) {
            $selected = is_array($selected) ? $selected : [$selected];
            if (! array_is_list($selected) || array_filter($selected, static fn (mixed $value): bool => ! $value instanceof $enum) !== []) {
                throw new InvalidArgumentException('sample-tasks::tasks.invalid_filters');
            }
            if ($selected !== []) {
                $query->whereIn('sample_tasks.'.$column, array_column($selected, 'value'));
            }
        }
        foreach (['owner_id' => $filters->ownerId, 'assignee_id' => $filters->assigneeId] as $column => $id) {
            if ($id !== null) {
                $query->where('sample_tasks.'.$column, $this->access->accountKey($id));
            }
        }
        if ($filters->unassigned) {
            $query->whereNull('sample_tasks.assignee_id');
        }
        if ($filters->overdue) {
            $query->where('sample_tasks.due_date', '<', self::today())
                ->whereIn('sample_tasks.status', [TaskStatus::Open->value, TaskStatus::InProgress->value]);
        }

        $this->dates($query, 'due_date', $filters->dueFrom, $filters->dueThrough);
        $this->dates($query, 'created_at', $filters->createdFrom, $filters->createdThrough);

        $contribution = new TaskListQuery($this->names->join($query), $terms);
        $this->applyExtension($contribution, $filters);
        $contribution->requireAcknowledgements($filters->extensions, $coreSort ? null : $filters->sort);
        if ($terms !== null) {
            $query->getQuery()->addNestedWhereQuery($terms);
        }
        if ($coreSort) {
            $this->order($query->reorder(), $filters);
        }
        $query->orderBy('sample_tasks.id', $filters->direction);

        return $contribution;
    }

    private function order(Builder $query, TaskFilters $filters): void
    {
        if ($filters->sort === 'priority') {
            $direction = $filters->direction === 'asc' ? 'ASC' : 'DESC';
            $query->orderByRaw("CASE sample_tasks.priority WHEN 'low' THEN 1 WHEN 'normal' THEN 2 WHEN 'high' THEN 3 WHEN 'urgent' THEN 4 END ".$direction);
        } else {
            $column = self::NAME_SORTS[$filters->sort] ?? 'sample_tasks.'.$filters->sort;
            if ($filters->sort === 'due_date' || isset(self::NAME_SORTS[$filters->sort])) {
                $wrapped = $query->getQuery()->getGrammar()->wrap($column);
                $query->orderByRaw("CASE WHEN {$wrapped} IS NULL THEN 1 ELSE 0 END");
            }
            $query->orderBy($column, $filters->direction);
        }

    }

    public function perPage(TaskFilters $filters): int
    {
        $perPage = $filters->perPage ?? config('sample-tasks.pagination.per_page');
        if ($perPage < 1 || $perPage > config('sample-tasks.pagination.max_per_page')
            || $filters->page < 1 || $filters->page > intdiv(PHP_INT_MAX, $perPage)) {
            throw new InvalidArgumentException('sample-tasks::tasks.invalid_filters');
        }

        return $perPage;
    }

    public static function today(): string
    {
        return Date::now(config('app.timezone'))->toDateString();
    }

    private function applyExtension(TaskListQuery $contribution, TaskFilters $filters): void
    {
        if (! $this->app->bound(HookDispatcher::class)) {
            return;
        }
        try {
            $returned = $this->app->make(HookDispatcher::class)->applyFilters(TaskListQuery::HOOK, $contribution, new HookArguments([
                'search' => $filters->search,
                'extensions' => $filters->extensions,
                'sort' => $filters->sort,
                'direction' => $filters->direction,
            ]));
        } catch (AuthorizationException $denied) {
            throw $denied;
        } catch (Throwable) {
            throw new InvalidArgumentException('sample-tasks::tasks.invalid_query_extension');
        }

        if ($returned !== $contribution) {
            throw new InvalidArgumentException('sample-tasks::tasks.invalid_query_extension');
        }
    }

    private function search(SearchBuilder $terms, string $search): void
    {
        $pattern = '%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        $numeric = filter_var($search, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $numeric = $numeric !== false && (string) $numeric === $search ? $numeric : null;
        $accountKey = $this->access->actor()->getKeyType() === 'int' ? $numeric : $search;
        $terms->whereRaw("sample_tasks.title LIKE ? ESCAPE '!'", [$pattern])
            ->orWhereRaw("sample_tasks.description LIKE ? ESCAPE '!'", [$pattern])
            ->orWhereRaw("task_owner_account.display_name LIKE ? ESCAPE '!'", [$pattern])
            ->orWhereRaw("task_assignee_account.display_name LIKE ? ESCAPE '!'", [$pattern]);
        if ($numeric !== null) {
            $terms->orWhere('sample_tasks.id', $numeric);
        }
        if ($accountKey !== null) {
            $terms->orWhere('sample_tasks.owner_id', $accountKey)->orWhere('sample_tasks.assignee_id', $accountKey);
        }
    }

    private function dates(Builder $query, string $column, ?string $from, ?string $through): void
    {
        $from = TaskFields::date($from);
        $through = TaskFields::date($through);
        if ($from !== null && $through !== null && $from > $through) {
            throw new InvalidArgumentException('sample-tasks::tasks.invalid_filters');
        }
        if ($from !== null) {
            $query->where('sample_tasks.'.$column, '>=', $column === 'created_at' ? $from.' 00:00:00' : $from);
        }
        if ($through !== null) {
            if ($column === 'created_at') {
                $nextDay = new DateTimeImmutable($through)->modify('+1 day')->format('Y-m-d');
                $query->where('sample_tasks.'.$column, '<', $nextDay.' 00:00:00');
            } else {
                $query->where('sample_tasks.'.$column, '<=', $through);
            }
        }
    }
}
