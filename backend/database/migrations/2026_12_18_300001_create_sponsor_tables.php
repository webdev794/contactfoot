<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Network › Sponsors: the programme a sponsor account offers players (everything declared by the sponsor; checked_at
// only set by an admin later; a sponsor pack is only a request, no payment), and players' applications to it. Under-18s
// never apply themselves: a consented parent or guardian applies for them (for_child), and the sponsor sees and writes
// to the parent only. Erasing either account removes its rows (cascade).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sponsor_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('name', 80);                              // brand or organisation, as shown on the page
            $table->string('kind', 20);                              // sponsor_kinds code
            $table->char('country', 2);                              // countries code
            $table->string('offer', 300);                            // what players get (kit, data, plans…), no money
            $table->boolean('listed')->default(false);               // shown to players
            $table->string('pack', 20)->nullable();                  // sponsor_packs code asked for (no payment yet)
            $table->timestamp('pack_requested_at')->nullable();
            $table->timestamp('checked_at')->nullable();             // an admin checked the profile (later)
            $table->foreignId('checked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index('listed');
        });

        Schema::create('sponsor_applications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sponsor_profile_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();  // the player, or the parent for a child
            $table->boolean('for_child')->default(false);            // a parent or guardian applied for a child under 18
            $table->timestamps();
            $table->unique(['sponsor_profile_id', 'user_id']);
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sponsor_applications');
        Schema::dropIfExists('sponsor_profiles');
    }
};
