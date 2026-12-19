<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\SampleTasks;

use VnrLabs\Beehive\PlatformContracts\PermissionContributor;
use VnrLabs\Beehive\PlatformContracts\PermissionDefinitionFactory;

final readonly class TaskPermissionContributor implements PermissionContributor
{
    public function __construct(private PermissionDefinitionFactory $factory) {}

    public function permissions(): iterable
    {
        yield $this->factory->fromAbilityKey(TaskPermissions::READ, 'sample-tasks::permissions.read');
        yield $this->factory->fromAbilityKey(TaskPermissions::CREATE, 'sample-tasks::permissions.create');
        yield $this->factory->fromAbilityKey(TaskPermissions::UPDATE, 'sample-tasks::permissions.update');
        yield $this->factory->fromAbilityKey(TaskPermissions::DELETE, 'sample-tasks::permissions.delete');
        yield $this->factory->fromAbilityKey(TaskPermissions::ASSIGN, 'sample-tasks::permissions.assign');
        yield $this->factory->fromAbilityKey(TaskPermissions::STATUS_UPDATE, 'sample-tasks::permissions.status_update');
        yield $this->factory->fromAbilityKey(TaskPermissions::MANAGE_ALL, 'sample-tasks::permissions.manage_all');
        yield $this->factory->auditRead('sample-tasks::permissions.audit_read');
    }
}
