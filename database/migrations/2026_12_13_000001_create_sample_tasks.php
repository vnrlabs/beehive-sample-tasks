<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use VnrLabs\Beehive\SampleTasks\TaskPriority;
use VnrLabs\Beehive\SampleTasks\TaskStatus;

return new class extends Migration
{
    public function up(): void
    {
        $class = config('user-management.model');
        if (! is_string($class) || ! is_subclass_of($class, Model::class)) {
            throw new LogicException('sample-tasks::tasks.incompatible_account_schema');
        }
        $account = new $class;
        $connection = Schema::getConnection();
        if ($account->getConnection() !== $connection || $account->getKeyType() !== 'int') {
            throw new LogicException('sample-tasks::tasks.incompatible_account_schema');
        }
        $column = collect(Schema::getColumns($account->getTable()))->firstWhere('name', $account->getKeyName());
        $supportedType = $connection->getDriverName() === 'sqlite' ? ['integer'] : ['bigint', 'int8'];
        if (! in_array($column['type_name'] ?? null, $supportedType, true)) {
            throw new LogicException('sample-tasks::tasks.incompatible_account_schema');
        }

        Schema::create('sample_tasks', static function (Blueprint $table) use ($account): void {
            $table->id();
            $table->string('title', 255);
            $table->text('description')->nullable();
            $table->foreignId('owner_id')->constrained($account->getTable(), $account->getKeyName())->restrictOnDelete();
            $table->foreignId('assignee_id')->nullable()->constrained($account->getTable(), $account->getKeyName())->restrictOnDelete();
            $table->string('status')->default(TaskStatus::Open->value);
            $table->string('priority')->default(TaskPriority::Normal->value);
            $table->date('due_date')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index('owner_id');
            $table->index('assignee_id');
            $table->index(['status', 'due_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sample_tasks');
    }
};
