<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Email check (Q21, decisions.md 2026-12-30): an account that must confirm its email address has one row here, for the
// address to confirm (made at sign-up or at an email change while email is set up). Confirmed: the row goes and
// users.email_verified_at is set. Accounts without a row (made before email was set up) count as confirmed.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('email_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('email');
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_checks');
    }
};
