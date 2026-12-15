<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class WarehouseNote extends Model
{
    protected $fillable = ['note_date', 'title', 'content', 'appointment_date'];

    protected $casts = [
        'note_date' => 'date',
        'appointment_date' => 'date',
        'appointment_completed' => 'boolean',
    ];

    public function scopePendingReminder(Builder $query): Builder
    {
        $tomorrow = today(config('app.display_timezone') ?: config('app.timezone'))->addDay()->toDateString();

        return $query->where('appointment_completed', false)->where('appointment_date', '<=', $tomorrow);
    }
}
