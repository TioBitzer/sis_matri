<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('attendance_justifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->constrained()->restrictOnDelete();
            $table->foreignId('class_session_id')->constrained()->restrictOnDelete();
            $table->foreignId('student_attendance_id')->nullable()->unique()->constrained('student_attendances')->restrictOnDelete();
            $table->foreignId('teacher_attendance_id')->nullable()->unique()->constrained('teacher_attendances')->restrictOnDelete();
            $table->string('type', 12);
            $table->string('requester_name', 255);
            $table->string('requester_code', 255);
            $table->string('course_name', 255);
            $table->string('section', 255);
            $table->date('session_date');
            $table->text('reason');
            $table->string('status', 12)->default('pending');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reviewer_notes')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->index(['institution_id','status']);
        });
    }
    public function down(): void { Schema::dropIfExists('attendance_justifications'); }
};
