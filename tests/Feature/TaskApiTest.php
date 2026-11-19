<?php

namespace Tests\Feature;

use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TaskApiTest extends TestCase
{
    use RefreshDatabase;

    private function task(array $attrs = []): Task
    {
        return Task::factory()->create(array_merge([
            'status' => 'todo',
            'deadline' => now()->addDays(3),
        ], $attrs));
    }

    private function login(): void
    {
        Sanctum::actingAs(User::factory()->create());
    }

    // ---------- GET /api/tasks/{id}: кэш ----------

    public function test_show_returns_task_and_is_cached(): void
    {
        $task = $this->task();

        $this->getJson("/api/tasks/{$task->id}")
            ->assertOk()
            ->assertJson(['id' => $task->id, 'cached' => false]);

        $this->assertTrue(Cache::has("task:{$task->id}"));

        $this->getJson("/api/tasks/{$task->id}")
            ->assertOk()
            ->assertJson(['cached' => true]);
    }

    public function test_cached_flag_is_not_stored_in_cache(): void
    {
        $task = $this->task();
        $this->getJson("/api/tasks/{$task->id}");

        $this->assertArrayNotHasKey('cached', Cache::get("task:{$task->id}"));
    }

    public function test_cache_expires_after_60_seconds(): void
    {
        $task = $this->task();
        $this->getJson("/api/tasks/{$task->id}");

        $this->travel(59)->seconds();
        $this->getJson("/api/tasks/{$task->id}")->assertJson(['cached' => true]);

        $this->travel(2)->seconds();
        $this->getJson("/api/tasks/{$task->id}")->assertJson(['cached' => false]);
    }

    public function test_cache_is_reset_after_status_change(): void
    {
        $this->login();
        $task = $this->task();

        $this->getJson("/api/tasks/{$task->id}")->assertJson(['cached' => false]);
        $this->getJson("/api/tasks/{$task->id}")->assertJson(['cached' => true]);

        $this->patchJson("/api/tasks/{$task->id}/status", ['status' => 'in_progress'])->assertOk();

        $this->getJson("/api/tasks/{$task->id}")
            ->assertJson(['cached' => false, 'status' => 'in_progress']);
    }

    public function test_cache_is_kept_when_transition_is_rejected(): void
    {
        $this->login();
        $task = $this->task(['status' => 'done']);
        $this->getJson("/api/tasks/{$task->id}");

        $this->patchJson("/api/tasks/{$task->id}/status", ['status' => 'todo'])->assertStatus(422);

        $this->assertTrue(Cache::has("task:{$task->id}"));
    }

    // ---------- deadline_status ----------

    public function test_deadline_status_values(): void
    {
        $overdue = $this->task(['deadline' => now()->subHour()]);
        $soon = $this->task(['deadline' => now()->addHours(5)]);
        $ok = $this->task(['deadline' => now()->addDays(3)]);
        $done = $this->task(['status' => 'done', 'deadline' => now()->subDay()]);

        $this->getJson("/api/tasks/{$overdue->id}")->assertJson(['deadline_status' => 'overdue']);
        $this->getJson("/api/tasks/{$soon->id}")->assertJson(['deadline_status' => 'due_soon']);
        $this->getJson("/api/tasks/{$ok->id}")->assertJson(['deadline_status' => 'on_track']);
        $this->getJson("/api/tasks/{$done->id}")->assertJson(['deadline_status' => 'on_track']);
    }

    // ---------- PATCH: переходы ----------

    public static function validTransitions(): array
    {
        return [
            ['todo', 'in_progress'],
            ['in_progress', 'todo'],
            ['in_progress', 'done'],
            ['done', 'in_progress'],
        ];
    }

    public static function invalidTransitions(): array
    {
        return [
            ['done', 'todo'],
            ['todo', 'done'],
            ['todo', 'todo'],
            ['in_progress', 'in_progress'],
            ['done', 'done'],
        ];
    }

    #[DataProvider('validTransitions')]
    public function test_valid_transition(string $from, string $to): void
    {
        $this->login();
        $task = $this->task(['status' => $from]);

        $this->patchJson("/api/tasks/{$task->id}/status", ['status' => $to])
            ->assertOk()
            ->assertJson(['status' => $to]);

        $this->assertSame($to, $task->fresh()->status);
    }

    #[DataProvider('invalidTransitions')]
    public function test_invalid_transition_returns_422(string $from, string $to): void
    {
        $this->login();
        $task = $this->task(['status' => $from]);

        $this->patchJson("/api/tasks/{$task->id}/status", ['status' => $to])
            ->assertStatus(422)
            ->assertJsonStructure(['message']);

        $this->assertSame($from, $task->fresh()->status);
    }

    // ---------- 404 / 422 ----------

    public function test_show_unknown_task_returns_404(): void
    {
        $this->getJson('/api/tasks/9999')->assertNotFound();
    }

    public function test_patch_unknown_task_returns_404(): void
    {
        $this->login();
        $this->patchJson('/api/tasks/9999/status', ['status' => 'done'])->assertNotFound();
    }

    public function test_patch_garbage_status_returns_422(): void
    {
        $this->login();
        $task = $this->task();

        $this->patchJson("/api/tasks/{$task->id}/status", ['status' => 'banana'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');
    }

    public function test_patch_without_status_returns_422(): void
    {
        $this->login();
        $task = $this->task();

        $this->patchJson("/api/tasks/{$task->id}/status", [])
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');
    }

    // ---------- доступ / логин ----------

    public function test_patch_without_token_returns_401(): void
    {
        $task = $this->task();

        $this->patchJson("/api/tasks/{$task->id}/status", ['status' => 'in_progress'])
            ->assertUnauthorized();

        $this->assertSame('todo', $task->fresh()->status);
    }

    public function test_login_returns_working_token(): void
    {
        $user = User::factory()->create(['password' => 'secret123']);
        $task = $this->task();

        $token = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'secret123',
        ])->assertOk()->json('token');

        $this->assertNotEmpty($token);

        $this->withToken($token)
            ->patchJson("/api/tasks/{$task->id}/status", ['status' => 'in_progress'])
            ->assertOk();
    }

    public function test_login_with_wrong_password_returns_401(): void
    {
        $user = User::factory()->create(['password' => 'secret123']);

        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'wrong'])
            ->assertUnauthorized();
    }

    public function test_login_validation(): void
    {
        $this->postJson('/api/login', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email', 'password']);
    }

    // ---------- POST /api/tasks ----------

    public function test_store_creates_task(): void
    {
        $this->postJson('/api/tasks', [
            'title' => 'New task',
            'deadline' => now()->addDay()->toISOString(),
        ])
            ->assertCreated()
            ->assertJson(['title' => 'New task', 'status' => 'todo']);

        $this->assertDatabaseHas('tasks', ['title' => 'New task', 'status' => 'todo']);
    }

    public function test_store_ignores_status_from_client(): void
    {
        $this->postJson('/api/tasks', [
            'title' => 'New task',
            'status' => 'done',
            'deadline' => now()->addDay()->toISOString(),
        ])->assertCreated()->assertJson(['status' => 'todo']);
    }

    public function test_store_requires_title(): void
    {
        $this->postJson('/api/tasks', ['deadline' => now()->addDay()->toISOString()])
            ->assertStatus(422)
            ->assertJsonValidationErrors('title');
    }

    public function test_store_rejects_deadline_in_past(): void
    {
        $this->postJson('/api/tasks', [
            'title' => 'Old',
            'deadline' => now()->subDay()->toISOString(),
        ])->assertStatus(422)->assertJsonValidationErrors('deadline');
    }

    public function test_store_requires_deadline(): void
    {
        $this->postJson('/api/tasks', ['title' => 'No deadline'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('deadline');
    }

    // ---------- GET /api/tasks ----------

    public function test_index_filters_by_status(): void
    {
        $this->task(['status' => 'todo']);
        $this->task(['status' => 'done']);
        $this->task(['status' => 'done']);

        $this->getJson('/api/tasks?status=done')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.status', 'done');
    }

    public function test_index_filters_by_deadline_status(): void
    {
        $this->task(['deadline' => now()->subHour()]);
        $this->task(['deadline' => now()->addHours(5)]);
        $this->task(['deadline' => now()->addDays(3)]);
        $this->task(['status' => 'done', 'deadline' => now()->subDay()]);

        $this->getJson('/api/tasks?deadline_status=overdue')
            ->assertOk()->assertJsonCount(1, 'data');

        $this->getJson('/api/tasks?deadline_status=due_soon')
            ->assertOk()->assertJsonCount(1, 'data');

        // on_track: задача через 3 дня + завершённая
        $this->getJson('/api/tasks?deadline_status=on_track')
            ->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_index_filters_match_item_deadline_status(): void
    {
        $this->task(['deadline' => now()->subHour()]);
        $this->task(['deadline' => now()->addHours(5)]);
        $this->task(['deadline' => now()->addDays(3)]);
        $this->task(['status' => 'done', 'deadline' => now()->subDay()]);

        foreach (['overdue', 'due_soon', 'on_track'] as $value) {
            $items = $this->getJson("/api/tasks?deadline_status={$value}")->json('data');
            foreach ($items as $item) {
                $this->assertSame($value, $item['deadline_status']);
            }
        }
    }

    public function test_index_combines_filters(): void
    {
        $this->task(['status' => 'todo', 'deadline' => now()->subHour()]);
        $this->task(['status' => 'in_progress', 'deadline' => now()->subHour()]);

        $this->getJson('/api/tasks?status=todo&deadline_status=overdue')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_index_pagination(): void
    {
        Task::factory()->count(5)->create(['status' => 'todo', 'deadline' => now()->addDays(3)]);

        $this->getJson('/api/tasks?per_page=2')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 5)
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('meta.last_page', 3);

        $this->getJson('/api/tasks?per_page=2&page=3')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_index_default_page_size(): void
    {
        Task::factory()->count(20)->create(['status' => 'todo', 'deadline' => now()->addDays(3)]);

        $this->getJson('/api/tasks')
            ->assertOk()
            ->assertJsonCount(15, 'data')
            ->assertJsonPath('meta.total', 20);
    }

    public function test_index_rejects_invalid_params(): void
    {
        $this->getJson('/api/tasks?status=banana')->assertStatus(422)->assertJsonValidationErrors('status');
        $this->getJson('/api/tasks?deadline_status=banana')->assertStatus(422)->assertJsonValidationErrors('deadline_status');
        $this->getJson('/api/tasks?per_page=1000')->assertStatus(422)->assertJsonValidationErrors('per_page');
    }

    // ---------- rate limit логина ----------

    public function test_login_is_limited_to_5_attempts_per_minute(): void
    {
        $user = User::factory()->create(['password' => 'secret123']);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/login', ['email' => $user->email, 'password' => 'wrong'])
                ->assertUnauthorized();
        }

        // 6-я попытка блокируется, даже если пароль верный
        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'secret123'])
            ->assertStatus(429)
            ->assertHeader('Retry-After');

        $this->travel(61)->seconds();

        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'secret123'])
            ->assertOk();
    }

    public function test_login_limit_is_per_email(): void
    {
        $blocked = User::factory()->create(['password' => 'secret123']);
        $other = User::factory()->create(['password' => 'secret123']);

        for ($i = 0; $i < 6; $i++) {
            $this->postJson('/api/login', ['email' => $blocked->email, 'password' => 'wrong']);
        }

        $this->postJson('/api/login', ['email' => $other->email, 'password' => 'secret123'])
            ->assertOk();
    }

    // ---------- TaskResource ----------

    private const RESOURCE_KEYS = [
        'id', 'title', 'description', 'status', 'deadline',
        'created_at', 'updated_at', 'deadline_status',
    ];

    public function test_all_task_responses_use_task_resource(): void
    {
        $this->login();

        $id = $this->postJson('/api/tasks', [
            'title' => 'Resource task',
            'deadline' => now()->addDay()->toISOString(),
        ])->assertCreated()->assertJsonStructure(self::RESOURCE_KEYS)->json('id');

        $this->patchJson("/api/tasks/{$id}/status", ['status' => 'in_progress'])
            ->assertOk()
            ->assertJsonStructure(self::RESOURCE_KEYS)
            ->assertJsonMissingPath('data');

        $this->getJson("/api/tasks/{$id}")
            ->assertOk()
            ->assertJsonStructure([...self::RESOURCE_KEYS, 'cached']);

        $this->getJson('/api/tasks')
            ->assertOk()
            ->assertJsonStructure(['data' => ['*' => self::RESOURCE_KEYS], 'links', 'meta']);
    }
}
