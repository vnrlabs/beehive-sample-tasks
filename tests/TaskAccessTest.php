<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\TestCase;
use VnrLabs\Beehive\SampleTasks\Task;
use VnrLabs\Beehive\SampleTasks\TaskAccess;
use VnrLabs\Beehive\SampleTasks\TaskPermissionContributor;
use VnrLabs\Beehive\SampleTasks\TaskPermissions;
use VnrLabs\Beehive\SampleTasks\TaskPolicy;
use VnrLabs\Beehive\SampleTasks\TaskQueryScope;
use VnrLabs\Beehive\UserManagement\LocalUser;

final class TaskAccessTest extends TestCase
{
    public function test_permission_contribution_and_independent_native_task_boundaries(): void
    {
        $app = Application::configure(getcwd())->create();
        try {
            $app->make(Kernel::class)->bootstrap();
            config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
            (require \Composer\InstalledVersions::getInstallPath('vnrlabs/user-management').'/database/migrations/2026_12_12_000000_create_local_users.php')->up();
            (require __DIR__.'/../database/migrations/2026_12_13_000001_create_sample_tasks.php')->up();
            $permissions = $app->make(TaskPermissionContributor::class)->permissions();
            $definitions = iterator_to_array($permissions);
            self::assertCount(8, $definitions);
            self::assertSame(TaskPermissions::AUDIT_READ, $definitions[7]->abilityKey);
            self::assertTrue($definitions[7]->isAuditRead);
            foreach ($definitions as $definition) {
                self::assertSame('vnrlabs/sample-tasks', $definition->packageName);
                self::assertNotSame($definition->translationKey, __($definition->translationKey));
            }

            $owner = new LocalUser;
            $owner->forceFill(['name' => 'Owner'])->save();
            $assignee = new LocalUser;
            $assignee->forceFill(['name' => 'Assignee'])->save();
            $unrelated = new LocalUser;
            $unrelated->forceFill(['name' => 'Unrelated'])->save();
            $task = new Task;
            $task->forceFill(['owner_id' => $owner->getKey(), 'assignee_id' => $assignee->getKey(), 'title' => 'Visible'])->save();
            $hidden = new Task;
            $hidden->forceFill(['owner_id' => $owner->getKey(), 'title' => 'Outside scope'])->save();
            $deleted = new Task;
            $deleted->forceFill(['owner_id' => $owner->getKey(), 'title' => 'Deleted'])->save();
            $deleted->delete();

            $gate = $app->make(Gate::class);
            $grants = [TaskPermissions::READ, TaskPermissions::UPDATE];
            foreach ([TaskPermissions::READ, TaskPermissions::UPDATE, TaskPermissions::MANAGE_ALL] as $permission) {
                $gate->define($permission, static function (LocalUser $actor) use (&$grants, $permission): bool {
                    return in_array($permission, $grants, true);
                });
            }
            $app->instance(TaskQueryScope::class, new class($gate) extends TaskQueryScope
            {
                protected function constrain(Builder $query, Model $actor, string $operation): void
                {
                    $query->where('title', '!=', 'Outside scope');
                }
            });
            $access = $app->make(TaskAccess::class);
            foreach ([$owner, $assignee] as $user) {
                $app['auth']->guard()->setUser($user);
                self::assertSame($task->getKey(), $access->target(TaskPermissions::UPDATE, $task->getKey())->getKey());
                self::assertSame([$task->getKey()], $access->query(TaskPermissions::READ)->paginate(1)->pluck('id')->all());
            }

            $app['auth']->guard()->setUser($unrelated);
            self::assertSame(0, $access->query(TaskPermissions::READ)->count());
            $grants[] = TaskPermissions::MANAGE_ALL;
            self::assertSame(1, $access->query(TaskPermissions::READ)->count());
            self::assertSame($task->getKey(), $access->target(TaskPermissions::READ, $task->getKey())->getKey());
            $gate->define(TaskPolicy::ACCESS, static fn (): bool => false);
            $this->assertDenied(fn () => $access->target(TaskPermissions::READ, $task->getKey()));
            $gate->define(TaskPolicy::ACCESS, static fn (): bool => true);
            $grants = [TaskPermissions::MANAGE_ALL];
            $this->assertDenied(fn () => $access->target(TaskPermissions::UPDATE, $task->getKey()));

            $app['auth']->guard()->setUser(new GenericUser(['id' => $owner->getKey()]));
            $this->assertDenied($access->actor(...));
        } finally {
            restore_exception_handler();
            restore_error_handler();
        }
    }

    private function assertDenied(Closure $operation): void
    {
        try {
            $operation();
            self::fail('Task access should have been denied.');
        } catch (AuthorizationException) {
            self::assertTrue(true);
        }
    }
}
