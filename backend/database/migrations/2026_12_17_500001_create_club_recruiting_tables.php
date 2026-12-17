<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Network › For clubs (network_forclubs.png): talent search by verified clubs/academies, their private shortlist,
 * scouting notes and academy tracker, and trial invitations (sent through Messages).
 *
 * player_profiles:
 * - sex (codes/player_sexes.json: male | female): men's or women's football, a filter of the talent search.
 * - in_talent_search: the player's own choice to be found by verified clubs (on by default, like media shown to
 *   verified clubs; the player turns it off in My passport or on /clubs). Players without a date of birth and
 *   suspended accounts are never shown, whatever this says.
 * Shortlists, notes and the academy tracker belong to the club (every member sees them), never to the player.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('player_profiles', function (Blueprint $table) {
            $table->string('sex', 10)->nullable();
            $table->boolean('in_talent_search')->default(true);
        });

        Schema::create('club_shortlists', function (Blueprint $table) {
            $table->id();
            $table->foreignId('club_id')->constrained()->cascadeOnDelete();
            $table->foreignId('player_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['club_id', 'player_user_id']);
        });

        Schema::create('scouting_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('club_id')->constrained()->cascadeOnDelete();
            $table->foreignId('player_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedTinyInteger('rating');   // 1-5 stars
            $table->text('body');
            $table->timestamps();
            $table->index(['club_id', 'created_at']);
        });

        Schema::create('trial_invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('club_id')->constrained()->cascadeOnDelete();
            $table->foreignId('player_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->date('trial_date');
            $table->text('message');
            $table->foreignId('conversation_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->index(['club_id', 'player_user_id']);
        });

        // "My academy": the club's own young players and their development goals (typed by the club, not accounts).
        Schema::create('academy_players', function (Blueprint $table) {
            $table->id();
            $table->foreignId('club_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('category', 5);           // U13, U15, U17, U19, U21
            $table->string('goal', 200);
            $table->unsignedTinyInteger('progress')->default(0); // 0-100 %
            $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('academy_players');
        Schema::dropIfExists('trial_invitations');
        Schema::dropIfExists('scouting_notes');
        Schema::dropIfExists('club_shortlists');
        Schema::table('player_profiles', function (Blueprint $table) {
            $table->dropColumn(['sex', 'in_talent_search']);
        });
    }
};
