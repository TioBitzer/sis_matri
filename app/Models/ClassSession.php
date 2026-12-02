<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ClassSession extends Model
{
    protected $fillable = [
        'academic_schedule_id',
        'session_date',
        'start_time',
        'end_time',
        'status',
        'topic',
        'observations',
    ];

    protected $casts = [
        'session_date' => 'date:Y-m-d',
    ];

    public function academicSchedule(): BelongsTo
    {
        return $this->belongsTo(AcademicSchedule::class);
    }
}
