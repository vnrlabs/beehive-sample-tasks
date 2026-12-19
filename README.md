# Sample Tasks

Install `vnrlabs/sample-tasks` in a PHP 8.5 and Laravel 13 host. Laravel discovers its provider. User Management supplies the local account model. Hook dispatch and audit recording use the bindings selected by the host.

Publish the config with `php artisan vendor:publish --tag=sample-tasks-config`. Pagination defaults to 25 with a maximum of 100. Set a positive default no greater than the configured maximum. Invalid configuration raises a localized exception key.

Run `composer validate --strict --no-check-lock` and `composer --working-dir=tests/ci test` from this directory to check the package in a standalone host.

## Task storage

Publish User Management migrations, then publish the task migration with `php artisan vendor:publish --tag=sample-tasks-migrations`. Run them in that order. The default schema expects compatible BigInt account keys on the task connection. The owner and assignee relationships use the configured account model and retain soft-deleted references. The foreign keys restrict physical account deletion.

For a host-owned UUID, ULID or other key schema, adapt the published migration before running it. Keep the task table and all task columns, substitute foreign columns of the same type and size as the account primary key, and retain the constraint and nullability rules. Task rollback drops only `sample_tasks`.

## Authorization and audit

Grant the operation ability through native Gate. `sample-tasks.task.manage-all` extends the task resource scope while the operation grant remains mandatory. Hosts can replace the native `accessSampleTask` and `createSampleTask` abilities and bind their own `TaskQueryScope`. Keep resource policy and SQL query scope aligned.

Bind the host's `AuditRecorder` to write through the same Laravel connection and transaction as the task. Actual task changes require an audit entry. The journal masks description changes and excludes internal timestamps. Optional synchronous before hooks can veto a change. Lifecycle events and after hooks run after the outermost commit.

Combined forms can submit an `extensions` map in the create or update DTO. Use a dotted namespace such as `example.estimate` with a bounded map of ordinary JSON-safe input. The `sample-tasks.extensions.persist` filter receives the locked or newly saved task ID, operation, connection name, submitted maps and shared hook context. Each contributor must authorize and validate its own namespace, verify it uses the same connection and active transaction, then append its namespace to the acknowledgement list. It owns its own persistence and audit. An exception or incomplete acknowledgement rolls the combined save back.

Run the concurrency check by setting `TASK_TEST_PG_HOST`, `TASK_TEST_PG_DATABASE`, `TASK_TEST_PG_USER` and `TASK_TEST_PG_PASSWORD` when running `composer --working-dir=tests/ci test` against a dedicated PostgreSQL test database. The user needs permission to create a disposable schema. The test verifies a second transaction waits on a PostgreSQL lock and produces no second completion audit or event.

Opt in to the action availability example from a host service provider that uses the hook runtime:

```php
$this->app->tag(
    \VnrLabs\Beehive\SampleTasks\Examples\TaskActionAvailabilityFilter::class,
    'hook.filter:sample-tasks.task.enrich',
);
```

The handler adds `sample_tasks` to the read extension map with action hints and allowed next statuses. Each mutation checks authorization and lifecycle rules again.

## Domain operations

Resolve `TaskService` from Laravel's container.

| Method | Permission or result |
| --- | --- |
| `create(CreateTaskData)` | `sample-tasks.task.create` and the creation policy. The authenticated account is the owner and default assignee. Pass `assigneeId` to select a different eligible local account with assign permission and authorized account selection. |
| `update(id, UpdateTaskData)` | `sample-tasks.task.update`. Omit unchanged fields, or use null to clear description or due date. |
| `get(id)` | `sample-tasks.task.read`. Returns safe `TaskData` for a visible task. |
| `list(TaskFilters)` and `count(TaskFilters)` | `sample-tasks.task.read`. Apply identical scoped filters. Listing returns a native length-aware paginator. |
| `summary()` | `sample-tasks.task.read`. Counts by status and overdue within the same scope. |
| `assign(id, assigneeId)` | `sample-tasks.task.assign`. Owner stays fixed. A new non-self assignee must be selectable through User Management and active. Null unassigns. |
| `updateStatus(id, TaskStatus)` | `sample-tasks.status.update`. Completed and not-applicable tasks can move to open. |
| `delete(id)` | `sample-tasks.task.delete`. Soft deletion preserves task storage and account references. |

Mutation responses contain the task ID. A subsequent read has its own permission and resource checks. Map Gate denial and missing scoped resources separately. Map validation and business-rule failures using the returned package translation keys in the host renderer. Required audit or persistence failures abort the transaction.

Use canonical `YYYY-MM-DD` dates. Creation-date filters include the whole selected local day. Overdue means an open or in-progress task with a due date earlier than today in the application timezone. Completion timestamps are stored in UTC. Priority sorts low, normal, high and urgent in ascending order. Date sort puts missing due dates last. Results use task ID as a stable tie-breaker.

