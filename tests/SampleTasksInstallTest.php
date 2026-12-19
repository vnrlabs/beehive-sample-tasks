<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\TestCase;
use VnrLabs\Beehive\SampleTasks\SampleTasksServiceProvider;
use VnrLabs\Beehive\SampleTasks\TaskPagination;

final class SampleTasksInstallTest extends TestCase
{
    public function test_independent_installation_and_localized_pagination_configuration(): void
    {
        $app = Application::configure(getcwd())->create();

        try {
            $app->make(Kernel::class)->bootstrap();
            $packages = array_values(array_filter(InstalledVersions::getInstalledPackages(), static fn (string $name): bool => str_starts_with($name, 'vnrlabs/')));
            sort($packages);
            self::assertSame([
                'vnrlabs/platform-audit-laravel',
                'vnrlabs/platform-contracts',
                'vnrlabs/platform-hook-contracts',
                'vnrlabs/sample-tasks',
                'vnrlabs/user-management',
            ], $packages);
            self::assertCount(1, $app->getProviders(SampleTasksServiceProvider::class));
            self::assertSame(['per_page' => 25, 'max_per_page' => 100], config('sample-tasks.pagination'));
            $key = 'sample-tasks::tasks.invalid_pagination_configuration';
            self::assertNotSame($key, __($key));

            $app['config']->set('sample-tasks.pagination', ['per_page' => 10, 'max_per_page' => 30]);
            $pagination = $app->make(TaskPagination::class);
            $pagination->validate();
            $app['config']->set('sample-tasks.pagination.per_page', 31);

            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage($key);
            $pagination->validate();
        } finally {
            restore_exception_handler();
            restore_error_handler();
        }
    }
}
