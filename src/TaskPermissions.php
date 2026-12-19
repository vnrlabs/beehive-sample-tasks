<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\SampleTasks;

final class TaskPermissions
{
    public const string READ = 'sample-tasks.task.read';

    public const string CREATE = 'sample-tasks.task.create';

    public const string UPDATE = 'sample-tasks.task.update';

    public const string DELETE = 'sample-tasks.task.delete';

    public const string ASSIGN = 'sample-tasks.task.assign';

    public const string STATUS_UPDATE = 'sample-tasks.status.update';

    public const string MANAGE_ALL = 'sample-tasks.task.manage-all';

    public const string AUDIT_READ = 'sample-tasks.audit.read';
}
