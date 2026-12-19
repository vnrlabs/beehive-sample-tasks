<?php

declare(strict_types=1);

use VnrLabs\Beehive\SampleTasks\TaskService;
use VnrLabs\Beehive\SampleTasks\TaskStatus;

require getcwd().'/vendor/autoload.php';
require_once __DIR__.'/ConcurrentTaskHost.php';

[, $schema, $operator, $task] = $argv;
$app = ConcurrentTaskHost::boot($schema);
$db = $app['db']->connection();
$db->selectOne("SELECT set_config('application_name', ?, false)", ['worker-'.$schema]);
$db->statement("SET lock_timeout = '12s'");
ConcurrentTaskHost::authorize($app, (int) $operator);
$app->make(TaskService::class)->updateStatus((int) $task, TaskStatus::Completed);

echo "completed\n";
