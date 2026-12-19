<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Date;
use PHPUnit\Framework\TestCase;
use VnrLabs\Beehive\PlatformContracts\AuditEntry;
use VnrLabs\Beehive\PlatformContracts\AuditRecorder;
use VnrLabs\Beehive\SampleTasks\CreateTaskData;
use VnrLabs\Beehive\SampleTasks\Events\TaskAssignmentChanged;
use VnrLabs\Beehive\SampleTasks\Events\TaskCreated;
use VnrLabs\Beehive\SampleTasks\Events\TaskDeleted;
use VnrLabs\Beehive\SampleTasks\Events\TaskStatusChanged;
use VnrLabs\Beehive\SampleTasks\Events\TaskUpdated;
use VnrLabs\Beehive\SampleTasks\Task;
use VnrLabs\Beehive\SampleTasks\TaskData;
use VnrLabs\Beehive\SampleTasks\TaskFilters;
use VnrLabs\Beehive\SampleTasks\TaskMutationResult;
use VnrLabs\Beehive\SampleTasks\TaskPermissions;
use VnrLabs\Beehive\SampleTasks\TaskPriority;
use VnrLabs\Beehive\SampleTasks\TaskQueryScope;
use VnrLabs\Beehive\SampleTasks\TaskService;
use VnrLabs\Beehive\SampleTasks\TaskStatus;
use VnrLabs\Beehive\SampleTasks\TaskSummary;
use VnrLabs\Beehive\SampleTasks\UpdateTaskData;
use VnrLabs\Beehive\UserManagement\LocalUser;
use VnrLabs\Beehive\UserManagement\UserPermissions;
use VnrLabs\Beehive\UserManagement\UserPolicy;

require_once __DIR__.'/TaskHost.php';

final class TaskServiceTest extends TestCase
{
    public function test_create_owns_and_assigns_to_the_actor_without_implicitly_reading_details(): void
    {
        TaskHost::run(function (Application $app): void {
            [$service, $actor, $recorder] = $this->service($app, TaskPermissions::CREATE);
            $events = [];
            $app['events']->listen(TaskCreated::class, static function (TaskCreated $event) use (&$events): void {
                $events[] = $event;
            });
            $result = $service->create(new CreateTaskData('  Draft proposal  '));
            self::assertInstanceOf(TaskMutationResult::class, $result);
            self::assertSame(['id' => $result->id], get_object_vars($result));
            $row = Task::query()->findOrFail($result->id);
            self::assertSame('Draft proposal', $row->title);
            self::assertSame($actor->getKey(), $row->owner_id);
            self::assertSame($actor->getKey(), $row->assignee_id);
            self::assertSame(TaskStatus::Open, $row->status);
            self::assertSame(TaskPriority::Normal, $row->priority);
            self::assertNull($row->completed_at);
            self::assertNull($row->due_date);
            self::assertNull($row->description);
            self::assertSame('task.created', $recorder->entries[0]->action);
            self::assertSame((string) $row->getKey(), $events[0]->taskId);
            self::assertCount(1, $events);

            $result = $service->create(new CreateTaskData('Review', '  PRIVATE_DESCRIPTION ', TaskPriority::High, '2026-12-15'));
            $row = Task::query()->findOrFail($result->id);
            self::assertSame('PRIVATE_DESCRIPTION', $row->description);
            self::assertSame('2026-12-15', $row->due_date->format('Y-m-d'));
            self::assertSame(TaskPriority::High, $row->priority);
            self::assertStringNotContainsString('PRIVATE_DESCRIPTION', json_encode($recorder->entries[1]->changes, JSON_THROW_ON_ERROR));

            foreach ([new CreateTaskData(' '), new CreateTaskData('Invalid date', dueDate: '2026-02-30')] as $invalid) {
                try {
                    $service->create($invalid);
                    self::fail('Invalid input should fail.');
                } catch (InvalidArgumentException) {
                    self::assertSame(2, Task::query()->count());
                }
            }
            $app->make(Gate::class)->define(TaskPermissions::CREATE, static fn (): bool => false);
            try {
                $service->create(new CreateTaskData('Denied'));
                self::fail('Create permission is required.');
            } catch (AuthorizationException) {
                self::assertSame(2, Task::query()->count());
                self::assertCount(2, $recorder->entries);
            }
        });
    }

