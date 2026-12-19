<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Schema\Blueprint;
use PHPUnit\Framework\TestCase;
use VnrLabs\Beehive\SampleTasks\Task;
use VnrLabs\Beehive\SampleTasks\TaskPermissions;
use VnrLabs\Beehive\SampleTasks\TaskService;
use VnrLabs\Beehive\SampleTasks\TaskStatus;

require_once __DIR__.'/TaskHost.php';
require_once __DIR__.'/Fixtures/ConcurrentTaskHost.php';

final class TaskConcurrencyTest extends TestCase
{
    public function test_two_postgresql_transactions_record_only_one_actual_completion(): void
    {
        if (! getenv('TASK_TEST_PG_HOST')) {
            self::markTestSkipped('Set TASK_TEST_PG_HOST for verification against PostgreSQL row locks.');
        }

        $schema = 'sample_tasks_'.bin2hex(random_bytes(6));
        $app = ConcurrentTaskHost::boot($schema);
        $db = $app['db']->connection();
        $db->statement('CREATE SCHEMA '.$schema);
        $worker = null;
        $pipes = [];
        try {
            (require \Composer\InstalledVersions::getInstallPath('vnrlabs/user-management').'/database/migrations/2026_12_12_000000_create_local_users.php')->up();
            (require __DIR__.'/../database/migrations/2026_12_13_000001_create_sample_tasks.php')->up();
            foreach (['fixture_audits', 'fixture_events'] as $table) {
                $db->getSchemaBuilder()->create($table, static fn (Blueprint $schema) => $schema->string('action'));
            }
            $owner = TaskHost::account('Concurrent operator');
            $task = new Task;
            $task->forceFill(['title' => 'Complete exactly once', 'owner_id' => $owner->getKey()])->save();
            ConcurrentTaskHost::authorize($app, $owner->getKey());

            $db->beginTransaction();
            $app->make(TaskService::class)->updateStatus($task->getKey(), TaskStatus::Completed);
            self::assertSame(0, $db->table('fixture_events')->count());
            $worker = proc_open(
                [PHP_BINARY, __DIR__.'/Fixtures/concurrent-completion.php', $schema, (string) $owner->getKey(), (string) $task->getKey()],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
            );
            self::assertIsResource($worker);
            $observer = $app['db']->connection('observer');
            $blocked = false;
            $deadline = microtime(true) + 5;
            do {
                $blocked = $observer->table('pg_stat_activity')->where('application_name', 'worker-'.$schema)
                    ->where('wait_event_type', 'Lock')->exists();
                if (! $blocked) {
                    usleep(50000);
                }
            } while (! $blocked && microtime(true) < $deadline);
            self::assertTrue($blocked, 'The competing transaction must wait on a real PostgreSQL lock.');
            $db->commit();

            stream_set_timeout($pipes[1], 13);
            self::assertSame("completed\n", stream_get_contents($pipes[1]));
            self::assertSame('', stream_get_contents($pipes[2]));
            self::assertSame(['task.completed'], $db->table('fixture_audits')->pluck('action')->all());
            self::assertSame(['task.completed'], $db->table('fixture_events')->pluck('action')->all());
            self::assertSame(TaskStatus::Completed, $task->refresh()->status);
            $app->make(Gate::class)->define(TaskPermissions::READ, static fn (): bool => true);
            $read = $app->make(TaskService::class)->list();
            self::assertSame(1, $read->total());
            self::assertSame('Concurrent operator', $read->items()[0]->ownerName);
        } finally {
            if ($db->transactionLevel() > 0) {
                $db->rollBack();
            }
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            if (is_resource($worker)) {
                proc_terminate($worker);
                proc_close($worker);
            }
            $db->statement('DROP SCHEMA '.$schema.' CASCADE');
            restore_exception_handler();
            restore_error_handler();
        }
    }
}
