<?php

namespace App\Http\Controllers;

use App\Http\Requests\ListTasksRequest;
use App\Http\Requests\StoreTaskRequest;
use App\Http\Requests\UpdateTaskStatusRequest;
use App\Http\Resources\TaskResource;
use App\Models\Task;
use Illuminate\Support\Facades\Cache;

class TaskController extends Controller
{
    private const CACHE_TTL = 60;

    private function cacheKey($id): string
    {
        return "task:{$id}";
    }

    public function index(ListTasksRequest $request)
    {
        $query = Task::query();

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('deadline_status')) {
            $query->filterDeadlineStatus($request->input('deadline_status'));
        }

        $tasks = $query->orderBy('id')
            ->paginate($request->integer('per_page', 15))
            ->withQueryString();

        return TaskResource::collection($tasks);
    }

    public function store(StoreTaskRequest $request)
    {
        $task = Task::create($request->validated())->refresh();

        return response()->json(TaskResource::make($task)->resolve(), 201);
    }

    public function show($id)
    {
        $key = $this->cacheKey($id);

        $data = Cache::get($key);
        if ($data !== null) {
            return array_merge($data, ['cached' => true]);
        }

        $task = Task::findOrFail($id);
        $data = TaskResource::make($task)->resolve();

        Cache::put($key, $data, self::CACHE_TTL);

        return array_merge($data, ['cached' => false]);
    }

    public function updateStatus(UpdateTaskStatusRequest $request, $id)
    {
        $task = Task::findOrFail($id);

        if (! $task->canTransitionTo($request->status)) {
            return response()->json([
                'message' => "Cannot change status from {$task->status} to {$request->status}.",
            ], 422);
        }

        $task->status = $request->status;
        $task->save();

        Cache::forget($this->cacheKey($id));

        return TaskResource::make($task)->resolve();
    }
}
