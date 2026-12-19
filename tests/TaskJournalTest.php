<?php

declare(strict_types=1);

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\TestCase;
use VnrLabs\Beehive\PlatformContracts\AuditEntry;
use VnrLabs\Beehive\PlatformContracts\AuditRecorder;
use VnrLabs\Beehive\PlatformHookContracts\HookArguments;
use VnrLabs\Beehive\PlatformHookContracts\HookContext;
use VnrLabs\Beehive\PlatformHookContracts\HookDispatcher;
use VnrLabs\Beehive\SampleTasks\Events\TaskCreated;
use VnrLabs\Beehive\SampleTasks\Events\TaskUpdated;
use VnrLabs\Beehive\SampleTasks\Task;
use VnrLabs\Beehive\SampleTasks\TaskChange;
use VnrLabs\Beehive\SampleTasks\TaskJournal;
use VnrLabs\Beehive\SampleTasks\TaskNotificationFailure;

require_once __DIR__.'/TaskHost.php';

final class TaskJournalTest extends TestCase
{
    public function test_journal_records_one_redacted_entry_and_notifies_after_outer_commit(): void
    {
        TaskHost::run(function (Application $app): void {
            $db = $this->configureRecorder($app);
            $actor = TaskHost::account('Owner');
            $app['auth']->guard()->setUser($actor);
            $timeline = new ArrayObject;
            $hooks = new TaskJournalHookFixture($timeline);
            $app->instance(HookDispatcher::class, $hooks);
            $app['events']->listen(TaskCreated::class, static function (TaskCreated $event) use ($timeline): void {
                $timeline[] = [$event->action, $event->context->operationId];
            });
            $app['events']->listen(TaskUpdated::class, static function () use ($timeline): void {
                $timeline[] = ['update event'];
                throw new RuntimeException('PRIVATE_REPORT_SENTINEL');
            });
            $journal = $app->make(TaskJournal::class);
            $task = new Task;
            $context = $journal->context();
            $db->beginTransaction();
            $db->transaction(fn () => $journal->change($task, TaskChange::Created, [
                'title' => 'Review change', 'owner_id' => $actor->getKey(), 'assignee_id' => $actor->getKey(),
                'description' => 'PRIVATE_SENTINEL',
            ], $context));
            self::assertSame(['sample-tasks.change.before'], array_column($timeline->getArrayCopy(), 0));
            $entry = $db->table('fixture_audit')->first();
            self::assertSame('vnrlabs/sample-tasks', $entry->publisher);
            self::assertSame('task', $entry->subject);
            self::assertSame((string) $task->getKey(), $entry->subject_id);
            self::assertStringContainsString('[MASKED]', $entry->changes);
            self::assertStringNotContainsString('PRIVATE_SENTINEL', $entry->changes);
            $db->commit();
            self::assertSame(['sample-tasks.change.before', 'task.created', 'sample-tasks.change.after'], array_column($timeline->getArrayCopy(), 0));
            self::assertSame($context->operationId, $timeline[1][1]);
            self::assertStringNotContainsString('PRIVATE_SENTINEL', json_encode($timeline, JSON_THROW_ON_ERROR));

            $hooks->failAfter = true;
            $reports = 0;
            $app->make(ExceptionHandler::class)->reportable(static function (TaskNotificationFailure $failure) use (&$reports): never {
                $reports++;
                throw new RuntimeException('fixture reporting failed');
            });
            $db->transaction(fn () => $journal->change($task, TaskChange::Updated, ['description' => 'next private value'], $journal->context()));
            self::assertSame(['sample-tasks.change.before', 'update event', 'sample-tasks.change.after'], array_slice(array_column($timeline->getArrayCopy(), 0), -3));
            $updated = $db->table('fixture_audit')->orderByDesc('id')->first();
            self::assertTrue(json_decode($updated->changes, true, flags: JSON_THROW_ON_ERROR)[0]['masked']);
            self::assertSame('next private value', $task->refresh()->description);
            self::assertSame(2, $reports);

            $db->transaction(fn () => $journal->change($task, TaskChange::Updated, ['description' => 'next private value'], $journal->context()));
            self::assertSame(2, $db->table('fixture_audit')->count());
            self::assertCount(6, $timeline);
        });
    }

