<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('institution_academic_policies', function (Blueprint $table) {
            $table->foreignId('institution_id')->primary()->constrained()->restrictOnDelete();
            $table->decimal('passing_grade', 4, 2);
            $table->unsignedTinyInteger('minimum_attendance');
            $table->unsignedInteger('version');
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('institution_academic_policies');
    }
};
