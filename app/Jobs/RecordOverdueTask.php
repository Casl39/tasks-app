<?php

namespace App\Jobs;

use App\Models\OverdueTask;
use App\Models\Task;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class RecordOverdueTask implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public int $tries = 3;

    /** Пока job с таким id в очереди/выполняется, дубль не ставится. */
    public int $uniqueFor = 3600;

    public function __construct(public int $taskId)
    {
    }

    public function uniqueId(): string
    {
        return (string) $this->taskId;
    }

    public function handle(): void
    {
        $task = Task::find($this->taskId);

        // Пока job ждал в очереди, задачу могли завершить или перенести дедлайн.
        if (! $task || $task->status === 'done' || $task->deadline->isFuture()) {
            return;
        }

        // createOrFirst + unique(task_id): повторный запуск не создаёт дубль.
        OverdueTask::createOrFirst(
            ['task_id' => $task->id],
            ['deadline' => $task->deadline],
        );
    }
}