    public function test_partial_edit_preserves_omitted_fields_and_rejects_closed_or_unauthorized_edits(): void
    {
        TaskHost::run(function (Application $app): void {
            [$service, $actor, $recorder] = $this->service($app, TaskPermissions::CREATE, TaskPermissions::UPDATE);
            $events = [];
            $app['events']->listen(TaskUpdated::class, static function (TaskUpdated $event) use (&$events): void {
                $events[] = $event;
            });
            $id = $service->create(new CreateTaskData('Draft', 'PRIVATE_DESCRIPTION', dueDate: '2026-12-15'))->id;
            $service->update($id, new UpdateTaskData(title: ' Published ', priority: TaskPriority::Urgent));
            $task = Task::query()->findOrFail($id);
            self::assertSame('Published', $task->title);
            self::assertSame(TaskPriority::Urgent, $task->priority);
            self::assertSame('2026-12-15', $task->due_date->format('Y-m-d'));
            self::assertSame('PRIVATE_DESCRIPTION', $task->description);
            self::assertSame($actor->getKey(), $task->owner_id);

            $service->update($id, new UpdateTaskData(description: null, dueDate: null));
            self::assertNull($task->refresh()->description);
            self::assertNull($task->due_date);
            self::assertStringNotContainsString('PRIVATE_DESCRIPTION', json_encode($recorder->entries[2]->changes, JSON_THROW_ON_ERROR));
            self::assertCount(2, $events);
            $service->update($id, new UpdateTaskData(title: ' Published ', description: null));
            self::assertCount(2, $events);

            $task->forceFill(['status' => TaskStatus::Completed])->save();
            try {
                $service->update($id, new UpdateTaskData(title: 'Denied'));
                self::fail('Closed tasks must be reopened.');
            } catch (DomainException $failure) {
                self::assertSame('sample-tasks::tasks.reopen_required', $failure->getMessage());
            }
            $app->make(Gate::class)->define(TaskPermissions::UPDATE, static fn (): bool => false);
            try {
                $service->update($id, new UpdateTaskData(title: 'Denied'));
                self::fail('Update grant is required.');
            } catch (AuthorizationException) {
                self::assertSame('Published', $task->refresh()->title);
                self::assertCount(3, $recorder->entries);
            }
        });
    }

