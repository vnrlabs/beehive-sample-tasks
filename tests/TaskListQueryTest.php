<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as SearchBuilder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\TestCase;
use VnrLabs\Beehive\PlatformHookContracts\HookArguments;
use VnrLabs\Beehive\PlatformHookContracts\HookContext;
use VnrLabs\Beehive\PlatformHookContracts\HookDispatcher;
use VnrLabs\Beehive\SampleTasks\Task;
use VnrLabs\Beehive\SampleTasks\TaskFilters;
use VnrLabs\Beehive\SampleTasks\TaskListQuery;
use VnrLabs\Beehive\SampleTasks\TaskPermissions;
use VnrLabs\Beehive\SampleTasks\TaskService;

require_once __DIR__.'/TaskHost.php';

final class TaskListQueryTest extends TestCase
{
    public function test_one_native_query_hook_contributes_join_filter_search_order_and_projection(): void
    {
        TaskHost::run(function (Application $app): void {
            $actor = TaskHost::account('Owner');
            $other = TaskHost::account('Outsider');
            $app['auth']->guard()->setUser($actor);
            $app->make(Gate::class)->define(TaskPermissions::READ, static fn (): bool => true);
            $db = $app['db']->connection();
            $db->getSchemaBuilder()->create('query_notes', static function (Blueprint $table): void {
                $table->foreignId('task_id')->primary();
                $table->string('label');
                $table->integer('priority');
            });

            $ids = [];
            foreach ([$actor, $actor, $other] as $key => $owner) {
                $task = new Task;
                $task->forceFill(['owner_id' => $owner->getKey(), 'title' => 'Core title'])->save();
                $ids[] = $task->getKey();
                $db->table('query_notes')->insert(['task_id' => $task->getKey(), 'label' => 'needle', 'priority' => $key === 0 ? 3 : 5]);
            }

            $calls = [];
            $app->instance(HookDispatcher::class, new TaskListQueryFixture(function (string $name, mixed $value, HookArguments $args) use (&$calls): mixed {
                if ($name !== TaskListQuery::HOOK) {
                    return $value;
                }
                $calls[] = $args->all();
                self::assertInstanceOf(TaskListQuery::class, $value);
                self::assertInstanceOf(Builder::class, $value->query);
                self::assertInstanceOf(SearchBuilder::class, $value->search);
                $value->query->leftJoin('query_notes', 'query_notes.task_id', '=', 'sample_tasks.id')
                    ->addSelect('query_notes.priority as task_extension_note_priority')
                    ->where('query_notes.priority', '>=', $args->get('extensions')['fixture.notes']['minimum'])
                    ->orderBy('query_notes.priority', $args->get('direction'));
                $value->search->orWhere('query_notes.label', '=', $args->get('search'));
                $value->project('fixture.notes', ['rank' => 'task_extension_note_priority']);
                $value->acknowledgeFilters('fixture.notes');
                $value->acknowledgeSort('fixture.notes.rank');

                return $value;
            }));

            $service = $app->make(TaskService::class);
            $filters = new TaskFilters(search: 'needle', sort: 'fixture.notes.rank', perPage: 1, extensions: ['fixture.notes' => ['minimum' => 3]]);
            $db->enableQueryLog();
            $page = $service->list($filters);
            self::assertCount(1, $calls);
            self::assertSame(['search' => 'needle', 'extensions' => ['fixture.notes' => ['minimum' => 3]], 'sort' => 'fixture.notes.rank', 'direction' => 'desc'], $calls[0]);
            self::assertCount(2, $db->getQueryLog());
            self::assertSame(2, $page->total());
            self::assertSame($ids[1], $page->items()[0]->id);
            self::assertSame('Core title', $page->items()[0]->title);
            self::assertSame(['fixture.notes' => ['rank' => 5]], $page->items()[0]->extensions);
            self::assertSame(2, $service->count($filters));
            self::assertCount(2, $calls);
            self::assertSame([], $service->get($ids[0])->extensions);
            self::assertCount(2, $calls);
        });
    }

    public function test_unhandled_and_invalid_query_contributions_fail_safely(): void
    {
        TaskHost::run(function (Application $app): void {
            $actor = TaskHost::account('Owner');
            $app['auth']->guard()->setUser($actor);
            $app->make(Gate::class)->define(TaskPermissions::READ, static fn (): bool => true);
            $service = $app->make(TaskService::class);
            self::assertSame(0, $service->count());
            $this->reject('unhandled_query_extension', fn () => $service->list(new TaskFilters(sort: 'fixture.notes.rank')));
            $this->reject('unhandled_query_extension', fn () => $service->count(new TaskFilters(extensions: ['fixture.notes' => ['minimum' => 3]])));
            $this->reject('invalid_extensions', fn () => new TaskFilters(extensions: ['unknown' => []]));

            $app->instance(HookDispatcher::class, new TaskListQueryFixture(static fn () => null));
            $this->reject('invalid_query_extension', fn () => $service->count());
            $app->instance(HookDispatcher::class, new TaskListQueryFixture(static fn () => throw new RuntimeException('private SQL values')));
            $this->reject('invalid_query_extension', fn () => $service->list());

            $app->instance(HookDispatcher::class, new TaskListQueryFixture(static function (string $name, TaskListQuery $query): TaskListQuery {
                $query->acknowledgeFilters('fixture.notes');
                $query->acknowledgeFilters('fixture.notes');

                return $query;
            }));
            $this->reject('unhandled_query_extension', fn () => $service->count(new TaskFilters(extensions: ['fixture.notes' => []])));

            $app->instance(HookDispatcher::class, new TaskListQueryFixture(static function (string $name, TaskListQuery $query): TaskListQuery {
                $query->query->whereRaw('sample_tasks.nonexistent_fixture_field = ?', ['private SQL value']);

                return $query;
            }));
            try {
                $service->count();
                self::fail('Broken SQL must fail safely.');
            } catch (RuntimeException $failure) {
                self::assertSame('sample-tasks::tasks.list_query_failed', $failure->getMessage());
                self::assertNull($failure->getPrevious());
            }
        });
    }

    private function reject(string $key, Closure $call): void
    {
        try {
            $call();
        } catch (InvalidArgumentException $failure) {
            self::assertSame('sample-tasks::tasks.'.$key, $failure->getMessage());

            return;
        }

        self::fail('Expected the query to fail.');
    }
}

final readonly class TaskListQueryFixture implements HookDispatcher
{
    public function __construct(private Closure $filter) {}

    public function doAction(string $name, ?HookArguments $arguments = null, ?HookContext $context = null): void {}

    public function applyFilters(string $name, mixed $value, ?HookArguments $arguments = null, ?HookContext $context = null): mixed
    {
        return ($this->filter)($name, $value, $arguments);
    }
}
