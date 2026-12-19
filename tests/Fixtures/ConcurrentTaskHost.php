<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Application;
use VnrLabs\Beehive\PlatformContracts\AuditEntry;
use VnrLabs\Beehive\PlatformContracts\AuditRecorder;
use VnrLabs\Beehive\SampleTasks\Events\TaskStatusChanged;
use VnrLabs\Beehive\SampleTasks\TaskPermissions;
use VnrLabs\Beehive\UserManagement\LocalUser;

final class ConcurrentTaskHost
{
    public static function boot(string $schema): Application
    {
        $app = Application::configure(getcwd())->withExceptions()->create();
        $app->make(Kernel::class)->bootstrap();
        $connection = [
            'driver' => 'pgsql',
            'host' => getenv('TASK_TEST_PG_HOST'),
            'database' => getenv('TASK_TEST_PG_DATABASE') ?: 'audit_fixture',
            'username' => getenv('TASK_TEST_PG_USER') ?: 'fixture',
            'password' => getenv('TASK_TEST_PG_PASSWORD') ?: 'fixture-only',
            'search_path' => $schema,
        ];
        config(['database.default' => 'pgsql', 'database.connections.pgsql' => $connection,
            'database.connections.observer' => $connection]);

        return $app;
    }

    public static function authorize(Application $app, int $operatorId): void
    {
        $app['auth']->guard()->setUser(LocalUser::query()->findOrFail($operatorId));
        $app->make(Gate::class)->define(TaskPermissions::STATUS_UPDATE, static fn (): bool => true);
        $db = $app['db']->connection();
        $app->instance(AuditRecorder::class, new class($db) implements AuditRecorder
        {
            public function __construct(private readonly Connection $db) {}

            public function record(AuditEntry $entry): void
            {
                $this->db->table('fixture_audits')->insert(['action' => $entry->action]);
            }
        });
        $app['events']->listen(TaskStatusChanged::class, static function (TaskStatusChanged $event) use ($db): void {
            $db->table('fixture_events')->insert(['action' => $event->action]);
        });
    }
}
