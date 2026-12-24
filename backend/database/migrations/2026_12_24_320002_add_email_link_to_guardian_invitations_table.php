<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Administration part 3a (Q21, B99): a guardian request sent while email is set up is emailed to the invited address with
// a link (email_link_token: sha256 of the token in the link); it can be accepted only by the account that opened that link
// while holding that address (email_confirmed_by). Requests sent without email keep the earlier flow (null token).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('guardian_invitations', function (Blueprint $table) {
            $table->string('email_link_token', 64)->nullable();
            $table->timestamp('email_sent_at')->nullable();
            $table->foreignId('email_confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('email_confirmed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('guardian_invitations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('email_confirmed_by');
            $table->dropColumn(['email_link_token', 'email_sent_at', 'email_confirmed_at']);
        });
    }
};
