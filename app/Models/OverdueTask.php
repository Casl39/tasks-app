<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OverdueTask extends Model
{
    protected $fillable = ['task_id', 'deadline'];

    protected function casts(): array
    {
        return [
            'deadline' => 'datetime',
        ];
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }
}
