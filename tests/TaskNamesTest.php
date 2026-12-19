<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\TestCase;
use VnrLabs\Beehive\SampleTasks\Task;
use VnrLabs\Beehive\SampleTasks\TaskAccountNameScope;
use VnrLabs\Beehive\SampleTasks\TaskFilters;
use VnrLabs\Beehive\SampleTasks\TaskPermissions;
use VnrLabs\Beehive\SampleTasks\TaskPriority;
use VnrLabs\Beehive\SampleTasks\TaskService;
use VnrLabs\Beehive\SampleTasks\TaskStatus;
use VnrLabs\Beehive\UserManagement\LocalUser;
use VnrLabs\Beehive\UserManagement\UserPermissions;

require_once __DIR__.'/TaskHost.php';

final class TaskNamesTest extends TestCase
{
    public function test_contextual_names_use_two_scoped_joins_with_configured_table_and_string_key(): void
    {
        TaskHost::run(function (Application $app): void {
            $db = $app['db']->connection();
            $schema = $db->getSchemaBuilder();
            $schema->drop('sample_tasks');
            $schema->create('staff', static function (Blueprint $table): void {
                $table->string('account_code')->primary();
                $table->string('name');
                $table->string('tenant');
                $table->boolean('publish_name')->default(true);
                $table->string('password')->nullable();
                $table->boolean('is_active')->default(true);
                $table->boolean('must_change_password')->default(false);
                $table->timestamps();
                $table->softDeletes();
            });
            $schema->create('sample_tasks', static function (Blueprint $table): void {
                $table->id();
                $table->string('title');
                $table->text('description')->nullable();
                $table->string('owner_id');
                $table->string('assignee_id')->nullable();
                $table->string('status');
                $table->string('priority');
                $table->timestamps();
                $table->softDeletes();
            });
            config(['user-management.model' => TaskNamesAccount::class]);
            foreach ([
                ['007', 'Visible operator', 'one', true, null],
                ['020', 'Visible colleague', 'one', true, null],
                ['021', 'Hidden name', 'one', false, null],
                ['030', 'Tenant two', 'two', true, null],
                ['040', 'Deleted name', 'one', true, '2026-12-13 02:00:00'],
            ] as [$key, $name, $tenant, $disclose, $deleted]) {
                $account = new TaskNamesAccount;
                $account->forceFill(['account_code' => $key, 'name' => $name, 'tenant' => $tenant, 'publish_name' => $disclose,
                    'deleted_at' => $deleted, 'password' => 'PRIVATE_CREDENTIAL'])->save();
            }

            $viewer = TaskNamesAccount::query()->findOrFail('007');
            $app['auth']->guard()->setUser($viewer);
            $gate = $app->make(Gate::class);
            $gate->define(TaskPermissions::READ, static fn (): bool => true);
            self::assertFalse($gate->allows(UserPermissions::USER_READ));
            $app->instance(TaskAccountNameScope::class, new class extends TaskAccountNameScope
            {
                public function constrain(Builder $accounts, Model&Authenticatable $viewer): void
                {
                    $accounts->where('tenant', $viewer->tenant)->where('publish_name', true);
                }
            });

            $ids = [];
            foreach ([
                ['007', '020'],
                ['007', '021'],
                ['007', '040'],
                ['020', '007'],
                ['007', null],
                ['030', '007'],
                ['missing', '007'],
                ['030', '020'],
            ] as [$owner, $assignee]) {
                $task = new Task;
                $task->forceFill(['title' => 'Task', 'owner_id' => $owner, 'assignee_id' => $assignee])->save();
                $ids[] = $task->getKey();
            }

            $db->enableQueryLog();
            $service = $app->make(TaskService::class);
            $page = $service->list();
            $queries = $db->getQueryLog();
            self::assertCount(2, $queries);
            self::assertSame(2, substr_count(strtolower($queries[1]['query']), 'left join'));
            self::assertStringContainsString('account_code', $queries[1]['query']);
            self::assertStringNotContainsString('password', $queries[1]['query']);
            self::assertSame(7, $page->total());
            $rows = $page->keyBy('id');
            self::assertSame('007', $rows[$ids[0]]->ownerId);
            self::assertSame('Visible operator', $rows[$ids[0]]->ownerName);
            self::assertSame('Visible colleague', $rows[$ids[0]]->assigneeName);
            self::assertNull($rows[$ids[1]]->assigneeName);
            self::assertNull($rows[$ids[2]]->assigneeName);
            self::assertNull($rows[$ids[4]]->assigneeId);
            self::assertNull($rows[$ids[4]]->assigneeName);
            self::assertNull($rows[$ids[5]]->ownerName);
            self::assertSame('missing', $rows[$ids[6]]->ownerId);
            self::assertNull($rows[$ids[6]]->ownerName);
            self::assertArrayNotHasKey($ids[7], $rows);
            self::assertSame('Visible colleague', $service->get($ids[3])->ownerName);
            self::assertSame(7, $service->count());
            self::assertSame(4, $service->count(new TaskFilters(search: '007', ownerId: '007')));
            self::assertSame(0, $service->count(new TaskFilters(search: '0007')));
            self::assertStringNotContainsString('PRIVATE_CREDENTIAL', json_encode($page, JSON_THROW_ON_ERROR));
        });
    }