    public function test_scoped_reads_apply_literal_filters_and_stable_pagination(): void
    {
        TaskHost::run(function (Application $app): void {
            [$service, $actor] = $this->service($app, TaskPermissions::READ);
            $other = TaskHost::account('Other');
            $fixtures = [];
            foreach ([
                ['Rough %_ draft', $actor->getKey(), null, TaskPriority::High, TaskStatus::Open, '2026-12-11'],
                ['Review proposal', $other->getKey(), $actor->getKey(), TaskPriority::Urgent, TaskStatus::InProgress, '2026-12-12'],
                ['Closed earlier', $actor->getKey(), null, TaskPriority::Low, TaskStatus::Completed, '2026-12-10'],
                ['Hidden draft', $other->getKey(), null, TaskPriority::Normal, TaskStatus::Open, '2026-12-11'],
                ['Deleted draft', $actor->getKey(), null, TaskPriority::Normal, TaskStatus::Open, '2026-12-11'],
            ] as [$title, $owner, $assignee, $priority, $status, $due]) {
                $task = new Task;
                $task->forceFill([
                    'title' => $title, 'owner_id' => $owner, 'assignee_id' => $assignee,
                    'priority' => $priority, 'status' => $status, 'due_date' => $due,
                    'created_at' => '2026-12-10 23:59:59',
                ])->save();
                $fixtures[] = $task->getKey();
            }
            Task::query()->findOrFail($fixtures[4])->delete();
            self::assertSame(25, $service->list()->perPage());
            self::assertSame([$fixtures[2], $fixtures[1], $fixtures[0]], $service->list()->pluck('id')->all());
            self::assertSame([$fixtures[1]], $service->list(new TaskFilters(perPage: 1, page: 2))->pluck('id')->all());
            self::assertSame(3, $service->count());
            self::assertInstanceOf(TaskData::class, $service->get($fixtures[1]));
            self::assertSame([$fixtures[1], $fixtures[0], $fixtures[2]], $service->list(new TaskFilters(sort: 'priority'))->pluck('id')->all());

            $filters = new TaskFilters(search: '%_', statuses: [TaskStatus::Open, TaskStatus::InProgress],
                priorities: TaskPriority::High, ownerId: $actor->getKey(), unassigned: true,
                dueFrom: '2026-12-11', dueThrough: '2026-12-11', createdFrom: '2026-12-10', createdThrough: '2026-12-10');
            self::assertSame([$fixtures[0]], $service->list($filters)->pluck('id')->all());
            self::assertSame(1, $service->count($filters));
            self::assertSame(1, $service->count(new TaskFilters(assigneeId: $actor->getKey())));

            config(['app.timezone' => 'America/New_York']);
            Date::setTestNow(new DateTimeImmutable('2026-12-13T02:00:00Z'));
            try {
                self::assertSame([$fixtures[0]], $service->list(new TaskFilters(overdue: true))->pluck('id')->all());
            } finally {
                Date::setTestNow();
            }

            foreach ([new TaskFilters(statuses: ['bogus']), new TaskFilters(sort: 'title, id'), new TaskFilters(perPage: 101),
                new TaskFilters(page: 0), new TaskFilters(dueFrom: '2026-12-31', dueThrough: '2026-12-01')] as $invalid) {
                try {
                    $service->list($invalid);
                    self::fail('Invalid filters should be rejected.');
                } catch (InvalidArgumentException $failure) {
                    self::assertSame('sample-tasks::tasks.invalid_filters', $failure->getMessage());
                }
            }
            foreach ([$fixtures[3], $fixtures[4]] as $hidden) {
                try {
                    $service->get($hidden);
                    self::fail('Hidden and deleted tasks must be absent.');
                } catch (ModelNotFoundException) {
                    self::assertTrue(true);
                }
            }
            $app->make(Gate::class)->define(TaskPermissions::READ, static fn (): bool => false);
            $this->expectException(AuthorizationException::class);
            $service->list();
        });
    }

