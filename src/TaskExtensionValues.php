<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\SampleTasks;

use InvalidArgumentException;
use JsonException;
use SensitiveParameter;
use VnrLabs\Beehive\PlatformHookContracts\HookArguments;

/** @internal */
final class TaskExtensionValues
{
    public static function validate(#[SensitiveParameter] array $extensions, bool $allowSampleTasks = false): array
    {
        try {
            $extensions = new HookArguments(['extensions' => $extensions])->get('extensions');
            $encoded = json_encode($extensions, JSON_THROW_ON_ERROR);
        } catch (InvalidArgumentException|JsonException) {
            throw new InvalidArgumentException('sample-tasks::tasks.invalid_extensions');
        }

        if (strlen($encoded) > 32768) {
            throw new InvalidArgumentException('sample-tasks::tasks.invalid_extensions');
        }

        foreach ($extensions as $namespace => $values) {
            if (! is_string($namespace) || (! ($allowSampleTasks && $namespace === 'sample_tasks') && ! preg_match('/\A[a-z][a-z0-9-]*(?:\.[a-z][a-z0-9-]*)+\z/', $namespace))
                || ! is_array($values) || ($values !== [] && array_is_list($values))) {
                throw new InvalidArgumentException('sample-tasks::tasks.invalid_extensions');
            }
            self::safeValues($values);
        }

        return $extensions;
    }

    private static function safeValues(array $values): void
    {
        foreach ($values as $key => $value) {
            if (is_string($key) && preg_match('/password|passwd|credential|token|secret|api[_.-]?key|private[_.-]?key/i', $key)) {
                throw new InvalidArgumentException('sample-tasks::tasks.invalid_extensions');
            }
            if (is_array($value)) {
                self::safeValues($value);
            } elseif ($value !== null && ! is_scalar($value)) {
                throw new InvalidArgumentException('sample-tasks::tasks.invalid_extensions');
            }
        }
    }
}
