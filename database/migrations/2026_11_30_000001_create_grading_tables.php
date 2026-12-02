<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('grading_schemes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('academic_offering_id')->unique()->constrained()->restrictOnDelete();
            $table->decimal('passing_grade', 4, 2)->default(11);
            $table->unsignedTinyInteger('minimum_attendance')->default(70);
            $table->timestamps();
        });
        Schema::create('grade_components', function (Blueprint $table) {
            $table->id();
            $table->foreignId('grading_scheme_id')->constrained()->restrictOnDelete();
            $table->string('code', 20);
            $table->string('name', 120);
            $table->unsignedTinyInteger('weight');
            $table->unsignedSmallInteger('position');
            $table->unique(['grading_scheme_id', 'code']);
            $table->timestamps();
        });
        Schema::create('student_grades', function (Blueprint $table) {
            $table->id();
            $table->foreignId('grade_component_id')->constrained()->restrictOnDelete();
            $table->foreignId('enrollment_detail_id')->constrained()->restrictOnDelete();
            $table->decimal('score', 4, 2);
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unique(['grade_component_id', 'enrollment_detail_id'], 'student_grade_component_detail_unique');
            $table->timestamps();
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('student_grades');
        Schema::dropIfExists('grade_components');
        Schema::dropIfExists('grading_schemes');
    }
};
