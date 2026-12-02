<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GradeComponent extends Model
{
    protected $fillable = ['grading_scheme_id', 'code', 'name', 'weight', 'position'];
    protected $casts = ['weight' => 'integer', 'position' => 'integer'];
    public function gradingScheme(): BelongsTo { return $this->belongsTo(GradingScheme::class); }
    public function studentGrades(): HasMany { return $this->hasMany(StudentGrade::class); }
}
