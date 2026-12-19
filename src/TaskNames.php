<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\SampleTasks;

use Illuminate\Database\Eloquent\Builder;
use LogicException;

/** @internal */
final readonly class TaskNames
{
    public function __construct(private TaskAccess $access, private TaskAccountNameScope $scope) {}

    /** @param Builder<Task> $tasks Already limited to the reader's task scope. */
    public function join(Builder $tasks): Builder
    {
        $viewer = $this->access->actor();
        $class = config('user-management.model');
        $accounts = new $class;
        if ($accounts->getConnection() !== $tasks->getModel()->getConnection()) {
            throw new LogicException('sample-tasks::tasks.incompatible_account_schema');
        }

        $visible = $accounts->newQuery()
            ->select($accounts->getQualifiedKeyName().' as account_id', $accounts->qualifyColumn('name').' as display_name')
            ->distinct()
            ->where(fn (Builder $accounts) => $this->scope->constrain($accounts, $viewer));

        return $tasks->leftJoinSub(clone $visible, 'task_owner_account', 'task_owner_account.account_id', '=', 'sample_tasks.owner_id')
            ->leftJoinSub($visible, 'task_assignee_account', 'task_assignee_account.account_id', '=', 'sample_tasks.assignee_id')
            ->select('sample_tasks.*', 'task_owner_account.display_name as owner_name', 'task_assignee_account.display_name as assignee_name');
    }
}
