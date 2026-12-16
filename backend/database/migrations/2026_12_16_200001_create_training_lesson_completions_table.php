<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// My space › Training: one row per lesson a user finished (quiz answered right). Lesson codes come from
// packages/shared/src/codes/training_lessons.json. All six done = "Contactfoot Ready" badge on the passport.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('training_lesson_completions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('lesson', 40);
            $table->timestamps(); // created_at = when the lesson was finished
            $table->unique(['user_id', 'lesson']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('training_lesson_completions');
    }
};
