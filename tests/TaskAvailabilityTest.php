<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\TestCase;
use VnrLabs\Beehive\PlatformHookContracts\HookArguments;
use VnrLabs\Beehive\PlatformHookContracts\HookContext;
use VnrLabs\Beehive\PlatformHookContracts\HookDispatcher;
use VnrLabs\Beehive\SampleTasks\Examples\TaskActionAvailabilityFilter;
use VnrLabs\Beehive\SampleTasks\Task;
use VnrLabs\Beehive\SampleTasks\TaskPermissions;
use VnrLabs\Beehive\SampleTasks\TaskService;
use VnrLabs\Beehive\SampleTasks\TaskStatus;
use VnrLabs\Beehive\SampleTasks\UpdateTaskData;

require_once __DIR__.'/TaskHost.php';

final class TaskAvailabilityTest extends TestCase
{
    public function test_opt_in_action_hints_share_grants_scope_and_status_without_authorizing_mutation(): void
    {
        TaskHost::run(function (Application $app): void {
            $operator = TaskHost::account('Owner and assignee');
            $other = TaskHost::account('Other');
            $app['auth']->guard()->setUser($operator);
            $gate = $app->make(Gate::class);
            foreach ([TaskPermissions::READ, TaskPermissions::UPDATE, TaskPermissions::DELETE, TaskPermissions::ASSIGN, TaskPermissions::STATUS_UPDATE] as $permission) {
                $gate->define($permission, static fn (): bool => true);
            }
            $ids = [];
            foreach ([
                [$operator->getKey(), null, TaskStatus::Open],
                [$other->getKey(), $operator->getKey(), TaskStatus::Open],
                [$operator->getKey(), null, TaskStatus::Completed],
                [$other->getKey(), null, TaskStatus::Open],
            ] as [$owner, $assignee, $status]) {
                $task = new Task;
                $task->forceFill(['title' => 'Review', 'owner_id' => $owner, 'assignee_id' => $assignee, 'status' => $status])->save();
                $ids[] = $task->getKey();
            }

            $service = $app->make(TaskService::class);
            self::assertSame([], $service->get($ids[0])->extensions);
            $tag = 'hook.filter:sample-tasks.task.enrich';
            self::assertSame([], collect($app->tagged($tag))->all());
            $app->tag(TaskActionAvailabilityFilter::class, $tag);
            $app->instance(HookDispatcher::class, new class($app) implements HookDispatcher
            {
                public function __construct(private readonly Application $app) {}

                public function doAction(string $name, ?HookArguments $arguments = null, ?HookContext $context = null): void {}

                public function applyFilters(string $name, mixed $value, ?HookArguments $arguments = null, ?HookContext $context = null): mixed
                {
                    foreach ($this->app->tagged('hook.filter:'.$name) as $filter) {
                        $value = $filter->handle($value, $context, $arguments);
                    }

                    return $value;
                }
            });
            $db = $app['db']->connection();
            $db->enableQueryLog();
            $result = $service->list()->keyBy('id');
            self::assertCount(3, $result);
            self::assertArrayNotHasKey($ids[3], $result);
            self::assertCount(7, $db->getQueryLog(), 'The filter uses bounded batch queries.');
            $open = ['can_update' => true, 'can_delete' => true, 'can_assign' => true, 'allowed_statuses' => ['in_progress', 'not_applicable', 'completed']];
            self::assertSame($open, $result[$ids[0]]->extensions['sample_tasks']);
            self::assertSame($open, $result[$ids[1]]->extensions['sample_tasks']);
            self::assertSame(['can_update' => false, 'can_delete' => true, 'can_assign' => false, 'allowed_statuses' => ['open']], $result[$ids[2]]->extensions['sample_tasks']);

            try {
                $service->update($ids[2], new UpdateTaskData(title: 'Tampered affordance'));
                self::fail('UI hints cannot bypass business rules.');
            } catch (DomainException $failure) {
                self::assertSame('sample-tasks::tasks.reopen_required', $failure->getMessage());
            }
            $gate->define(TaskPermissions::UPDATE, static fn (): bool => false);
            self::assertFalse($service->get($ids[0])->extensions['sample_tasks']['can_update']);
            $this->expectException(AuthorizationException::class);
            $service->update($ids[0], new UpdateTaskData(title: 'Stale affordance'));
        });
    }
}
