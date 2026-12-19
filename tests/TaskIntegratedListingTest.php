<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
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
use VnrLabs\Beehive\SampleTasks\TaskQueryScope;
use VnrLabs\Beehive\SampleTasks\TaskService;

require_once __DIR__.'/TaskHost.php';

final class TaskIntegratedListingTest extends TestCase
{
    public function test_query_owned_values_and_informational_enrichment_preserve_pages_and_disclosure(): void
    {
        TaskHost::run(function (Application $app): void {
            $owner = TaskHost::account('Owner');
            $other = TaskHost::account('Unrelated');
            $app['auth']->guard()->setUser($owner);
            $gate = $app->make(Gate::class);
            $gate->define(TaskPermissions::READ, static fn (): bool => true);
            $gate->define(IntegratedListingFixture::READ, static fn (): bool => true);
            $app->instance(TaskQueryScope::class, new class($gate) extends TaskQueryScope
            {
                protected function constrain(Builder $query, Model $actor, string $operation): void
                {
                    $query->where('sample_tasks.title', '!=', 'Host excluded');
                }
            });
            $db = $app['db']->connection();
            $db->getSchemaBuilder()->create('fixture_estimates', static function (Blueprint $table): void {
                $table->foreignId('task_id');
                $table->integer('points');
                $table->string('label');
                $table->boolean('visible');
            });
            $db->getSchemaBuilder()->create('fixture_comments', static fn (Blueprint $table) => $table->foreignId('task_id'));

            $ranks = [];
            for ($i = 0; $i < 32; $i++) {
                $task = $this->task($owner, 'Delivery task '.$i);
                $id = $task->getKey();
                $ranks[$id] = 5 + $i % 4;
                $db->table('fixture_estimates')->insert([
                    ['task_id' => $id, 'points' => $ranks[$id], 'label' => 'delivery risk', 'visible' => true],
                    ['task_id' => $id, 'points' => 1, 'label' => 'delivery risk', 'visible' => true],
                    ['task_id' => $id, 'points' => 999, 'label' => 'hidden forecast', 'visible' => false],
                ]);
                $db->table('fixture_comments')->insert([['task_id' => $id], ['task_id' => $id]]);
            }
            $hidden = $this->task($owner, 'Hidden estimate still allows core task');
            $db->table('fixture_estimates')->insert(['task_id' => $hidden->getKey(), 'points' => 1200, 'label' => 'hidden forecast', 'visible' => false]);
            $deleted = $this->task($owner, 'Soft deleted');
            $deleted->delete();
            foreach ([$deleted, $this->task($other, 'Out of scope'), $this->task($owner, 'Host excluded')] as $excluded) {
                $db->table('fixture_estimates')->insert(['task_id' => $excluded->getKey(), 'points' => 2000, 'label' => 'delivery risk', 'visible' => true]);
            }
            $expected = array_keys($ranks);
            usort($expected, static fn (int $a, int $b): int => [$ranks[$b], $b] <=> [$ranks[$a], $a]);

            $fixture = new IntegratedListingFixture($db, $gate);
            $app->instance(HookDispatcher::class, $fixture);
            $service = $app->make(TaskService::class);
            $filters = static fn (int $page = 1) => new TaskFilters(
                search: 'delivery risk', sort: 'fixture.estimates.points', page: $page,
                extensions: ['fixture.estimates' => ['minimum' => 5]],
            );
            $first = $service->list($filters());
            $second = $service->list($filters(2));
            self::assertSame(32, $service->count($filters()));
            self::assertSame(32, $first->total());
            self::assertSame(32, $second->total());
            self::assertSame(array_slice($expected, 0, 25), $first->pluck('id')->all());
            self::assertSame(array_slice($expected, 25), $second->pluck('id')->all());
            self::assertSame($ranks[$expected[0]], $first->items()[0]->extensions['fixture.estimates']['points']);
            self::assertSame(2, $first->items()[0]->extensions['fixture.comments']['count']);
            self::assertSame([array_slice($expected, 0, 25), array_slice($expected, 25)], $fixture->informationalBatches);
            self::assertSame(3, $fixture->queryCalls);

            $fixture->informational = false;
            $alone = $service->list($filters());
            self::assertSame($first->pluck('id')->all(), $alone->pluck('id')->all());
            self::assertSame($first->total(), $alone->total());
            self::assertSame(['fixture.estimates' => ['points' => $ranks[$expected[0]]]], $alone->items()[0]->extensions);
            $sorted = $service->list(new TaskFilters(sort: 'fixture.estimates.points', perPage: 50));
            self::assertSame([...$expected, $hidden->getKey()], $sorted->pluck('id')->all());
            self::assertSame(33, $sorted->total());
            self::assertSame(0, $service->count(new TaskFilters(search: 'hidden forecast')));
            self::assertSame(0, $service->count(new TaskFilters(extensions: ['fixture.estimates' => ['minimum' => 900]])));
            self::assertSame($hidden->getKey(), $service->list(new TaskFilters(search: 'Hidden estimate'))->items()[0]->id);
            self::assertNull($service->list(new TaskFilters(search: 'Hidden estimate'))->items()[0]->extensions['fixture.estimates']['points']);

            $gate->define(IntegratedListingFixture::READ, static fn (): bool => false);
            self::assertSame(0, $service->count(new TaskFilters(search: 'delivery risk')));
            self::assertSame([], $service->list(new TaskFilters(search: 'Hidden estimate'))->items()[0]->extensions);
            foreach ([
                new TaskFilters(sort: 'fixture.estimates.points'),
                new TaskFilters(extensions: ['fixture.estimates' => ['minimum' => 900]]),
            ] as $denied) {
                try {
                    $service->count($denied);
                    self::fail('Extension-specific reads must authorize before applying their inputs.');
                } catch (AuthorizationException) {
                    self::assertTrue(true);
                }
            }

            unset($app[HookDispatcher::class]);
            self::assertSame(33, $service->list()->total());
            self::assertSame(33, $service->count());
            try {
                $service->list($filters());
                self::fail('Stale extension inputs must fail without the contributor.');
            } catch (InvalidArgumentException $failure) {
                self::assertSame('sample-tasks::tasks.unhandled_query_extension', $failure->getMessage());
            }
        });
    }

