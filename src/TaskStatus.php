<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\SampleTasks;

enum TaskStatus: string
{
    case Open = 'open';
    case InProgress = 'in_progress';
    case NotApplicable = 'not_applicable';
    case Completed = 'completed';

    public function editable(): bool
    {
        return $this === self::Open || $this === self::InProgress;
    }

    /** @return list<self> */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Open => [self::InProgress, self::NotApplicable, self::Completed],
            self::InProgress => [self::Open, self::NotApplicable, self::Completed],
            self::Completed, self::NotApplicable => [self::Open],
        };
    }
}
