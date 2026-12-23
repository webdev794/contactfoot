<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Administration part 1 (decisions.md 2026-12-23): every decision of the Contactfoot team on the Administration page
// (club verified / refused, licence or profile checked / not confirmed, a decision undone, an account suspended /
// reactivated), with who and when and the reason typed (shown to the member or club concerned). The current state stays
// on the subject (clubs.verification_status, *_checked_at, users.status); audit_log gets the action without the reason
// (reasons are about people: they go with the account, audit rows stay anonymised). Erased with the member's account or
// the club; the admin who decided is set to null when erased.
// "Not confirmed" (the team could not confirm a licence or profile) is a state of its own next to *_checked_at, cleared
// with it when the licence (agents, coaches) or the name (photographers, sponsors) changes.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_decisions', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 30);                          // club | agent_licence | coach_licence | photographer_profile | sponsor_profile | account
            $table->string('decision', 20);                      // verified | refused | checked | not_confirmed | undone | suspended | reactivated
            $table->foreignId('club_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete(); // the member concerned
            $table->string('reason', 500)->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['kind', 'user_id']);
            $table->index(['kind', 'club_id']);
        });

        Schema::table('agent_profiles', function (Blueprint $table) {
            $table->timestamp('licence_not_confirmed_at')->nullable();
        });
        Schema::table('coach_profiles', function (Blueprint $table) {
            $table->timestamp('licence_not_confirmed_at')->nullable();
        });
        Schema::table('photographer_profiles', function (Blueprint $table) {
            $table->timestamp('not_confirmed_at')->nullable();
        });
        Schema::table('sponsor_profiles', function (Blueprint $table) {
            $table->timestamp('not_confirmed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sponsor_profiles', fn (Blueprint $table) => $table->dropColumn('not_confirmed_at'));
        Schema::table('photographer_profiles', fn (Blueprint $table) => $table->dropColumn('not_confirmed_at'));
        Schema::table('coach_profiles', fn (Blueprint $table) => $table->dropColumn('licence_not_confirmed_at'));
        Schema::table('agent_profiles', fn (Blueprint $table) => $table->dropColumn('licence_not_confirmed_at'));
        Schema::dropIfExists('admin_decisions');
    }
};