    private function task(Model $owner, string $title): Task
    {
        $task = new Task;
        $task->forceFill(['owner_id' => $owner->getKey(), 'title' => $title])->saveOrFail();

        return $task;
    }
}

/** Test-only query-integrated and informational contributors with independent authorization. */
final class IntegratedListingFixture implements HookDispatcher
{
    public const string READ = 'fixture.estimates.read';

    public bool $informational = true;

    public int $queryCalls = 0;

    public array $informationalBatches = [];

    public function __construct(private readonly Connection $db, private readonly Gate $gate) {}

    public function doAction(string $name, ?HookArguments $arguments = null, ?HookContext $context = null): void {}

    public function applyFilters(string $name, mixed $value, ?HookArguments $arguments = null, ?HookContext $context = null): mixed
    {
        return match ($name) {
            TaskListQuery::HOOK => $this->query($value, $arguments),
            'sample-tasks.task.enrich' => $this->informational ? $this->comments($arguments) : $value,
            default => $value,
        };
    }

    private function query(TaskListQuery $value, HookArguments $arguments): TaskListQuery
    {
        $this->queryCalls++;
        $namespace = 'fixture.estimates';
        $filters = $arguments->get('extensions')[$namespace] ?? null;
        $sorting = $arguments->get('sort') === $namespace.'.points';
        if (! $this->gate->allows(self::READ)) {
            if ($filters !== null || $sorting) {
                $this->gate->authorize(self::READ);
            }

            return $value;
        }
        if ($value->query->getModel()->getConnection() !== $this->db) {
            throw new LogicException('fixture::errors.incompatible_connection');
        }
        $visible = $this->db->table('fixture_estimates')->select('task_id')
            ->selectRaw('MAX(points) AS points, MAX(label) AS label')
            ->where('visible', true)->groupBy('task_id');
        $value->query->leftJoinSub($visible, 'visible_estimates', 'visible_estimates.task_id', '=', 'sample_tasks.id')
            ->addSelect('visible_estimates.points AS task_extension_estimate_points');
        $value->project($namespace, ['points' => 'task_extension_estimate_points']);

        if ($filters !== null) {
            $minimum = $filters['minimum'] ?? null;
            if (array_keys($filters) !== ['minimum'] || ! is_int($minimum) || $minimum < 0) {
                throw new InvalidArgumentException('fixture::errors.invalid_minimum_estimate');
            }
            $value->query->where('visible_estimates.points', '>=', $minimum);
            $value->acknowledgeFilters($namespace);
        }
        if ($sorting) {
            $value->query->orderByRaw('CASE WHEN visible_estimates.points IS NULL THEN 1 ELSE 0 END')
                ->orderBy('visible_estimates.points', $arguments->get('direction'));
            $value->acknowledgeSort($namespace.'.points');
        }
        if ($value->search !== null) {
            $value->search->orWhere('visible_estimates.label', $arguments->get('search'));
        }

        return $value;
    }

    private function comments(HookArguments $arguments): array
    {
        $ids = array_map(intval(...), $arguments->get('taskIds'));
        $this->informationalBatches[] = $ids;
        $counts = $this->db->table('fixture_comments')->select('task_id')->selectRaw('COUNT(*) AS total')
            ->whereIn('task_id', $ids)->groupBy('task_id')->pluck('total', 'task_id');

        $extensions = [];
        foreach ($counts as $id => $count) {
            $extensions[$id] = ['fixture.comments' => ['count' => (int) $count]];
        }
        if ($counts->isNotEmpty()) {
            $extensions[$ids[0]]['fixture.estimates'] = ['points' => -1];
        }

        return $extensions;
    }
}
