<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Data › "Free agents" (decisions.md 2026-12-22 / 2026-12-23): a player's contract status (months left or free agent,
// declared on My estimated value) reaches other clubs only once the player's current club has confirmed it. One row per
// player: the last decision of that club on the declaration it saw (a copy of it, so a changed declaration no longer
// matches), who decided and when (also in audit_log). Fixed dates, never a running countdown: the contract ends on
// contract_ends_on (declared_on + contract_months), and a free agent (0 months) has none.
// Erased with the player's account or the club; the staff member who decided is set to null when erased.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contract_confirmations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('player_user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->foreignId('club_id')->constrained()->cascadeOnDelete();
            $table->string('status', 20);                         // confirmed | rejected
            $table->unsignedSmallInteger('contract_months');     // the declaration decided on; 0 = free agent
            $table->date('declared_on');                         // value_settings.contract_set_on of that declaration
            $table->date('contract_ends_on')->nullable();        // declared_on + contract_months; null for a free agent
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at');
            $table->timestamps();
            $table->index(['club_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contract_confirmations');
    }
};
