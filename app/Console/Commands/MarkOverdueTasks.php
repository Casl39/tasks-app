<?php

namespace App\Console\Commands;

use App\Jobs\RecordOverdueTask;
use App\Models\Task;
use Illuminate\Console\Command;

class MarkOverdueTasks extends Command
{
    protected $signature = 'tasks:mark-overdue';

    protected $description = 'Ставит в очередь запись о просроченных задачах (дедлайн прошёл, статус не done)';

    public function handle(): int
    {
        $queued = 0;

        Task::query()
            ->where('status', '!=', 'done')
            ->where('deadline', '<', now())
            ->whereDoesntHave('overdueRecord')
            ->chunkById(100, function ($tasks) use (&$queued) {
                foreach ($tasks as $task) {
                    RecordOverdueTask::dispatch($task->id);
                    $queued++;
                }
            });

        $this->info("Queued {$queued} overdue task(s).");

        return self::SUCCESS;
    }
}
