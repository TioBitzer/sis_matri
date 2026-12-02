<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('student_attendances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('class_session_id')->constrained()->restrictOnDelete();
            $table->foreignId('enrollment_detail_id')->constrained()->restrictOnDelete();
            $table->string('status', 20);
            $table->text('observations')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['class_session_id', 'enrollment_detail_id'], 'student_attendance_session_detail_unique');
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('student_attendances');
    }
};
