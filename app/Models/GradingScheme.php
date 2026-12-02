<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GradingScheme extends Model
{
    protected $fillable = ['academic_offering_id', 'passing_grade', 'minimum_attendance'];
    protected $casts = ['passing_grade' => 'decimal:2', 'minimum_attendance' => 'integer'];
    public function academicOffering(): BelongsTo { return $this->belongsTo(AcademicOffering::class); }
    public function components(): HasMany { return $this->hasMany(GradeComponent::class)->orderBy('position'); }
}
