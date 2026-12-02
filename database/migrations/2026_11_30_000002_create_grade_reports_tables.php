<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('grade_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('academic_offering_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('grading_scheme_id')->constrained()->restrictOnDelete();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at');
            $table->json('offering_snapshot');
            $table->json('scheme_snapshot');
            $table->timestamps();
        });
        Schema::create('grade_report_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('grade_report_id')->constrained()->restrictOnDelete();
            $table->foreignId('enrollment_detail_id')->constrained()->restrictOnDelete();
            $table->json('snapshot');
            $table->unique(['grade_report_id', 'enrollment_detail_id'], 'report_detail_unique');
            $table->timestamps();
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('grade_report_entries');
        Schema::dropIfExists('grade_reports');
    }
};
