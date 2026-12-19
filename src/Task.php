<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\SampleTasks;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

final class Task extends Model
{
    use SoftDeletes;

    protected $table = 'sample_tasks';

    protected $attributes = ['status' => 'open', 'priority' => 'normal'];

    protected function casts(): array
    {
        return [
            'status' => TaskStatus::class,
            'priority' => TaskPriority::class,
        ];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(config('user-management.model'), 'owner_id')->withTrashed();
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(config('user-management.model'), 'assignee_id')->withTrashed();
    }

    protected function dueDate(): Attribute
    {
        return Attribute::make(
            get: static fn (?string $value): ?DateTimeImmutable => $value === null ? null : new DateTimeImmutable($value),
            set: static fn (DateTimeInterface|string|null $value): ?string => $value instanceof DateTimeInterface
                ? $value->format('Y-m-d')
                : TaskFields::date($value),
        );
    }

    protected function completedAt(): Attribute
    {
        $timezone = new DateTimeZone('UTC');

        return Attribute::make(
            get: static fn (?string $value): ?DateTimeImmutable => $value === null ? null : new DateTimeImmutable($value, $timezone),
            set: static fn (?DateTimeInterface $value): ?string => $value === null ? null : DateTimeImmutable::createFromInterface($value)
                ->setTimezone($timezone)->format('Y-m-d H:i:s'),
        );
    }
}