## Lifecycle hooks and events

| Hook | Purpose |
| --- | --- |
| `sample-tasks.change.before` | Receives the safe planned diff and trusted context after authorization. A thrown exception aborts the mutation. |
| `sample-tasks.change.after` | Receives the safe actual diff and same operation context after the native event. |
| `sample-tasks.task.enrich` | Receives `taskIds` for an authorized batch. Return optional namespaced extension maps keyed by those IDs. |
| `sample-tasks.extensions.persist` | Receives the combined form envelope after the authorized task has been saved or locked. Return acknowledgements for every submitted namespace. |

Subscribers can listen for `TaskCreated`, `TaskUpdated`, `TaskAssignmentChanged`, `TaskStatusChanged` and `TaskDeleted` under the package's `Events` namespace. Events carry stable task IDs and trusted audit context. Actual and effective actors, request/correlation IDs, operation IDs and tenant attribution come from host bindings. The journal uses the package's manifest identity for required audit entries. Post-commit failures are reported without changing the mutation result.

Extensions can also expose their own protected operations and forms. For combined forms, keep namespaced inputs separate from core attributes and use the same transaction for extension writes and required audits. Acknowledgements must omit namespaces absent from the request. Extension-only saves do not touch core timestamps or emit core lifecycle events.

The [API] and [UI] adapters own request validation, slot wiring and form submission. [BRD-14] owns actual composition with the selected recorder, [Comments] and [Task Estimation].

## Contextual account names

Task detail and listing can expose `ownerName` and `assigneeName` alongside their existing account IDs. These are contextual task fields available without a user-directory grant. They use two aliased left joins to the configured account model on the task connection. The configured model's global scopes and soft deletion are honored. Bind `TaskAccountNameScope` to constrain name disclosure for the trusted viewer, including tenant-specific restrictions. Related names outside that scope are null. Keep the stored ID for display fallback and treat a null assignee ID as unassigned.

Global search matches a literal substring of title, description or a permitted contextual name. It also matches exact task and account IDs where the term fits the configured key type. Use `owner_name` or `assignee_name` to sort by the visible name. Missing and hidden names sort last in either direction, with task ID breaking ties. Account authorization and all other task filters still apply before counts and pagination.

## Extend the protected list query

Register an optional filter on `sample-tasks.task.list.query` (container tag `hook.filter:sample-tasks.task.list.query`). The filter runs once before each list or count call. It receives a `TaskListQuery` value with the native Eloquent `query` and, for nonempty global search, a separate native `search` builder. Immutable hook arguments contain `search`, `extensions`, `sort`, and `direction`.

Use dotted namespaces such as `vendor.estimates` for `TaskFilters::extensions`. The handler validates and consumes its submitted fields, then calls `acknowledgeFilters('vendor.estimates')`. For a supported requested sort such as `vendor.estimates.points`, apply native ordering and call `acknowledgeSort('vendor.estimates.points')`. Return the same contribution. A request with a filter or sort that no handler acknowledges fails with a localized domain error.

For example, after independently authorizing and joining a one-row-per-task projection as `visible_estimates`:

```php
$contribution->query->addSelect('visible_estimates.points as task_extension_estimate_points');
$contribution->project('vendor.estimates', ['points' => 'task_extension_estimate_points']);
if ($contribution->search !== null && $validatedSearchPoints !== null) {
    $contribution->search->orWhere('visible_estimates.points', $validatedSearchPoints);
}

return $contribution;
```

Use bound values and the task connection. Add global-search alternatives only to the grouped search builder. Contributors own permission checks, validation, filter/sort effects, and which values can influence results. Preserve the task predicates, core columns and one row per task. Aggregate one-to-many data before joining. Core executes native count and pagination and appends the task ID tie-breaker. Hook handlers are trusted PHP and have access to the live builder.

Use the separate `sample-tasks.task.enrich` filter for page-only display fields. It cannot overwrite a query-owned field. Detail reads and the dashboard summary use their existing paths.

The [integration fixture](tests/TaskIntegratedListingTest.php) demonstrates this pattern across two pages. It aggregates visible estimates before joining, applies an authorized filter and sort, and adds a search alternative inside the shared group. A separate batched comments contribution supplies display counts after pagination. Run `composer --working-dir=tests/ci test` to verify both contributors and the base listing without either one.

## Standalone CI

Run `composer --working-dir=tests/ci test` with PHP 8.5, Git and Composer. The test fixture fetches the pinned standalone dependencies into a temporary directory. Development aliases exist only in the clean consumer fixture. See [migration provenance](MIGRATION_PROVENANCE.md) for the original source revision.
