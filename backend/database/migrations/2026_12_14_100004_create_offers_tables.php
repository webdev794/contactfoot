<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Code columns hold codes from packages/shared/src/codes/*.json (validated in the models).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('offers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('club_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('role', 10);                       // player|coach
            $table->string('position', 40)->nullable();
            $table->string('type', 20);
            $table->char('country', 2);
            $table->string('city')->nullable();
            $table->string('level', 30)->nullable();
            $table->string('league')->nullable();
            $table->unsignedTinyInteger('age_min')->nullable();
            $table->unsignedTinyInteger('age_max')->nullable();
            $table->string('requirement')->nullable();        // e.g. "CAF B licence min."
            $table->text('description')->nullable();
            $table->date('deadline')->nullable();
            $table->boolean('free_trial_declared')->default(false);
            $table->boolean('is_womens')->default(false);
            $table->string('status', 20)->default('draft');
            $table->timestamp('published_at')->nullable();    // "new" = published in the last 7 days
            $table->timestamps();
            $table->index(['status', 'role', 'type']);
            $table->index(['status', 'country']);
        });

        Schema::create('saved_offers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('offer_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['user_id', 'offer_id']);
        });

        Schema::create('applications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('offer_id')->constrained()->cascadeOnDelete();
            $table->text('message')->nullable();
            $table->foreignId('media_id')->nullable()->constrained('media')->nullOnDelete();
            $table->string('status', 20)->default('sent');
            $table->timestamp('status_changed_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'offer_id']);
            $table->index(['offer_id', 'status']);
        });

        Schema::create('application_status_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('application_id')->constrained()->cascadeOnDelete();
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20);
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('note')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('application_status_history');
        Schema::dropIfExists('applications');
        Schema::dropIfExists('saved_offers');
        Schema::dropIfExists('offers');
    }
};