    public function test_summary_counts_only_scope_in_one_aggregate_and_respects_calendar(): void
    {
        TaskHost::run(function (Application $app): void {
            [$service, $actor] = $this->service($app, TaskPermissions::READ);
            self::assertEquals(new TaskSummary(0, 0, 0, 0, 0, 0), $service->summary());
            $other = TaskHost::account('Other');
            foreach ([
                [TaskStatus::Open, 8],
                [TaskStatus::InProgress, 7],
                [TaskStatus::Completed, 6],
                [TaskStatus::NotApplicable, 3],
            ] as [$status, $count]) {
                for ($i = 0; $i < $count; $i++) {
                    $task = new Task;
                    $task->forceFill([
                        'title' => $status->value.' '.$i, 'owner_id' => $actor->getKey(), 'status' => $status,
                        'due_date' => $status->editable() && $i > 1 ? ($i > 2 ? null : '2026-12-12') : '2026-12-10',
                    ])->save();
                }
            }
            foreach (['Unrelated', 'Host excluded', 'Deleted'] as $title) {
                $task = new Task;
                $task->forceFill(['title' => $title, 'owner_id' => $title === 'Unrelated' ? $other->getKey() : $actor->getKey()])->save();
                if ($title === 'Deleted') {
                    $task->delete();
                }
            }
            $gate = $app->make(Gate::class);
            $app->instance(TaskQueryScope::class, new class($gate) extends TaskQueryScope
            {
                protected function constrain(Builder $query, Model $actor, string $operation): void
                {
                    $query->where('title', '!=', 'Host excluded');
                }
            });
            $service = $app->make(TaskService::class);
            config(['app.timezone' => 'America/New_York']);
            Date::setTestNow(new DateTimeImmutable('2026-12-13T02:00:00Z'));
            $db = $app['db']->connection();
            $db->enableQueryLog();
            try {
                self::assertEquals(new TaskSummary(24, 8, 7, 6, 3, 4), $service->summary());
                self::assertCount(1, $db->getQueryLog());
                self::assertSame($service->count(), $service->summary()->total);
                $gate->define(TaskPermissions::MANAGE_ALL, static fn (): bool => true);
                self::assertEquals(new TaskSummary(25, 9, 7, 6, 3, 4), $service->summary());

                $db->flushQueryLog();
                $gate->define(TaskPermissions::READ, static fn (): bool => false);
                try {
                    $service->summary();
                    self::fail('Read grant is required before counting.');
                } catch (AuthorizationException) {
                    self::assertSame([], $db->getQueryLog());
                }
            } finally {
                Date::setTestNow();
            }
        });
    }

    public function test_reassignment_preserves_owner_requires_protected_account_selection_and_returns_only_id(): void
    {
        TaskHost::run(function (Application $app): void {
            [$service, $owner, $recorder] = $this->service($app, TaskPermissions::CREATE, TaskPermissions::ASSIGN, TaskPermissions::READ);
            $assignee = TaskHost::account('Assignee');
            $next = TaskHost::account('Next');
            $inactive = TaskHost::account('Inactive');
            $inactive->forceFill(['is_active' => false])->save();
            $id = $service->create(new CreateTaskData('Reassign me'))->id;
            $events = [];
            $app['events']->listen(TaskAssignmentChanged::class, static function (TaskAssignmentChanged $event) use (&$events): void {
                $events[] = $event;
            });
            $gate = $app->make(Gate::class);
            try {
                $service->assign($id, $assignee->getKey());
                self::fail('Selecting another account requires a user read grant.');
            } catch (AuthorizationException) {
                self::assertCount(1, $recorder->entries);
            }
            $gate->define(UserPermissions::USER_READ, static fn (): bool => true);
            $gate->define(UserPolicy::ACCOUNT, static fn (): bool => false);
            try {
                $service->assign($id, $assignee->getKey());
                self::fail('Account selection requires its resource policy.');
            } catch (AuthorizationException) {
                self::assertCount(1, $recorder->entries);
            }
            $gate->define(UserPolicy::ACCOUNT, static fn (): bool => true);
            try {
                $service->assign($id, $inactive->getKey());
                self::fail('Inactive accounts cannot receive new assignments.');
            } catch (DomainException $failure) {
                self::assertSame('sample-tasks::tasks.ineligible_assignee', $failure->getMessage());
            }

            $service->assign($id, $assignee->getKey());
            $app['auth']->guard()->setUser($assignee);
            $result = $service->assign($id, $next->getKey());
            self::assertSame(['id' => $id], get_object_vars($result));
            try {
                $service->get($id);
                self::fail('The previous assignee lost access.');
            } catch (ModelNotFoundException) {
                self::assertCount(2, $events);
            }

            $app['auth']->guard()->setUser($owner);
            $service->assign($id, null);
            $service->assign($id, null);
            $task = Task::query()->findOrFail($id);
            self::assertNull($task->assignee_id);
            self::assertSame($owner->getKey(), $task->owner_id);
            self::assertCount(3, $events);
            self::assertCount(4, $recorder->entries);
            $change = iterator_to_array($recorder->entries[2]->changes)[0];
            self::assertSame('assignee_id', $change->field);
            self::assertSame($assignee->getKey(), $change->before->value);
            self::assertSame($next->getKey(), $change->after->value);

            $gate->define(TaskPermissions::ASSIGN, static fn (): bool => false);
            $this->expectException(AuthorizationException::class);
            $service->assign($id, $owner->getKey());
        });
    }

