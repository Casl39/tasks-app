<?php

namespace Database\Seeders;

use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        User::firstOrCreate(
            ['email' => 'test@example.com'],
            ['name' => 'Test User', 'password' => 'password']
        );

        if (Task::count() > 0) {
            return;
        }

        Task::create(['title' => 'Todo task', 'status' => 'todo', 'deadline' => now()->addDays(3)]);
        Task::create(['title' => 'Progress task', 'status' => 'in_progress', 'deadline' => now()->addHours(5)]);
        Task::create(['title' => 'Done task', 'status' => 'done', 'deadline' => now()->subDay()]);
        Task::create(['title' => 'Overdue task', 'status' => 'todo', 'deadline' => now()->subDay()]);
    }
}
