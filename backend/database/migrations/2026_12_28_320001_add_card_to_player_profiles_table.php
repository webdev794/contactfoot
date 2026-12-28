<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Shareable player card (decisions.md 2026-12-28): the public link /card/{card_token} of a player's card, made by the
// player on My passport (18 and over). card_token null = sharing off; a new link replaces the token (the old one stops
// at once). card_shared_at = when sharing was turned on. The token goes with the passport (erased with the account).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('player_profiles', function (Blueprint $table) {
            $table->string('card_token', 64)->nullable()->unique();
            $table->timestamp('card_shared_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('player_profiles', function (Blueprint $table) {
            $table->dropUnique(['card_token']);
            $table->dropColumn(['card_token', 'card_shared_at']);
        });
    }
};
