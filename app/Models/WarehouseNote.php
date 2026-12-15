<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WarehouseNote extends Model
{
    protected $fillable = ['note_date', 'title', 'content', 'appointment_date'];

    protected $casts = [
        'note_date' => 'date',
        'appointment_date' => 'date',
        'appointment_completed' => 'boolean',
    ];
}