    public function test_status_matrix_emits_one_audit_and_keeps_completion_on_repeated_request(): void
    {
        TaskHost::run(function (Application $app): void {
            [$service, $actor, $recorder] = $this->service($app, TaskPermissions::CREATE, TaskPermissions::STATUS_UPDATE);
            $id = $service->create(new CreateTaskData('Complete once'))->id;
            $task = Task::query()->findOrFail($id);
            $events = [];
            $app['events']->listen(TaskStatusChanged::class, static function (TaskStatusChanged $event) use (&$events): void {
                $events[] = $event;
            });
            Date::setTestNow(new DateTimeImmutable('2026-12-13T02:44:00Z'));
            try {
                foreach ([TaskStatus::InProgress, TaskStatus::Open, TaskStatus::NotApplicable, TaskStatus::Open, TaskStatus::Completed] as $next) {
                    $service->updateStatus($id, $next);
                }
                self::assertSame('2026-12-13T02:44:00+00:00', $task->refresh()->completed_at->format(DATE_ATOM));
                Date::setTestNow(new DateTimeImmutable('2026-12-13T03:00:00Z'));
                $service->updateStatus($id, TaskStatus::Completed);
                self::assertSame('2026-12-13T02:44:00+00:00', $task->refresh()->completed_at->format(DATE_ATOM));
                try {
                    $service->updateStatus($id, TaskStatus::InProgress);
                    self::fail('Closed tasks must reopen first.');
                } catch (DomainException $failure) {
                    self::assertSame('sample-tasks::tasks.invalid_transition', $failure->getMessage());
                }
                self::assertCount(5, $events);
                self::assertSame(TaskStatus::Open, $events[4]->previousStatus);
                self::assertSame(TaskStatus::Completed, $events[4]->newStatus);
                self::assertSame('task.completed', $recorder->entries[5]->action);

                $service->updateStatus($id, TaskStatus::Open);
                self::assertNull($task->refresh()->completed_at);
                self::assertSame('task.reopened', $recorder->entries[6]->action);
                self::assertSame([
                    'task.created', 'task.status-changed', 'task.status-changed', 'task.status-changed',
                    'task.reopened', 'task.completed', 'task.reopened',
                ], array_column($recorder->entries, 'action'));
            } finally {
                Date::setTestNow();
            }

            $app->make(Gate::class)->define(TaskPermissions::STATUS_UPDATE, static fn (): bool => false);
            $this->expectException(AuthorizationException::class);
            $service->updateStatus($id, TaskStatus::Completed);
        });
    }

