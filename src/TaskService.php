<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\SampleTasks;

use Closure;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Date;
use RuntimeException;
use VnrLabs\Beehive\UserManagement\AccountFacts;
use VnrLabs\Beehive\UserManagement\UserService;

final readonly class TaskService
{
    public function __construct(
        private TaskAccess $access,
        private TaskWrite $write,
        private TaskListing $listing,
        private TaskNames $names,
        private TaskRead $reads,
        private UserService $users,
    ) {}

    public function get(int $id): TaskData
    {
        $task = $this->names->join($this->access->query(TaskPermissions::READ))->findOrFail($id);

        return $this->reads->project([$this->access->authorizeTarget($task)])[0];
    }

    /** @return LengthAwarePaginator<int, TaskData> */
    public function list(TaskFilters $filters = new TaskFilters): LengthAwarePaginator
    {
        $contribution = $this->listing->query($filters);
        try {
            $page = $contribution->query->paginate($this->listing->perPage($filters), page: $filters->page);
        } catch (QueryException) {
            throw new RuntimeException('sample-tasks::tasks.list_query_failed');
        }
        $page->setCollection(collect($this->reads->project($page->items(), $contribution)));

        return $page;
    }

    public function count(TaskFilters $filters = new TaskFilters): int
    {
        $contribution = $this->listing->query($filters);

        try {
            return $contribution->query->toBase()->getCountForPagination();
        } catch (QueryException) {
            throw new RuntimeException('sample-tasks::tasks.list_query_failed');
        }
    }

    public function summary(): TaskSummary
    {
        $counts = $this->access->query(TaskPermissions::READ)->toBase()->selectRaw(
            'COUNT(*) AS total,
            COUNT(CASE WHEN status = ? THEN 1 END) AS open_count,
            COUNT(CASE WHEN status = ? THEN 1 END) AS progress_count,
            COUNT(CASE WHEN status = ? THEN 1 END) AS completed_count,
            COUNT(CASE WHEN status = ? THEN 1 END) AS inapplicable_count,
            COUNT(CASE WHEN status IN (?, ?) AND due_date < ? THEN 1 END) AS overdue_count',
            [
                TaskStatus::Open->value, TaskStatus::InProgress->value,
                TaskStatus::Completed->value, TaskStatus::NotApplicable->value,
                TaskStatus::Open->value, TaskStatus::InProgress->value, TaskListing::today(),
            ],
        )->first();

        return new TaskSummary((int) $counts->total, (int) $counts->open_count, (int) $counts->progress_count,
            (int) $counts->completed_count, (int) $counts->inapplicable_count, (int) $counts->overdue_count);
    }

    public function create(CreateTaskData $input): TaskMutationResult
    {
        $actor = $this->access->create();
        $task = new Task;
        $attributes = [
            'title' => TaskFields::title($input->title),
            'description' => TaskFields::description($input->description),
            'priority' => $input->priority,
            'due_date' => TaskFields::date($input->dueDate),
            'owner_id' => $actor->getKey(),
            'status' => TaskStatus::Open,
            'completed_at' => null,
        ];

        return $task->getConnection()->transaction(function () use ($task, $input, $attributes, $actor): TaskMutationResult {
            $assignee = $input->assigneeId === null ? $actor->getKey() : $this->access->accountKey($input->assigneeId);
            if ($assignee !== $actor->getKey()) {
                $this->access->authorizeInitialAssignment();
                $this->ensureEligibleAssignee($assignee);
            }
            $this->write->save($task, TaskChange::Created, $attributes + ['assignee_id' => $assignee], $input->extensions);

            return new TaskMutationResult($task->getKey());
        });
    }

    public function update(int $id, UpdateTaskData $input): TaskMutationResult
    {
        return $this->mutate($id, TaskPermissions::UPDATE, function (Task $task) use ($input): void {
            $this->ensureEditable($task);
            $attributes = [
                'title' => $input->title === Omitted::Field ? Omitted::Field : TaskFields::title($input->title),
                'description' => $input->description === Omitted::Field ? Omitted::Field : TaskFields::description($input->description),
                'priority' => $input->priority,
                'due_date' => $input->dueDate === Omitted::Field ? Omitted::Field : TaskFields::date($input->dueDate),
            ];
            $this->write->save(
                $task,
                TaskChange::Updated,
                array_filter($attributes, static fn (mixed $value): bool => $value !== Omitted::Field),
                $input->extensions,
            );
        });
    }

    public function assign(int $id, int|string|null $assigneeId): TaskMutationResult
    {
        return $this->mutate($id, TaskPermissions::ASSIGN, function (Task $task) use ($assigneeId): void {
            $this->ensureEditable($task);
            $assignee = $assigneeId === null ? null : $this->access->accountKey($assigneeId);
            if ($assignee === $task->assignee_id) {
                return;
            }

            if ($assignee !== null) {
                $this->ensureEligibleAssignee($assignee);
            }

            $this->write->save($task, TaskChange::Assignment, ['assignee_id' => $assignee]);
        });
    }

    public function updateStatus(int $id, TaskStatus $status): TaskMutationResult
    {
        return $this->mutate($id, TaskPermissions::STATUS_UPDATE, function (Task $task) use ($status): void {
            $previous = $task->status;
            if ($previous === $status) {
                return;
            }
            if (! in_array($status, $previous->allowedTransitions(), true)) {
                throw new DomainException('sample-tasks::tasks.invalid_transition');
            }
            $change = match (true) {
                $status === TaskStatus::Completed => TaskChange::Completed,
                ! $previous->editable() => TaskChange::Reopened,
                default => TaskChange::Status,
            };
            $this->write->save($task, $change, [
                'status' => $status,
                'completed_at' => $status === TaskStatus::Completed ? Date::now('UTC') : null,
            ]);
        });
    }

    public function delete(int $id): TaskMutationResult
    {
        return $this->mutate($id, TaskPermissions::DELETE,
            fn (Task $task) => $this->write->save($task, TaskChange::Deleted, []));
    }

    private function ensureEligibleAssignee(int|string $assignee): void
    {
        $actor = $this->access->actor();
        if ($assignee === $actor->getKey()) {
            $facts = AccountFacts::fromAccount($actor);
            $eligible = $facts->active && ! $facts->deleted;
        } else {
            $account = $this->users->get($assignee);
            $eligible = $account->active && $account->deletedAt === null;
        }
        if (! $eligible) {
            throw new DomainException('sample-tasks::tasks.ineligible_assignee');
        }
    }

    private function ensureEditable(Task $task): void
    {
        if (! $task->status->editable()) {
            throw new DomainException('sample-tasks::tasks.reopen_required');
        }
    }

    /** @param Closure(Task): void $change */
    private function mutate(int $id, string $permission, Closure $change): TaskMutationResult
    {
        return (new Task)->getConnection()->transaction(function () use ($id, $permission, $change): TaskMutationResult {
            $task = $this->access->target($permission, $id, lock: true);
            $change($task);

            return new TaskMutationResult($task->getKey());
        });
    }
}
