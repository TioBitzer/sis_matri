<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('class_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('academic_schedule_id')->constrained()->restrictOnDelete();
            $table->date('session_date');
            $table->time('start_time');
            $table->time('end_time');
            $table->string('status', 20)->default('scheduled');
            $table->string('topic')->nullable();
            $table->text('observations')->nullable();
            $table->timestamps();

            $table->unique(
                ['academic_schedule_id', 'session_date'],
                'class_session_date_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('class_sessions');
    }
};
