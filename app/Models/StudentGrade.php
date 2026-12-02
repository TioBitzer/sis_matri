<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StudentGrade extends Model
{
    protected $fillable = ['grade_component_id', 'enrollment_detail_id', 'score', 'recorded_by'];
    protected $casts = ['score' => 'decimal:2'];
    public function gradeComponent(): BelongsTo { return $this->belongsTo(GradeComponent::class); }
    public function enrollmentDetail(): BelongsTo { return $this->belongsTo(EnrollmentDetail::class); }
    public function recordedBy(): BelongsTo { return $this->belongsTo(User::class, 'recorded_by'); }
}