    public function test_soft_delete_preserves_storage_and_accounts_and_rolls_back_failed_audit(): void
    {
        TaskHost::run(function (Application $app): void {
            [$service, $actor, $recorder] = $this->service($app, TaskPermissions::DELETE, TaskPermissions::READ);
            $owner = TaskHost::account('Different owner');
            $task = new Task;
            $task->forceFill(['title' => 'Closed work', 'owner_id' => $owner->getKey(), 'assignee_id' => $actor->getKey(), 'status' => TaskStatus::Completed])->save();
            $events = [];
            $app['events']->listen(TaskDeleted::class, static function (TaskDeleted $event) use (&$events): void {
                $events[] = $event;
            });
            $gate = $app->make(Gate::class);
            $gate->define(TaskPermissions::DELETE, static fn (): bool => false);
            try {
                $service->delete($task->getKey());
                self::fail('Delete grant is required.');
            } catch (AuthorizationException) {
                self::assertSame(1, $service->count());
            }
            $gate->define(TaskPermissions::DELETE, static fn (): bool => true);

            $app->instance(AuditRecorder::class, new class implements AuditRecorder
            {
                public function record(AuditEntry $entry): void
                {
                    throw new RuntimeException('fixture audit failure');
                }
            });
            try {
                $service->delete($task->getKey());
                self::fail('Delete must fail if its required audit fails.');
            } catch (RuntimeException $failure) {
                self::assertSame('fixture audit failure', $failure->getMessage());
            }
            self::assertSame(1, $service->count());
            self::assertSame([], $events);
            $app->instance(AuditRecorder::class, $recorder);
            $service->delete($task->getKey());

            self::assertSame(0, $service->summary()->total);
            self::assertSame(0, $service->list()->total());
            self::assertSame(0, $service->count());
            self::assertTrue(Task::withTrashed()->findOrFail($task->getKey())->trashed());
            self::assertSame(2, LocalUser::query()->count());
            self::assertCount(1, $events);
            self::assertCount(1, $recorder->entries);
            self::assertSame('task.deleted', $recorder->entries[0]->action);
            $changes = iterator_to_array($recorder->entries[0]->changes);
            self::assertSame(['deleted_at'], array_column($changes, 'field'));
            self::assertTrue($changes[0]->before->present);
            self::assertNull($changes[0]->before->value);
            self::assertNotNull($changes[0]->after->value);
            foreach ([$service->get(...), $service->delete(...)] as $operation) {
                try {
                    $operation($task->getKey());
                    self::fail('Deleted task should be absent from every normal operation.');
                } catch (ModelNotFoundException) {
                    self::assertCount(1, $recorder->entries);
                }
            }
        });
    }

    public function test_standalone_host_without_runtime_rolls_back_unhandled_combined_form(): void
    {
        TaskHost::run(function (Application $app): void {
            [$service] = $this->service($app, TaskPermissions::CREATE, TaskPermissions::READ);
            $db = $app['db']->connection();
            $db->getSchemaBuilder()->create('fixture_audit', static function (Blueprint $table): void {
                $table->string('subject_id');
            });
            $app->instance(AuditRecorder::class, new class($db) implements AuditRecorder
            {
                public function __construct(private readonly Connection $db) {}

                public function record(AuditEntry $entry): void
                {
                    $this->db->table('fixture_audit')->insert(['subject_id' => $entry->subjectId]);
                }
            });
            $id = $service->create(new CreateTaskData('Standalone task'))->id;
            self::assertSame('Standalone task', $service->get($id)->title);
            self::assertSame([], $service->get($id)->extensions);
            try {
                $service->create(new CreateTaskData('Needs runtime', extensions: ['example.estimate' => ['size' => 3]]));
                self::fail('A submitted extension must have an acknowledging contributor.');
            } catch (LogicException $failure) {
                self::assertSame('sample-tasks::tasks.unhandled_extensions', $failure->getMessage());
            }
            self::assertSame(1, $service->count());
            self::assertSame([(string) $id], $db->table('fixture_audit')->pluck('subject_id')->all());
        });
    }

    private function service(Application $app, string ...$grants): array
    {
        $actor = TaskHost::account('Operator');
        $app['auth']->guard()->setUser($actor);
        foreach ($grants as $grant) {
            $app->make(Gate::class)->define($grant, static fn (): bool => true);
        }
        $recorder = new class implements AuditRecorder
        {
            public array $entries = [];

            public function record(AuditEntry $entry): void
            {
                $this->entries[] = $entry;
            }
        };
        $app->instance(AuditRecorder::class, $recorder);

        return [$app->make(TaskService::class), $actor, $recorder];
    }
}
