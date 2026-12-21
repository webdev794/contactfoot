<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Football › Trial days: in-person trial events posted by verified clubs and academies (free for players, no "guaranteed"
// selection), and players' registrations (one per player and event, up to the event's capacity).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trial_days', function (Blueprint $table) {
            $table->id();
            $table->foreignId('club_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('title', 120);
            $table->string('city', 80);
            $table->char('country', 2);
            $table->string('venue', 160)->nullable();
            $table->date('event_date');                        // local date at the venue
            $table->string('start_time', 5)->nullable();      // "HH:MM", local time at the venue
            $table->string('position', 40)->nullable();       // player position code, null = any
            $table->unsignedTinyInteger('age_min')->nullable();
            $table->unsignedTinyInteger('age_max')->nullable();
            $table->unsignedSmallInteger('capacity');
            $table->text('description')->nullable();
            $table->boolean('free_trial_declared')->default(false);
            $table->string('status', 20)->default('published'); // published | cancelled | hidden | removed
            $table->timestamp('published_at')->nullable();
            $table->boolean('is_example')->default(false);    // demo rows (test site), shown with an "Example" tag
            $table->timestamps();
            $table->index(['status', 'event_date']);
        });

        Schema::create('trial_day_registrations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('trial_day_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('status', 20)->default('registered'); // registered | withdrawn
            $table->timestamp('registered_at')->nullable();
            $table->timestamp('withdrawn_at')->nullable();
            $table->timestamps();
            $table->unique(['trial_day_id', 'user_id']);
            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trial_day_registrations');
        Schema::dropIfExists('trial_days');
    }
};
