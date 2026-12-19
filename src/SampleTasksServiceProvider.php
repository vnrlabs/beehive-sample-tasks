<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\SampleTasks;

use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Support\ServiceProvider;
use VnrLabs\Beehive\PlatformContracts\AuditEntryFactory;
use VnrLabs\Beehive\PlatformContracts\PackageIdentityResolver;
use VnrLabs\Beehive\PlatformContracts\PermissionDefinitionFactory;

final class SampleTasksServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $identity = PackageIdentityResolver::fromManifest(__DIR__.'/../composer.json');
        $this->app->when(TaskPermissionContributor::class)->needs(PermissionDefinitionFactory::class)
            ->give(static fn () => new PermissionDefinitionFactory($identity));
        $this->app->when(TaskJournal::class)->needs(AuditEntryFactory::class)
            ->give(static fn () => new AuditEntryFactory($identity));
        $this->app->tag(TaskPermissionContributor::class, 'beehive.permissions');
        $this->replaceConfigRecursivelyFrom(__DIR__.'/../config/sample-tasks.php', 'sample-tasks');
    }

    public function boot(): void
    {
        $this->callAfterResolving(Gate::class, static function (Gate $gate): void {
            foreach ([TaskPolicy::ACCESS, TaskPolicy::CREATE] as $ability) {
                if (! $gate->has($ability)) {
                    $gate->define($ability, TaskPolicy::class.'@'.$ability);
                }
            }
        });
        $this->app->make(TaskPagination::class)->validate();
        $this->publishesMigrations([__DIR__.'/../database/migrations' => database_path('migrations')], 'sample-tasks-migrations');
        $this->loadTranslationsFrom(__DIR__.'/../resources/lang', 'sample-tasks');
        $this->publishes([
            __DIR__.'/../config/sample-tasks.php' => config_path('sample-tasks.php'),
        ], 'sample-tasks-config');
    }
}
