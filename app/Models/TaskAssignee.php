<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TaskAssignee extends Model
{
    protected $fillable = [
        'accepted_at', 'started_at',
        'task_id',
        'user_id',
        'status',
        'note',
        'completed_at',
        'evaluation_score',
        'evaluated_by',
        'evaluated_at',
    ];

    protected $casts = [
        'accepted_at' => 'datetime', 'started_at' => 'datetime', 'first_viewed_at' => 'datetime',
        'completed_at' => 'datetime',
        'evaluation_score' => 'integer',
        'evaluated_at' => 'datetime',
    ];

    public function task(): BelongsTo
    {
        return $this->belongsTo(TaskAssignment::class, 'task_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function recordFirstView(): void
    {
        if ($this->first_viewed_at !== null || $this->status === 'cancelled') {
            return;
        }

        $viewedAt = now();
        // Preserve the first timestamp when two requests open the same assignment.
        $updated = self::query()->whereKey($this->id)->where('status', '!=', 'cancelled')
            ->whereNull('first_viewed_at')->toBase()->update(['first_viewed_at' => $viewedAt]);

        $this->first_viewed_at = $updated ? $viewedAt : self::query()->whereKey($this->id)->value('first_viewed_at');
    }

    public function statusColor(): string
    {
        return match ($this->status) {
            'completed'  => 'success',
            'in_progress', 'processing' => 'primary',
            'rejected'   => 'danger',
            'cancelled'  => 'secondary',
            default      => 'warning',
        };
    }
}
