<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\TestCase;
use VnrLabs\Beehive\PlatformContracts\AuditEntry;
use VnrLabs\Beehive\PlatformContracts\AuditRecorder;
use VnrLabs\Beehive\PlatformHookContracts\HookArguments;
use VnrLabs\Beehive\PlatformHookContracts\HookContext;
use VnrLabs\Beehive\PlatformHookContracts\HookDispatcher;
use VnrLabs\Beehive\SampleTasks\CreateTaskData;
use VnrLabs\Beehive\SampleTasks\Events\TaskCreated;
use VnrLabs\Beehive\SampleTasks\Task;
use VnrLabs\Beehive\SampleTasks\TaskChange;
use VnrLabs\Beehive\SampleTasks\TaskExtensions;
use VnrLabs\Beehive\SampleTasks\TaskWrite;
use VnrLabs\Beehive\SampleTasks\UpdateTaskData;

require_once __DIR__.'/TaskHost.php';

final class TaskExtensionsTest extends TestCase
{
    public function test_combined_extension_writes_share_attribution_and_roll_back_on_any_failure(): void
    {
        TaskHost::run(function (Application $app): void {
            $db = $app['db']->connection();
            $db->getSchemaBuilder()->create('fixture_versions', static function (Blueprint $table): void {
                $table->foreignId('task_id');
                $table->string('namespace');
                $table->integer('value');
                $table->primary(['task_id', 'namespace']);
            });
            $db->getSchemaBuilder()->create('fixture_audits', static function (Blueprint $table): void {
                $table->id();
                $table->string('publisher');
                $table->string('operation');
            });
            $app->instance(AuditRecorder::class, new class($db) implements AuditRecorder
            {
                public function __construct(private readonly Connection $db) {}

                public function record(AuditEntry $entry): void
                {
                    $this->db->table('fixture_audits')->insert(['publisher' => $entry->packageName, 'operation' => $entry->operationId]);
                }
            });

            $actor = TaskHost::account('Owner');
            $app['auth']->guard()->setUser($actor);
            $gate = $app->make(Gate::class);
            $gate->define('fixture.extension.update', static fn (): bool => true);
            $handler = new TaskExtensionFixture($db, $gate);
            $app->instance(HookDispatcher::class, $handler);
            $events = 0;
            $app['events']->listen(TaskCreated::class, static function () use (&$events): void {
                $events++;
            });
            $writer = $app->make(TaskWrite::class);
            $created = new CreateTaskData('Fixture task', extensions: ['example.estimate' => ['size' => 5], 'example.review' => ['size' => 3]]);
            $task = new Task;
            $db->transaction(fn () => $writer->save($task, TaskChange::Created, ['title' => $created->title, 'owner_id' => $actor->getKey()], $created->extensions));
            self::assertSame(1, $events);
            self::assertSame(2, $db->table('fixture_versions')->count());
            self::assertSame(['vnrlabs/sample-tasks', 'example/estimate', 'example/review'], $db->table('fixture_audits')->orderBy('id')->pluck('publisher')->all());
            self::assertCount(1, $db->table('fixture_audits')->distinct()->pluck('operation'));
            $updatedAt = $task->getRawOriginal('updated_at');
            $updated = new UpdateTaskData(extensions: ['example.estimate' => ['size' => 8]]);
            $db->transaction(fn () => $writer->save($task, TaskChange::Updated, [], $updated->extensions));
            self::assertSame(8, $db->table('fixture_versions')->where('namespace', 'example.estimate')->value('value'));
            self::assertSame(3, $db->table('fixture_versions')->where('namespace', 'example.review')->value('value'));
            self::assertSame($updatedAt, $task->refresh()->getRawOriginal('updated_at'));
            self::assertSame(4, $db->table('fixture_audits')->count());
            $db->transaction(fn () => $writer->save($task, TaskChange::Updated, [], $updated->extensions));
            self::assertSame(4, $db->table('fixture_audits')->count());

            foreach (['missing', 'unknown', 'duplicate', 'malformed', 'extra', 'connection', 'denied', 'audit-failed'] as $failure) {
                $handler->mode = $failure;
                $gate->define('fixture.extension.update', static fn (): bool => $failure !== 'denied');
                if ($failure === 'missing') {
                    unset($app[HookDispatcher::class]);
                }
                $extensions = ['example.estimate' => ['size' => 10]];
                if ($failure === 'unknown') {
                    $extensions['example.unknown'] = ['size' => 11];
                }
                try {
                    $db->transaction(fn () => $writer->save($task->fresh(), TaskChange::Updated, ['title' => 'Temporary title'], $extensions));
                    self::fail('Expected invalid extension composition to fail.');
                } catch (LogicException|AuthorizationException|RuntimeException) {
                    self::assertSame('Fixture task', $task->refresh()->title);
                    self::assertSame(8, $db->table('fixture_versions')->where('namespace', 'example.estimate')->value('value'));
                    self::assertSame(4, $db->table('fixture_audits')->count());
                } finally {
                    $app->instance(HookDispatcher::class, $handler);
                }
            }
            self::assertSame(1, $events);
        });
    }

    public function test_envelope_rejects_credentials_and_raw_objects(): void
    {
        foreach ([['example.estimate' => ['password' => 'PRIVATE']], ['example.estimate' => ['raw' => new stdClass]], ['unqualified' => ['size' => 5]]] as $extensions) {
            try {
                new UpdateTaskData(extensions: $extensions);
                self::fail('Invalid extension structure should be rejected.');
            } catch (InvalidArgumentException $failure) {
                self::assertSame('sample-tasks::tasks.invalid_extensions', $failure->getMessage());
            }
        }
    }
}

final class TaskExtensionFixture implements HookDispatcher
{
    public string $mode = '';

    public function __construct(private readonly Connection $db, private readonly Gate $gate) {}

    public function doAction(string $name, ?HookArguments $arguments = null, ?HookContext $context = null): void {}

    public function applyFilters(string $name, mixed $value, ?HookArguments $arguments = null, ?HookContext $context = null): mixed
    {
        if ($name !== TaskExtensions::PERSIST) {
            return $value;
        }
        $this->gate->authorize('fixture.extension.update');
        if ($this->mode === 'connection' || $this->db->getName() !== $arguments->get('connection') || $this->db->transactionLevel() < 1) {
            throw new LogicException('fixture incompatible connection');
        }
        foreach (['example.estimate', 'example.review'] as $namespace) {
            $submitted = $arguments->get('extensions')[$namespace] ?? null;
            if ($submitted === null) {
                continue;
            }
            $size = $submitted['size'] ?? null;
            if (! is_int($size) || $size < 1) {
                throw new InvalidArgumentException('fixture invalid estimate');
            }

            $keys = ['task_id' => $arguments->get('taskId'), 'namespace' => $namespace];
            $existing = $this->db->table('fixture_versions')->where($keys)->value('value');
            if ($existing !== $size) {
                $this->db->table('fixture_versions')->updateOrInsert($keys, ['value' => $size]);
                if ($this->mode === 'audit-failed') {
                    throw new RuntimeException('fixture audit failed');
                }
                $this->db->table('fixture_audits')->insert(['publisher' => str_replace('.', '/', $namespace), 'operation' => $context->operationId]);
            }
            $value[] = $namespace;
        }

        return match ($this->mode) {
            'duplicate' => [...$value, 'example.estimate'],
            'extra' => [...$value, 'example.unsubmitted'],
            'malformed' => ['example.estimate' => true],
            default => $value,
        };
    }
}