    public function test_global_search_and_related_sorts_use_only_permitted_contextual_names(): void
    {
        TaskHost::run(function (Application $app): void {
            $reader = TaskHost::account('Operator');
            $avery = TaskHost::account('Avery');
            $zane = TaskHost::account('Zane');
            $private = TaskHost::account('Hidden Personal Name');
            $app['auth']->guard()->setUser($reader);
            $app->make(Gate::class)->define(TaskPermissions::READ, static fn (): bool => true);
            $app->instance(TaskAccountNameScope::class, new class extends TaskAccountNameScope
            {
                public function constrain(Builder $accounts, Model&Authenticatable $viewer): void
                {
                    $accounts->where('name', '!=', 'Hidden Personal Name');
                }
            });
            foreach ([
                [101, 'First draft', $reader, $avery, TaskPriority::High, TaskStatus::Open, '2026-12-12'],
                [102, 'Second draft', $reader, $avery, TaskPriority::High, TaskStatus::Open, '2026-12-13'],
                [103, 'Third task', $reader, $zane, TaskPriority::Normal, TaskStatus::InProgress, null],
                [104, 'Fourth task', $reader, $private, TaskPriority::Normal, TaskStatus::Open, null],
                [105, 'Avery outside scope', $private, $avery, TaskPriority::High, TaskStatus::Open, '2026-12-12'],
                [106, 'Literal %_ match', $avery, $reader, TaskPriority::Normal, TaskStatus::Open, null],
                [107, 'Unassigned work', $reader, null, TaskPriority::Normal, TaskStatus::Open, null],
                [108, 'Hidden owner', $private, $reader, TaskPriority::Normal, TaskStatus::Open, null],
            ] as [$id, $title, $owner, $assignee, $priority, $status, $due]) {
                $task = new Task;
                $task->forceFill(['id' => $id, 'title' => $title, 'description' => $id === 107 ? 'Look for notes!' : null,
                    'owner_id' => $owner->getKey(), 'assignee_id' => $assignee?->getKey(),
                    'priority' => $priority, 'status' => $status, 'due_date' => $due])->save();
            }

            $service = $app->make(TaskService::class);
            $search = static fn (string $term): array => $service->list(new TaskFilters(search: $term))->pluck('id')->all();
            self::assertSame([106, 102, 101], $search('Avery'));
            self::assertSame([106, 102, 101], $search((string) $avery->getKey()));
            self::assertSame([104], $search('104'));
            self::assertSame([106], $search('%_'));
            self::assertSame([107], $search('notes!'));
            self::assertSame([104], $search('Fourth'));
            self::assertSame([], $search('Hidden Personal Name'));
            self::assertSame(0, $service->count(new TaskFilters(search: 'Hidden Personal Name')));
            self::assertSame([], $search("' OR 1=1"));
            self::assertSame(7, $service->count());
            $filters = new TaskFilters(search: 'Avery', statuses: TaskStatus::Open, priorities: TaskPriority::High,
                ownerId: $reader->getKey(), assigneeId: $avery->getKey(), dueThrough: '2026-12-12');
            self::assertSame(1, $service->count($filters));
            self::assertSame(1, $service->list($filters)->total());
            self::assertSame([101], $service->list($filters)->pluck('id')->all());

            $sort = static fn (string $field, string $direction, int $page): array => $service->list(
                new TaskFilters(sort: $field, direction: $direction, perPage: 2, page: $page),
            )->pluck('id')->all();
            self::assertSame([101, 102], $sort('assignee_name', 'asc', 1));
            self::assertSame([106, 108], $sort('assignee_name', 'asc', 2));
            self::assertSame([103, 104], $sort('assignee_name', 'asc', 3));
            self::assertSame([103, 108], $sort('assignee_name', 'desc', 1));
            self::assertSame([101, 107], $sort('assignee_name', 'desc', 3));
            self::assertSame([104], $sort('assignee_name', 'desc', 4));
            self::assertSame([106, 101], $sort('owner_name', 'asc', 1));
            self::assertSame([108], $sort('owner_name', 'desc', 4));
        });
    }
}

final class TaskNamesAccount extends LocalUser
{
    protected $table = 'staff';

    protected $primaryKey = 'account_code';

    protected $keyType = 'string';

    public $incrementing = false;
}
