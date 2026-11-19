<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Task extends Model
{
    /** @use HasFactory<\Database\Factories\TaskFactory> */
    use HasFactory;

    public const DUE_SOON_HOURS = 24;

    public const TRANSITIONS = [
        'todo' => ['in_progress'],
        'in_progress' => ['todo', 'done'],
        'done' => ['in_progress'],
    ];

    protected $fillable = [
        'title',
        'description',
        'status',
        'deadline',
    ];

    protected function casts(): array
    {
        return [
            'deadline' => 'datetime',
        ];
    }

    public function overdueRecord(): HasOne
    {
        return $this->hasOne(OverdueTask::class);
    }

    public function deadlineStatus(): string
    {
        if ($this->status === 'done') {
            return 'on_track';
        }

        if ($this->deadline->isPast()) {
            return 'overdue';
        }

        if ($this->deadline->lt(now()->addHours(self::DUE_SOON_HOURS))) {
            return 'due_soon';
        }

        return 'on_track';
    }

    public function canTransitionTo(string $new): bool
    {
        return in_array($new, self::TRANSITIONS[$this->status] ?? [], true);
    }

    /** SQL-версия deadlineStatus(); логика должна совпадать. */
    public function scopeFilterDeadlineStatus(Builder $query, string $value): Builder
    {
        $now = now();
        $soon = now()->addHours(self::DUE_SOON_HOURS);

        return match ($value) {
            'overdue' => $query->where('status', '!=', 'done')
                ->where('deadline', '<', $now),
            'due_soon' => $query->where('status', '!=', 'done')
                ->where('deadline', '>=', $now)
                ->where('deadline', '<', $soon),
            'on_track' => $query->where(function (Builder $q) use ($soon) {
                $q->where('status', 'done')->orWhere('deadline', '>=', $soon);
            }),
            default => $query,
        };
    }
}
