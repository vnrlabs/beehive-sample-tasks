<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\SampleTasks;

use SensitiveParameter;

/** @internal */
final readonly class TaskWrite
{
    public function __construct(private TaskJournal $journal, private TaskExtensions $extensions) {}

    public function save(
        Task $task,
        TaskChange $change,
        #[SensitiveParameter] array $attributes,
        #[SensitiveParameter] array $extensions = [],
    ): void {
        $context = $this->journal->context();
        $this->journal->change($task, $change, $attributes, $context);
        $this->extensions->persist($task, $change === TaskChange::Created ? 'create' : 'update', $extensions, $context);
    }
}
