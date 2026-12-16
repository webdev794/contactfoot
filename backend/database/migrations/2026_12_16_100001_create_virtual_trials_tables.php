<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// My space › Virtual trials. A verified club posts filmed drills (codes from packages/shared/src/codes/drills.json);
// a player answers each drill with one of their own videos (media) and sends the whole trial to the club.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('virtual_trials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('club_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('title', 120);
            $table->string('position', 40)->nullable();       // player position code, null = any
            $table->char('country', 2);
            $table->unsignedTinyInteger('age_min')->nullable();
            $table->unsignedTinyInteger('age_max')->nullable();
            $table->json('drills');                            // ordered list of drill codes (2 to 6)
            $table->date('deadline');
            $table->boolean('free_trial_declared')->default(false);
            $table->string('status', 20)->default('published'); // published | closed
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'deadline']);
        });

        Schema::create('virtual_trial_submissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('virtual_trial_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('status', 20)->default('draft');   // draft | sent | seen | shortlisted | declined
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('status_changed_at')->nullable();
            $table->timestamps();
            $table->unique(['virtual_trial_id', 'user_id']);
            $table->index(['user_id', 'status']);
        });

        Schema::create('virtual_trial_videos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('virtual_trial_submission_id')->constrained()->cascadeOnDelete();
            $table->string('drill', 30);
            // Deleting the video in Video studio keeps the row (null): the club sees "video deleted".
            $table->foreignId('media_id')->nullable()->constrained('media')->nullOnDelete();
            $table->timestamps();
            $table->unique(['virtual_trial_submission_id', 'drill']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('virtual_trial_videos');
        Schema::dropIfExists('virtual_trial_submissions');
        Schema::dropIfExists('virtual_trials');
    }
};
