<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('grade_rubrics', function (Blueprint $table) {
            $table->id();
            $table->foreignId('grade_component_id')->unique()->constrained()->cascadeOnDelete();
            $table->json('criteria');
            $table->unsignedInteger('version');
            $table->timestamps();
        });
        Schema::create('grade_rubric_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('grade_rubric_id')->constrained()->restrictOnDelete();
            $table->foreignId('enrollment_detail_id')->constrained()->restrictOnDelete();
            $table->json('selections');
            $table->decimal('score', 4, 2);
            $table->text('feedback')->nullable();
            $table->unsignedInteger('version');
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['grade_rubric_id', 'enrollment_detail_id'], 'rubric_detail_unique');
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('grade_rubric_results');
        Schema::dropIfExists('grade_rubrics');
    }
};
