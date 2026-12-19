<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\TestCase;
use VnrLabs\Beehive\SampleTasks\Task;
use VnrLabs\Beehive\SampleTasks\TaskPriority;
use VnrLabs\Beehive\SampleTasks\TaskStatus;
use VnrLabs\Beehive\UserManagement\LocalUser;

final class TaskStorageTest extends TestCase
{
    public function test_task_schema_round_trips_dates_and_preserves_soft_deleted_account_links(): void
    {
        $this->withDatabase(function (): void {
            $accounts = require \Composer\InstalledVersions::getInstallPath('vnrlabs/user-management').'/database/migrations/2026_12_12_000000_create_local_users.php';
            $accounts->up();
            $migration = require __DIR__.'/../database/migrations/2026_12_13_000001_create_sample_tasks.php';
            $migration->up();

            $owner = new LocalUser;
            $owner->forceFill(['name' => 'Owner'])->save();
            $task = new Task;
            $task->forceFill([
                'title' => 'Review proposal', 'owner_id' => $owner->getKey(), 'due_date' => '2026-12-15',
                'completed_at' => new DateTimeImmutable('2026-12-13 09:00:00+05:30'),
            ])->save();
            $task->refresh();

            self::assertSame(TaskStatus::Open, $task->status);
            self::assertSame(TaskPriority::Normal, $task->priority);
            self::assertNull($task->description);
            self::assertSame('2026-12-15', $task->due_date->format('Y-m-d'));
            self::assertSame('2026-12-13T03:30:00+00:00', $task->completed_at->format(DATE_ATOM));
            self::assertSame('2026-12-13 03:30:00', DB::table('sample_tasks')->value('completed_at'));
            self::assertNull($task->assignee);
            $task->assignee()->associate($owner);
            $task->save();
            $owner->delete();

            self::assertTrue($task->refresh()->owner->trashed());
            self::assertSame($owner->getKey(), $task->assignee->getKey());
            $task->delete();
            self::assertSame(0, Task::query()->count());
            self::assertSame('Review proposal', Task::withTrashed()->firstOrFail()->title);
            $migration->down();
            self::assertFalse(Schema::hasTable('sample_tasks'));
            self::assertTrue(Schema::hasTable('users'));
        });
    }

    public function test_host_schema_preserves_string_account_ids_and_default_migration_rejects_it(): void
    {
        $this->withDatabase(function (): void {
            config(['user-management.model' => TaskStringAccount::class]);
            Schema::create('users', static function (Blueprint $table): void {
                $table->string('id')->primary();
                $table->string('name');
                $table->boolean('is_active');
                $table->boolean('must_change_password');
                $table->timestamps();
                $table->softDeletes();
            });
            Schema::create('sample_tasks', static function (Blueprint $table): void {
                $table->id();
                $table->string('title');
                $table->string('owner_id');
                $table->string('assignee_id')->nullable();
                $table->string('status');
                $table->string('priority');
                $table->timestamps();
                $table->softDeletes();
            });

            $owner = new TaskStringAccount;
            $owner->forceFill(['id' => '007', 'name' => 'Owner'])->save();
            $task = new Task;
            $task->forceFill(['title' => 'Review proposal', 'owner_id' => '007'])->save();
            self::assertSame('007', $task->refresh()->owner_id);
            self::assertSame('007', $task->owner->getKey());
            Schema::drop('sample_tasks');

            $this->expectException(LogicException::class);
            $this->expectExceptionMessage('sample-tasks::tasks.incompatible_account_schema');
            (require __DIR__.'/../database/migrations/2026_12_13_000001_create_sample_tasks.php')->up();
        });
    }

    private function withDatabase(Closure $test): void
    {
        $app = Application::configure(getcwd())->create();
        try {
            $app->make(Kernel::class)->bootstrap();
            config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
            $test();
        } finally {
            restore_exception_handler();
            restore_error_handler();
        }
    }
}

final class TaskStringAccount extends LocalUser
{
    protected $keyType = 'string';

    public $incrementing = false;
}