    public function test_veto_missing_recorder_and_outer_rollback_stop_mutation_notifications(): void
    {
        TaskHost::run(function (Application $app): void {
            $db = $this->configureRecorder($app);
            $actor = TaskHost::account('Owner');
            $app['auth']->guard()->setUser($actor);
            $journal = $app->make(TaskJournal::class);
            $context = $journal->context();
            $attributes = ['owner_id' => $actor->getKey(), 'title' => 'Private draft'];
            $recorder = $app->make(AuditRecorder::class);
            unset($app[AuditRecorder::class]);
            try {
                $db->transaction(fn () => $journal->change(new Task, TaskChange::Created, $attributes, $context));
                self::fail('Creating an unaudited task should fail.');
            } catch (LogicException $failure) {
                self::assertSame('sample-tasks::tasks.audit_required', $failure->getMessage());
            }
            self::assertSame(0, Task::query()->count());
            $app->instance(AuditRecorder::class, new class implements AuditRecorder
            {
                public function record(AuditEntry $entry): void
                {
                    throw new RuntimeException('fixture recorder failed');
                }
            });
            try {
                $db->transaction(fn () => $journal->change(new Task, TaskChange::Created, $attributes, $context));
                self::fail('The failed recorder should roll back the task.');
            } catch (RuntimeException $failure) {
                self::assertSame('fixture recorder failed', $failure->getMessage());
            }
            self::assertSame(0, Task::query()->count());
            $app->instance(AuditRecorder::class, $recorder);

            $timeline = new ArrayObject;
            $hooks = new TaskJournalHookFixture($timeline);
            $hooks->veto = true;
            $app->instance(HookDispatcher::class, $hooks);
            try {
                $db->transaction(fn () => $journal->change(new Task, TaskChange::Created, $attributes, $context));
                self::fail('The subscriber veto should prevent the write.');
            } catch (RuntimeException $failure) {
                self::assertSame('fixture veto', $failure->getMessage());
            }
            self::assertSame(0, Task::query()->count());

            unset($app[HookDispatcher::class]);
            $app['events']->listen(TaskCreated::class, static fn () => $timeline->append(['committed']));
            $db->beginTransaction();
            $db->transaction(fn () => $journal->change(new Task, TaskChange::Created, $attributes, $context));
            self::assertSame(1, $db->table('fixture_audit')->count());
            $db->rollBack();
            self::assertSame(0, Task::query()->count());
            self::assertSame(0, $db->table('fixture_audit')->count());
            self::assertSame(['sample-tasks.change.before'], array_column($timeline->getArrayCopy(), 0));

            $db->transaction(fn () => $journal->change(new Task, TaskChange::Created, $attributes, $context));
            self::assertSame(1, $db->table('fixture_audit')->count());
            self::assertSame(['sample-tasks.change.before', 'committed'], array_column($timeline->getArrayCopy(), 0));
        });
    }

    private function configureRecorder(Application $app): Connection
    {
        $db = $app['db']->connection();
        $db->getSchemaBuilder()->create('fixture_audit', static function (Blueprint $table): void {
            $table->id();
            $table->string('publisher');
            $table->string('subject');
            $table->string('subject_id');
            $table->text('changes');
        });
        $app->instance(AuditRecorder::class, new class($db) implements AuditRecorder
        {
            public function __construct(private readonly Connection $db) {}

            public function record(AuditEntry $entry): void
            {
                $this->db->table('fixture_audit')->insert([
                    'publisher' => $entry->packageName, 'subject' => $entry->subjectType,
                    'subject_id' => $entry->subjectId, 'changes' => json_encode($entry->changes, JSON_THROW_ON_ERROR),
                ]);
            }
        });

        return $db;
    }
}

final class TaskJournalHookFixture implements HookDispatcher
{
    public bool $veto = false;

    public bool $failAfter = false;

    public function __construct(private readonly ArrayObject $timeline) {}

    public function doAction(string $name, ?HookArguments $arguments = null, ?HookContext $context = null): void
    {
        $this->timeline[] = [$name, $arguments?->all()];
        if ($this->veto && $name === 'sample-tasks.change.before') {
            throw new RuntimeException('fixture veto');
        }
        if ($this->failAfter && $name === 'sample-tasks.change.after') {
            throw new RuntimeException('PRIVATE_REPORT_SENTINEL');
        }
    }

    public function applyFilters(string $name, mixed $value, ?HookArguments $arguments = null, ?HookContext $context = null): mixed
    {
        return $value;
    }
}
