<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\SampleTasks;

use Illuminate\Contracts\Container\Container;
use LogicException;
use SensitiveParameter;
use VnrLabs\Beehive\PlatformContracts\AuditContext;
use VnrLabs\Beehive\PlatformHookContracts\HookArguments;
use VnrLabs\Beehive\PlatformHookContracts\HookDispatcher;

/** @internal */
final readonly class TaskExtensions
{
    public const string PERSIST = 'sample-tasks.extensions.persist';

    public function __construct(private Container $app) {}

    public function persist(Task $task, string $operation, #[SensitiveParameter] array $extensions, AuditContext $context): void
    {
        if ($extensions === []) {
            return;
        }
        $connection = $task->getConnection();
        if (! $task->exists || $connection->transactionLevel() < 1 || ! in_array($operation, ['create', 'update'], true)) {
            throw new LogicException('sample-tasks::tasks.transaction_required');
        }
        if (! $this->app->bound(HookDispatcher::class)) {
            throw new LogicException('sample-tasks::tasks.unhandled_extensions');
        }

        $acknowledged = $this->app->make(HookDispatcher::class)->applyFilters(self::PERSIST, [], new HookArguments([
            'taskId' => (string) $task->getKey(),
            'operation' => $operation,
            'extensions' => $extensions,
            'connection' => $connection->getName(),
        ]), TaskJournal::hookContext($context));

        if (! is_array($acknowledged) || ! array_is_list($acknowledged)) {
            throw new LogicException('sample-tasks::tasks.unhandled_extensions');
        }

        $pending = $extensions;
        foreach ($acknowledged as $namespace) {
            if (! is_string($namespace) || ! isset($pending[$namespace])) {
                throw new LogicException('sample-tasks::tasks.unhandled_extensions');
            }
            unset($pending[$namespace]);
        }

        if ($pending !== []) {
            throw new LogicException('sample-tasks::tasks.unhandled_extensions');
        }
    }
}
