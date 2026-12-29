<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Administration › Accounts, date of birth corrected by the team (B33 follow-up, decisions.md 2026-12-29): the old and new
// dates are kept with the decision (`details`, JSON), which goes with the member's account (user_id cascades) and is in
// their "Copy my data". audit_log rows outlive the account, so they hold no date (AuditLog: no personal data in meta).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admin_decisions', function (Blueprint $table) {
            $table->json('details')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('admin_decisions', function (Blueprint $table) {
            $table->dropColumn('details');
        });
    }
};
