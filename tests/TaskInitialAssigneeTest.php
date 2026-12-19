<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\TestCase;
use VnrLabs\Beehive\PlatformContracts\AuditEntry;
use VnrLabs\Beehive\PlatformContracts\AuditRecorder;
use VnrLabs\Beehive\PlatformHookContracts\HookArguments;
use VnrLabs\Beehive\PlatformHookContracts\HookContext;
use VnrLabs\Beehive\PlatformHookContracts\HookDispatcher;
use VnrLabs\Beehive\SampleTasks\CreateTaskData;
use VnrLabs\Beehive\SampleTasks\Events\TaskAssignmentChanged;
use VnrLabs\Beehive\SampleTasks\Events\TaskCreated;
use VnrLabs\Beehive\SampleTasks\Task;
use VnrLabs\Beehive\SampleTasks\TaskPermissions;
use VnrLabs\Beehive\SampleTasks\TaskService;
use VnrLabs\Beehive\SampleTasks\TaskStatus;
use VnrLabs\Beehive\UserManagement\UserPermissions;
use VnrLabs\Beehive\UserManagement\UserPolicy;

require_once __DIR__.'/TaskHost.php';

final class TaskInitialAssigneeTest extends TestCase
{
    public function test_initial_assignment_reuses_grants_and_commits_only_a_creation_audit_and_event(): void
    {
        TaskHost::run(function (Application $app): void {
            $actor = TaskHost::account('Creator');
            $other = TaskHost::account('Eligible');
            $inactive = TaskHost::account('Inactive');
            $inactive->forceFill(['is_active' => false])->save();
            $deleted = TaskHost::account('Deleted');
            $deleted->delete();
            $app['auth']->guard()->setUser($actor);
            $gate = $app->make(Gate::class);
            $gate->define(TaskPermissions::CREATE, static fn (): bool => true);
            $db = $app['db']->connection();
            $db->getSchemaBuilder()->create('initial_assign_audit', static fn (Blueprint $table) => $table->text('data'));
            $db->getSchemaBuilder()->create('initial_assign_extension', static fn (Blueprint $table) => $table->foreignId('task_id'));
            $app->instance(AuditRecorder::class, new class($db) implements AuditRecorder
            {
                public function __construct(private readonly Connection $db) {}

                public function record(AuditEntry $entry): void
                {
                    $this->db->table('initial_assign_audit')->insert(['data' => json_encode($entry, JSON_THROW_ON_ERROR)]);
                }
            });
            $events = [];
            $app['events']->listen(TaskCreated::class, static function (TaskCreated $event) use (&$events): void {
                $events[] = $event;
            });
            $assignments = 0;
            $app['events']->listen(TaskAssignmentChanged::class, static function () use (&$assignments): void {
                $assignments++;
            });
            $service = $app->make(TaskService::class);
            $self = Task::query()->findOrFail($service->create(new CreateTaskData('Default'))->id);
            self::assertSame($actor->getKey(), $self->assignee_id);

            $create = static fn (int|string $id) => $service->create(new CreateTaskData('Assigned', assigneeId: $id));
            $this->reject(AuthorizationException::class, fn () => $create($other->getKey()));
            $gate->define(TaskPermissions::ASSIGN, static fn (): bool => true);
            $this->reject(AuthorizationException::class, fn () => $create($other->getKey()));
            $gate->define(UserPermissions::USER_READ, static fn (): bool => true);
            $gate->define(UserPolicy::ACCOUNT, static fn (): bool => false);
            $this->reject(AuthorizationException::class, fn () => $create($other->getKey()));
            $gate->define(UserPolicy::ACCOUNT, static fn (): bool => true);
            $this->reject(DomainException::class, fn () => $create($inactive->getKey()));
            $this->reject(ModelNotFoundException::class, fn () => $create($deleted->getKey()));
            $this->reject(ModelNotFoundException::class, fn () => $create(999));
            $this->reject(InvalidArgumentException::class, fn () => $create('002'));
            self::assertSame(1, Task::query()->count());
            self::assertCount(1, $events);

            $extension = new class($db, $other->getKey()) implements HookDispatcher
            {
                public bool $acknowledge = false;

                public function __construct(private readonly Connection $db, private readonly int $assignee) {}

                public function doAction(string $name, ?HookArguments $arguments = null, ?HookContext $context = null): void {}

                public function applyFilters(string $name, mixed $value, ?HookArguments $arguments = null, ?HookContext $context = null): mixed
                {
                    $id = (int) $arguments->get('taskId');
                    TestCase::assertSame($this->assignee, Task::query()->findOrFail($id)->assignee_id);
                    $this->db->table('initial_assign_extension')->insert(['task_id' => $id]);

                    return $this->acknowledge ? ['fixture.estimate'] : [];
                }
            };
            $app->instance(HookDispatcher::class, $extension);
            $input = new CreateTaskData('Combined', extensions: ['fixture.estimate' => ['points' => 3]], assigneeId: $other->getKey());
            $this->reject(LogicException::class, fn () => $service->create($input));
            self::assertSame(0, $db->table('initial_assign_extension')->count());
            self::assertSame(1, Task::query()->count());
            self::assertSame(1, $db->table('initial_assign_audit')->count());
            self::assertCount(1, $events);

            $extension->acknowledge = true;
            $db->beginTransaction();
            $result = $service->create($input);
            self::assertSame(['id' => $result->id], get_object_vars($result));
            $task = Task::query()->findOrFail($result->id);
            self::assertSame($actor->getKey(), $task->owner_id);
            self::assertSame($other->getKey(), $task->assignee_id);
            self::assertSame(TaskStatus::Open, $task->status);
            self::assertCount(1, $events);
            $db->commit();
            self::assertSame(0, $assignments);
            self::assertSame($other->getKey(), $events[1]->assigneeId);
            self::assertSame($actor->getKey(), $events[1]->ownerId);
            self::assertSame($result->id, $db->table('initial_assign_extension')->value('task_id'));
            $audits = $db->table('initial_assign_audit')->pluck('data')->map(fn (string $audit) => json_decode($audit, true, flags: JSON_THROW_ON_ERROR));
            self::assertSame(['task.created', 'task.created'], $audits->pluck('action')->all());
            $changes = collect($audits[1]['changes'])->keyBy('field');
            self::assertSame($other->getKey(), $changes['assignee_id']['after']['value']);
        });
    }

    private function reject(string $type, Closure $action): void
    {
        try {
            $action();
        } catch (Exception $failure) {
            self::assertInstanceOf($type, $failure);

            return;
        }

        self::fail('Expected task creation to be rejected.');
    }
}
