<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\SampleTasks;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Str;
use LogicException;
use SensitiveParameter;
use Throwable;
use VnrLabs\Beehive\PlatformAuditLaravel\AuditPolicy;
use VnrLabs\Beehive\PlatformAuditLaravel\EntityAudit;
use VnrLabs\Beehive\PlatformAuditLaravel\EntitySnapshot;
use VnrLabs\Beehive\PlatformContracts\ActorReference;
use VnrLabs\Beehive\PlatformContracts\AuditContext;
use VnrLabs\Beehive\PlatformContracts\AuditEntryFactory;
use VnrLabs\Beehive\PlatformContracts\AuditRecorder;
use VnrLabs\Beehive\PlatformContracts\PrincipalContext;
use VnrLabs\Beehive\PlatformContracts\RequestContext;
use VnrLabs\Beehive\PlatformHookContracts\HookArguments;
use VnrLabs\Beehive\PlatformHookContracts\HookContext;
use VnrLabs\Beehive\PlatformHookContracts\HookDispatcher;
use VnrLabs\Beehive\SampleTasks\Events\TaskAssignmentChanged;
use VnrLabs\Beehive\SampleTasks\Events\TaskCreated;
use VnrLabs\Beehive\SampleTasks\Events\TaskDeleted;
use VnrLabs\Beehive\SampleTasks\Events\TaskStatusChanged;
use VnrLabs\Beehive\SampleTasks\Events\TaskUpdated;

/** @internal Receives an authorized task inside the caller's transaction. */
final readonly class TaskJournal
{
    public function __construct(
        private Container $app,
        private Dispatcher $events,
        private TaskAccess $access,
        private AuditEntryFactory $entries,
        private EntityAudit $audit,
    ) {}

    public function context(): AuditContext
    {
        $trusted = $this->app->bound(AuditContext::class) ? $this->app->make(AuditContext::class) : new AuditContext;
        $principal = $this->app->bound(PrincipalContext::class) ? $this->app->make(PrincipalContext::class)->principal() : null;
        $request = $this->app->bound(RequestContext::class) ? $this->app->make(RequestContext::class) : null;

        return new AuditContext(
            $trusted->occurredAt ?? new DateTimeImmutable('now', new DateTimeZone('UTC')),
            $trusted->actor ?? $principal?->actor ?? new ActorReference('user', (string) $this->access->actor()->getKey()),
            $trusted->requestId ?? $request?->requestId(),
            $trusted->correlationId ?? $request?->correlationId(),
            $trusted->operationId ?? (string) Str::uuid(),
            $trusted->tenantId,
            $trusted->effectiveActor,
        );
    }

    public function change(Task $task, TaskChange $change, #[SensitiveParameter] array $attributes, AuditContext $context): void
    {
        $connection = $task->getConnection();
        if ($connection->transactionLevel() < 1) {
            throw new LogicException('sample-tasks::tasks.transaction_required');
        }

        $fields = $change->fields();
        $policy = new AuditPolicy(array_combine($fields, $fields), in_array('description', $fields, true) ? ['description' => true] : []);
        $before = $task->exists ? EntitySnapshot::capture($task, $policy) : EntitySnapshot::absent();
        $preview = (clone $task)->forceFill($attributes);
        if ($change === TaskChange::Deleted) {
            $preview->deleted_at = $task->freshTimestamp();
        }
        $planned = $before->changesTo(EntitySnapshot::capture($preview, $policy))->jsonSerialize();
        if ($planned === []) {
            return;
        }

        $recorder = $this->app->bound(AuditRecorder::class) ? $this->app->make(AuditRecorder::class) : null;
        if ($recorder === null) {
            throw new LogicException('sample-tasks::tasks.audit_required');
        }

        $hooks = $this->app->bound(HookDispatcher::class) ? $this->app->make(HookDispatcher::class) : null;
        $hookContext = self::hookContext($context);
        $id = $task->getKey();
        $hooks?->doAction('sample-tasks.change.before', $this->arguments($change, $id === null ? null : (string) $id, $planned), $hookContext);
        $previousStatus = $task->status;
        $saved = $change === TaskChange::Deleted ? $task->delete() : $task->forceFill($attributes)->save();
        if (! $saved) {
            throw new LogicException('sample-tasks::tasks.change_not_saved');
        }

        $task->refresh();
        $id = (string) $task->getKey();
        $entry = $this->audit->prepare(
            $this->entries->create($change->value, 'task', $id, $context),
            $before,
            EntitySnapshot::capture($task, $policy),
        ) ?? throw new LogicException('sample-tasks::tasks.change_not_saved');
        $this->audit->record($entry, $recorder);

        $event = match ($change) {
            TaskChange::Created => new TaskCreated($id, $change->value, $context, $task->owner_id, $task->assignee_id),
            TaskChange::Updated => new TaskUpdated($id, $change->value, $context),
            TaskChange::Assignment => new TaskAssignmentChanged($id, $change->value, $context),
            TaskChange::Status, TaskChange::Completed, TaskChange::Reopened => new TaskStatusChanged($id, $change->value, $context, $previousStatus, $task->status),
            TaskChange::Deleted => new TaskDeleted($id, $change->value, $context),
        };
        $arguments = $this->arguments($change, $id, $entry->changes->jsonSerialize());
        $connection->afterCommit(function () use ($event, $hooks, $arguments, $hookContext): void {
            $this->notify(fn () => $this->events->dispatch($event), 'event', $hookContext);
            if ($hooks !== null) {
                $this->notify(fn () => $hooks->doAction('sample-tasks.change.after', $arguments, $hookContext), 'after_hook', $hookContext);
            }
        });
    }

    public static function hookContext(AuditContext $context): HookContext
    {
        return new HookContext($context->operationId, $context->occurredAt, $context->requestId, $context->correlationId, $context->actor, $context->tenantId);
    }

    private function arguments(TaskChange $change, ?string $id, array $changes): HookArguments
    {
        return new HookArguments(['action' => $change->value, 'taskId' => $id, 'changes' => $changes]);
    }

    private function notify(Closure $send, string $channel, HookContext $context): void
    {
        try {
            $send();
        } catch (Throwable) {
            try {
                report(new TaskNotificationFailure($channel, $context->operationId));
            } catch (Throwable) {
                // Reporting cannot invalidate a committed change or skip the next notification.
            }
        }
    }
}
