<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Guardian link (Q20): a child under 18 names a parent or guardian by email (guardian_invitations). The invitation
// waits for an account with that email (matched when read, so it also works for someone who signs up later); that
// account accepts (guardians row with consent_at) or declines (declined_at, shown to the child). Erasing the child
// removes their invitations (cascade). guardians.on_hold_at: a report about the guardian puts the link on hold
// until an admin checks it (Guardian::putOnHold / releaseHold, audit_log).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('guardian_invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('minor_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('email');                          // lower case; never shown to anyone but the child
            $table->timestamp('declined_at')->nullable();
            $table->timestamps();
            $table->unique(['minor_user_id', 'email']);
            $table->index('email');
        });

        Schema::table('guardians', function (Blueprint $table) {
            $table->timestamp('on_hold_at')->nullable()->after('consent_at');
        });
    }

    public function down(): void
    {
        Schema::table('guardians', function (Blueprint $table) {
            $table->dropColumn('on_hold_at');
        });
        Schema::dropIfExists('guardian_invitations');
    }
};
