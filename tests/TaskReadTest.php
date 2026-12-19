<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\TestCase;
use VnrLabs\Beehive\PlatformHookContracts\HookArguments;
use VnrLabs\Beehive\PlatformHookContracts\HookContext;
use VnrLabs\Beehive\PlatformHookContracts\HookDispatcher;
use VnrLabs\Beehive\SampleTasks\Task;
use VnrLabs\Beehive\SampleTasks\TaskAccess;
use VnrLabs\Beehive\SampleTasks\TaskPermissions;
use VnrLabs\Beehive\SampleTasks\TaskRead;

require_once __DIR__.'/TaskHost.php';

final class TaskReadTest extends TestCase
{
    public function test_read_enrichment_remains_batched_and_cannot_replace_core_task_data(): void
    {
        TaskHost::run(function (Application $app): void {
            $owner = TaskHost::account('Owner');
            $outsider = TaskHost::account('Other');
            $app['auth']->guard()->setUser($owner);
            $app->make(Gate::class)->define(TaskPermissions::READ, static fn (): bool => true);
            $first = new Task;
            $first->forceFill(['title' => 'First', 'owner_id' => $owner->getKey(), 'description' => 'PRIVATE_DESCRIPTION'])->save();
            $second = new Task;
            $second->forceFill(['title' => 'Second', 'owner_id' => $owner->getKey()])->save();
            $hidden = new Task;
            $hidden->forceFill(['title' => 'Hidden', 'owner_id' => $outsider->getKey()])->save();

            $access = $app->make(TaskAccess::class);
            $read = $app->make(TaskRead::class);
            $authorized = $access->query(TaskPermissions::READ)->orderBy('id')->get()->all();
            self::assertSame([], $read->project($authorized)[0]->extensions);
            $hook = new class implements HookDispatcher
            {
                public array $calls = [];

                public mixed $result = [];

                public function doAction(string $name, ?HookArguments $arguments = null, ?HookContext $context = null): void {}

                public function applyFilters(string $name, mixed $value, ?HookArguments $arguments = null, ?HookContext $context = null): mixed
                {
                    $this->calls[] = [$name, $arguments->all()];
                    if ($this->result instanceof Throwable) {
                        throw $this->result;
                    }

                    return $this->result;
                }
            };
            $app->instance(HookDispatcher::class, $hook);
            $hook->result = [$second->getKey() => ['example.labels' => ['title' => 'A display label']]];
            $rows = $read->project($authorized);
            self::assertSame([[TaskRead::ENRICH, ['taskIds' => [(string) $first->getKey(), (string) $second->getKey()]]]], $hook->calls);
            self::assertSame(['First', 'Second'], array_column($rows, 'title'));
            self::assertSame($hook->result[$second->getKey()], $rows[1]->extensions);
            self::assertSame('PRIVATE_DESCRIPTION', $rows[0]->description);

            foreach ([[$hidden->getKey() => []], [$first->getKey() => ['invalid' => []]], new RuntimeException('private error')] as $invalid) {
                $hook->result = $invalid;
                self::assertSame([[], []], array_column($read->project($authorized), 'extensions'));
            }
            $hook->calls = [];
            $hook->result = [];
            $read->project([$access->target(TaskPermissions::READ, $second->getKey())]);
            $read->project(array_fill(0, 100, $first));
            self::assertCount(2, $hook->calls);
            self::assertSame([(string) $second->getKey()], $hook->calls[0][1]['taskIds']);
            self::assertCount(100, $hook->calls[1][1]['taskIds']);
        });
    }
}
