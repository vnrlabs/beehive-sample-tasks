<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use VnrLabs\Beehive\UserManagement\LocalUser;

final class TaskHost
{
    public static function run(Closure $test): void
    {
        $app = Application::configure(getcwd())->withExceptions()->create();

        try {
            $app->make(Kernel::class)->bootstrap();
            config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
            (require \Composer\InstalledVersions::getInstallPath('vnrlabs/user-management').'/database/migrations/2026_12_12_000000_create_local_users.php')->up();
            (require __DIR__.'/../database/migrations/2026_12_13_000001_create_sample_tasks.php')->up();
            $test($app);
        } finally {
            restore_exception_handler();
            restore_error_handler();
        }
    }

    public static function account(string $name): LocalUser
    {
        $user = new LocalUser;
        $user->forceFill(['name' => $name])->saveOrFail();

        return $user;
    }
}
