<?php

namespace Tests\Feature;

use App\Jobs\RecordOverdueTask;
use App\Models\OverdueTask;
use App\Models\Task;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class OverdueTasksTest extends TestCase
{
    use RefreshDatabase;

    private function task(array $attrs = []): Task
    {
        return Task::factory()->create(array_merge([
            'status' => 'todo',
            'deadline' => now()->addDays(3),
        ], $attrs));
    }

    public function test_command_queues_jobs_only_for_open_overdue_tasks(): void
    {
        Queue::fake();

        $overdue = $this->task(['deadline' => now()->subHour()]);
        $inProgress = $this->task(['status' => 'in_progress', 'deadline' => now()->subHour()]);
        $future = $this->task(['deadline' => now()->addDay()]);
        $done = $this->task(['status' => 'done', 'deadline' => now()->subDay()]);
        $already = $this->task(['deadline' => now()->subHour()]);
        OverdueTask::create(['task_id' => $already->id, 'deadline' => $already->deadline]);

        $this->artisan('tasks:mark-overdue')->assertSuccessful();

        Queue::assertPushed(RecordOverdueTask::class, 2);
        Queue::assertPushed(RecordOverdueTask::class, fn ($job) => $job->taskId === $overdue->id);
        Queue::assertPushed(RecordOverdueTask::class, fn ($job) => $job->taskId === $inProgress->id);
        Queue::assertNotPushed(RecordOverdueTask::class, fn ($job) => in_array(
            $job->taskId,
            [$future->id, $done->id, $already->id],
            true
        ));
    }

    public function test_command_writes_record_through_queue_job(): void
    {
        // в тестах QUEUE_CONNECTION=sync, job выполняется сразу
        $overdue = $this->task(['deadline' => now()->subHour()]);
        $future = $this->task(['deadline' => now()->addDay()]);

        $this->artisan('tasks:mark-overdue')->assertSuccessful();

        $this->assertDatabaseHas('overdue_tasks', ['task_id' => $overdue->id]);
        $this->assertDatabaseMissing('overdue_tasks', ['task_id' => $future->id]);
    }

    public function test_second_run_does_not_queue_already_recorded_tasks(): void
    {
        $this->task(['deadline' => now()->subHour()]);
        $this->artisan('tasks:mark-overdue')->assertSuccessful();

        Queue::fake();
        $this->artisan('tasks:mark-overdue')->assertSuccessful();

        Queue::assertNothingPushed();
        $this->assertSame(1, OverdueTask::count());
    }

    public function test_job_is_idempotent(): void
    {
        $task = $this->task(['deadline' => now()->subHour()]);

        (new RecordOverdueTask($task->id))->handle();
        (new RecordOverdueTask($task->id))->handle();

        $this->assertSame(1, OverdueTask::where('task_id', $task->id)->count());
    }

    public function test_job_skips_task_that_is_no_longer_overdue(): void
    {
        $moved = $this->task(['deadline' => now()->addDay()]);
        $done = $this->task(['status' => 'done', 'deadline' => now()->subDay()]);

        (new RecordOverdueTask($moved->id))->handle();
        (new RecordOverdueTask($done->id))->handle();
        (new RecordOverdueTask(999999))->handle();

        $this->assertSame(0, OverdueTask::count());
    }

    public function test_command_is_scheduled(): void
    {
        $this->artisan('schedule:list')->expectsOutputToContain('tasks:mark-overdue');
    }
}
