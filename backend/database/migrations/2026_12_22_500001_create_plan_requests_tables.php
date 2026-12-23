<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Plans (plans.png): there is no payment on Contactfoot for now, so the page only stores requests.
// - plan_requests: a member asks for the plan of their account type (Player Pro, Coach Pro, Club / Agent; Photographer
//   Pro stays on photographer_profiles.pro_requested_at), one per account, with the period chosen. The date stays while
//   the same plan is asked for.
// - plan_gifts: a gift request for a Player Pro plan ("Gift Player Pro"), for the giver's own child under 18 through a
//   parent or guardian link that counts (for_user_id), or for another player named in free text (recipient), whom the
//   giver declared 18 or over. The text is never matched to an account and nothing is sent to anyone.
// No price, amount or payment detail is stored. Erasing the account removes its requests (cascade); erasing the child
// removes the gift requests made for them.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plan_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('plan', 20);                              // plans code (player_pro, coach_pro, club_agent)
            $table->string('period', 10);                            // plan_periods code (monthly, yearly)
            $table->timestamp('requested_at');
            $table->timestamps();
        });

        Schema::create('plan_gifts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();  // the giver
            // The giver's child under 18 (guardian link that counts when asked), else null.
            $table->foreignId('for_user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->string('recipient', 80)->nullable();             // another player (18 or over), as typed: name or number
            $table->string('plan', 20)->default('player_pro');       // plans code: Player Pro only (the design)
            $table->unsignedTinyInteger('months');                   // 3, 6 or 12
            $table->timestamps();
            // One gift request per giver and child (NULLs are distinct: any number of other players, checked in the app).
            $table->unique(['user_id', 'for_user_id']);
            $table->index('for_user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plan_gifts');
        Schema::dropIfExists('plan_requests');
    }
};
