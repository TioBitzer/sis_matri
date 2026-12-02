<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StudentAttendance extends Model
{
    protected $fillable = ['class_session_id', 'enrollment_detail_id', 'status', 'observations', 'recorded_by'];

    public function classSession(): BelongsTo
    {
        return $this->belongsTo(ClassSession::class);
    }
    public function enrollmentDetail(): BelongsTo
    {
        return $this->belongsTo(EnrollmentDetail::class);
    }
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
