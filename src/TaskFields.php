<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\SampleTasks;

use DateTimeImmutable;
use InvalidArgumentException;
use SensitiveParameter;

/** @internal */
final class TaskFields
{
    public static function title(string $title): string
    {
        $title = trim($title);
        if ($title === '' || ! mb_check_encoding($title, 'UTF-8') || mb_strlen($title) > 255 || str_contains($title, "\0")) {
            throw new InvalidArgumentException('sample-tasks::tasks.invalid_title');
        }

        return $title;
    }

    public static function description(#[SensitiveParameter] ?string $description): ?string
    {
        if ($description === null) {
            return null;
        }
        if (! mb_check_encoding($description, 'UTF-8') || strlen($description) > 65535 || str_contains($description, "\0")) {
            throw new InvalidArgumentException('sample-tasks::tasks.invalid_description');
        }

        $description = trim($description);

        return $description === '' ? null : $description;
    }

    public static function date(?string $date): ?string
    {
        if ($date === null) {
            return null;
        }
        if (! preg_match('/\A[1-9]\d{3}-\d{2}-\d{2}\z/', $date)
            || ((DateTimeImmutable::createFromFormat('!Y-m-d', $date) ?: null)?->format('Y-m-d')) !== $date) {
            throw new InvalidArgumentException('sample-tasks::tasks.invalid_date');
        }

        return $date;
    }
}
