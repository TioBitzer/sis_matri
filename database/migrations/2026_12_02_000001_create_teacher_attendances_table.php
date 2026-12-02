<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('teacher_attendances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('class_session_id')->constrained()->restrictOnDelete();
            $table->foreignId('teacher_id')->constrained()->restrictOnDelete();
            $table->string('status', 16);
            $table->time('check_in')->nullable();
            $table->time('check_out')->nullable();
            $table->string('topic', 255)->nullable();
            $table->text('observations')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unique(['class_session_id', 'teacher_id']);
            $table->timestamps();
        });
    }
    public function down(): void { Schema::dropIfExists('teacher_attendances'); }
};
